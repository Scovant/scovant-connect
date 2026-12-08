<?php

declare(strict_types=1);

namespace Scovant\Connect\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Scovant\Connect\Admin\DiscoverySwitch;
use Scovant\Connect\Content\LlmsTxt;
use Scovant\Connect\Diagnostics\McpAdapterCheck;
use Scovant\Connect\Discovery\McpDiscovery;
use Scovant\Connect\Discovery\Publisher;
use Scovant\Connect\Tests\FakeHost;
use Scovant\Connect\Tests\WpStubs;

/** The two classes that touch WordPress, run against stubbed WordPress functions (tests/bootstrap.php). */
final class GlueTest extends TestCase
{
    protected function setUp(): void
    {
        WpStubs::reset();
    }

    private function shop(bool $on = false): FakeHost
    {
        $host          = new FakeHost();
        $host->plugins = array(McpAdapterCheck::ADAPTER => '0.7.2');
        $host->routes  = array('/mcp/mcp-adapter-default-server');
        if ($on) {
            $host->options[McpDiscovery::OPTION] = '1';
        }
        return $host;
    }

    public function testAnAdministratorWithTheNonceSwitchesItOnAndOff(): void
    {
        DiscoverySwitch::apply($this->shop(), array('switch' => 'mcp_discovery', 'publish' => '1'));
        $this->assertSame(array(array(McpDiscovery::OPTION, '1', false)), WpStubs::$writes);
        $this->assertSame(array(DiscoverySwitch::NONCE), WpStubs::$nonceChecks);

        WpStubs::reset();
        DiscoverySwitch::apply($this->shop(true), array('switch' => 'mcp_discovery', 'publish' => '0'));
        $this->assertSame(array(array(McpDiscovery::OPTION, '0', false)), WpStubs::$writes);
    }

    public function testSomeoneWithoutTheCapabilityChangesNothingEvenWithAValidNonce(): void
    {
        WpStubs::$can = false;
        try {
            DiscoverySwitch::apply($this->shop(), array('switch' => 'mcp_discovery', 'publish' => '1'));
            $this->fail('the request was not refused');
        } catch (\RuntimeException $refused) {
            $this->assertSame('wp_die 403', $refused->getMessage());
        }
        $this->assertSame(array(), WpStubs::$writes);
        $this->assertSame(array('manage_options'), WpStubs::$capabilityChecks);
    }

    public function testTheNonceSentWithTheFormIsTheOneVerified(): void
    {
        DiscoverySwitch::apply($this->shop(), array('switch' => 'mcp_discovery', 'publish' => '1', '_wpnonce' => 'abc123'));
        $this->assertSame(array('abc123'), WpStubs::$nonceValues);
        $this->assertSame(array(DiscoverySwitch::NONCE), WpStubs::$nonceChecks);

        WpStubs::reset();
        foreach (array(array(), array('_wpnonce' => array('abc123')), array('_wpnonce' => 7)) as $missing) {
            DiscoverySwitch::apply($this->shop(), $missing + array('switch' => 'mcp_discovery', 'publish' => '0'));
        }
        $this->assertSame(array('', '', ''), WpStubs::$nonceValues, 'a missing or non-text nonce is checked as empty, never skipped');
    }

    public function testABadNonceChangesNothing(): void
    {
        WpStubs::$nonceOk = false;
        try {
            DiscoverySwitch::apply($this->shop(), array('switch' => 'mcp_discovery', 'publish' => '1'));
            $this->fail('the request was not refused');
        } catch (\RuntimeException $refused) {
            $this->assertSame('wp_die 403', $refused->getMessage());
        }
        $this->assertSame(array(), WpStubs::$writes);
    }

    public function testSwitchingOnIsRefusedWhereTheFileCannotBeServedAndOnlyOneMeansOn(): void
    {
        $blocked             = $this->shop();
        $blocked->permalinks = '';
        DiscoverySwitch::apply($blocked, array('switch' => 'mcp_discovery', 'publish' => '1'));
        $this->assertSame('0', WpStubs::$writes[0][1]);

        foreach (array(array(), array('publish' => 'yes'), array('publish' => 1), array('publish' => array('1'))) as $post) {
            WpStubs::reset();
            DiscoverySwitch::apply($this->shop(), array('switch' => 'mcp_discovery') + $post);
            $this->assertSame('0', WpStubs::$writes[0][1]);
        }
    }

    public function testEachSwitchWritesOnlyItsOwnSettingAndAnUnknownSwitchWritesNothing(): void
    {
        $host                   = $this->shop();
        $host->content['page'] = array(array('title' => 'Home', 'url' => 'https://shop.example/', 'status' => 'publish', 'password' => false, 'hidden' => false));

        DiscoverySwitch::apply($host, array('switch' => 'llms_txt', 'publish' => '1'));
        $this->assertSame(array(array(LlmsTxt::OPTION, '1', false)), WpStubs::$writes);

        WpStubs::reset();
        $host->searchVisible = false;       // llms.txt cannot be served; the discovery file still can
        DiscoverySwitch::apply($host, array('switch' => 'llms_txt', 'publish' => '1'));
        $this->assertSame(array(array(LlmsTxt::OPTION, '0', false)), WpStubs::$writes);
        WpStubs::reset();
        DiscoverySwitch::apply($host, array('switch' => 'mcp_discovery', 'publish' => '1'));
        $this->assertSame(array(array(McpDiscovery::OPTION, '1', false)), WpStubs::$writes);

        foreach (array(array('publish' => '1'), array('switch' => 'other', 'publish' => '1'), array('switch' => array('llms_txt'), 'publish' => '1'),
                       array('switch' => 'siteurl', 'publish' => '1'), array('switch' => LlmsTxt::OPTION, 'publish' => '1')) as $post) {
            WpStubs::reset();
            DiscoverySwitch::apply($this->shop(), $post);
            $this->assertSame(array(), WpStubs::$writes);
            $this->assertSame(array(DiscoverySwitch::NONCE), WpStubs::$nonceChecks, 'still checked who asked');
        }
    }

    public function testTheResponderServesTheLlmsFileOnlyThroughItsConditions(): void
    {
        $wp                     = new \stdClass();
        $wp->request            = LlmsTxt::PATH;
        $host                   = $this->shop();
        $host->content['page'] = array(array('title' => 'Home', 'url' => 'https://shop.example/', 'status' => 'publish', 'password' => false, 'hidden' => false));
        $this->assertNull(Publisher::answerFor($host, $wp, array('REQUEST_METHOD' => 'GET'), LlmsTxt::PATH), 'switched off');
        $host->options[McpDiscovery::OPTION] = '1';
        $this->assertNull(Publisher::answerFor($host, $wp, array('REQUEST_METHOD' => 'GET'), LlmsTxt::PATH), 'the other switch does not open this file');
        $host->options[LlmsTxt::OPTION] = '1';
        $answer = Publisher::answerFor($host, $wp, array('REQUEST_METHOD' => 'GET'), LlmsTxt::PATH);
        $this->assertSame(LlmsTxt::document($host), $answer['body']);
        $this->assertStringStartsWith('text/markdown', $answer['headers']['Content-Type']);
        $host->searchVisible = false;
        $this->assertNull(Publisher::answerFor($host, $wp, array('REQUEST_METHOD' => 'GET'), LlmsTxt::PATH));
    }

    public function testTheResponderAnswersOnlyThroughTheConditions(): void
    {
        $wp          = new \stdClass();
        $wp->request = McpDiscovery::PATH;
        $on          = $this->shop(true);

        $answer = Publisher::answerFor($on, $wp, array('REQUEST_METHOD' => 'get'), McpDiscovery::PATH);
        $this->assertSame(McpDiscovery::json($on), $answer['body']);

        $this->assertNull(Publisher::answerFor($this->shop(), $wp, array('REQUEST_METHOD' => 'GET'), McpDiscovery::PATH), 'switched off');
        $this->assertNull(Publisher::answerFor($on, $wp, array('REQUEST_METHOD' => 'POST'), McpDiscovery::PATH));
        $this->assertNull(Publisher::answerFor($on, $wp, array(), McpDiscovery::PATH));
        $noAdapter          = $this->shop(true);
        $noAdapter->plugins = array();
        $this->assertNull(Publisher::answerFor($noAdapter, $wp, array('REQUEST_METHOD' => 'GET'), McpDiscovery::PATH), 'adapter gone');

        $other          = new \stdClass();
        $other->request = 'shop/product';
        $this->assertNull(Publisher::answerFor($on, $other, array('REQUEST_METHOD' => 'GET'), McpDiscovery::PATH));
        foreach (array(null, 'x', new \stdClass()) as $junk) {
            $this->assertNull(Publisher::answerFor($on, $junk, array('REQUEST_METHOD' => 'GET'), McpDiscovery::PATH));
        }
    }

    public function testEachHookAnswersOnlyItsOwnFile(): void
    {
        $host                   = $this->shop(true);
        $host->options[LlmsTxt::OPTION] = '1';
        $host->content['page'] = array(array('title' => 'Home', 'url' => 'https://shop.example/', 'status' => 'publish', 'password' => false, 'hidden' => false));
        $mcp                    = new \stdClass();
        $mcp->request           = McpDiscovery::PATH;
        $llms                   = new \stdClass();
        $llms->request          = LlmsTxt::PATH;
        $get                    = array('REQUEST_METHOD' => 'GET');
        $this->assertNotNull(Publisher::answerFor($host, $mcp, $get, McpDiscovery::PATH));
        $this->assertNotNull(Publisher::answerFor($host, $llms, $get, LlmsTxt::PATH));
        // The early hook must never answer llms.txt: a plugin that closes the site acts after it.
        $this->assertNull(Publisher::answerFor($host, $llms, $get, McpDiscovery::PATH));
        $this->assertNull(Publisher::answerFor($host, $mcp, $get, LlmsTxt::PATH));
        $this->assertNull(Publisher::answerFor($host, $llms, $get, 'something/else'));
    }

    public function testOurOwnFailureLeavesTheRequestToWordPress(): void
    {
        $wp                  = new \stdClass();
        $wp->request         = McpDiscovery::PATH;
        $host                = $this->shop(true);
        $host->failAbilities = null;
        $host->failRoutes    = new \RuntimeException('REST server not ready');
        $this->assertNull(Publisher::answerFor($host, $wp, array('REQUEST_METHOD' => 'GET'), McpDiscovery::PATH));
    }
}
