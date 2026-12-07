<?php

declare(strict_types=1);

namespace Scovant\Connect\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Scovant\Connect\Admin\ReportRenderer;
use Scovant\Connect\Diagnostics\McpAdapterCheck;
use Scovant\Connect\Discovery\McpDiscovery;
use Scovant\Connect\Tests\FakeHost;

final class DiscoverySectionTest extends TestCase
{
    private const ACTION = 'https://shop.example/wp-admin/admin-post.php';
    private const NONCE  = '<input type="hidden" name="_wpnonce" value="abc123" />';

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

    private function section(FakeHost $host): string
    {
        return ReportRenderer::discoverySection($host, self::ACTION, self::NONCE);
    }

    public function testOffShowsThePreviewTheDisclosureAndASwitchOnForm(): void
    {
        $html = $this->section($this->shop());
        $this->assertStringContainsString('data-discovery-state="off"', $html);
        $this->assertStringContainsString('https://shop.example/wp-json/mcp/mcp-adapter-default-server', $html);
        $this->assertStringContainsString('https://shop.example/.well-known/mcp.json', $html);
        $this->assertStringContainsString('public', $html);
        $this->assertStringContainsString('signed-in', $html);
        $this->assertStringContainsString('<form method="post" action="' . self::ACTION . '"', $html);
        $this->assertStringContainsString('name="action" value="scovant_connect_mcp_discovery"', $html);
        $this->assertStringContainsString('name="publish" value="1"', $html);
        $this->assertStringContainsString(self::NONCE, $html);
    }

    public function testOnLinksTheFileOffersToSwitchOffAndNeverSaysPublished(): void
    {
        $html = $this->section($this->shop(true));
        $this->assertStringContainsString('data-discovery-state="on"', $html);
        $this->assertStringContainsString('<a href="https://shop.example/.well-known/mcp.json"', $html);
        $this->assertStringContainsString('name="publish" value="0"', $html);
        $this->assertStringContainsString('confirm', $html);
        $this->assertStringNotContainsStringIgnoringCase('published', $html);
    }

    public function testASiteThatCannotServeTheFileGetsTheReasonAndNoForm(): void
    {
        $host             = $this->shop();
        $host->permalinks = '';
        $html             = $this->section($host);
        $this->assertStringContainsString('data-discovery-state="cannot"', $html);
        $this->assertStringContainsString('permalinks', $html);
        $this->assertStringNotContainsString('<form', $html);
        $this->assertStringNotContainsString('mcpServers', $html);
    }

    public function testAnExistingRootFileGetsNoForm(): void
    {
        $host        = $this->shop();
        $host->files = array('.well-known/mcp.json');
        $html        = $this->section($host);
        $this->assertStringContainsString('already exists', $html);
        $this->assertStringNotContainsString('<form', $html);
    }

    /** Switched on, then the site stopped being able to serve it: the owner can still take it back. */
    public function testABlockedSiteThatIsStillSwitchedOnCanAlwaysSwitchOff(): void
    {
        $blocked             = $this->shop(true);
        $blocked->permalinks = '';
        $withFile            = $this->shop(true);
        $withFile->files     = array('.well-known/mcp.json');
        $noAdapter           = $this->shop(true);
        $noAdapter->plugins  = array();
        foreach (array($blocked, $withFile, $noAdapter) as $host) {
            $html = $this->section($host);
            $this->assertStringContainsString('still switched on', $html);
            $this->assertStringContainsString('name="publish" value="0"', $html);
            $this->assertStringNotContainsString('name="publish" value="1"', $html);
            $this->assertStringNotContainsStringIgnoringCase('published', $html);
        }
    }

    public function testValuesTakenFromTheSiteAreEscaped(): void
    {
        $host       = $this->shop(true);
        $host->home = 'https://shop.example/"><script>alert(1)</script>';
        $host->rootIsSiteRoot = true;
        $html       = ReportRenderer::discoverySection($host, 'https://x.example/"><b>', self::NONCE);
        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringNotContainsString('"><b>', $html);
    }

    public function testThePageCarriesTheSectionAndTheNarrowedPromise(): void
    {
        $page = ReportRenderer::render(array(), $this->section($this->shop()));
        $this->assertStringContainsString('data-discovery-state="off"', $page);
        $this->assertStringContainsString('stores one setting', $page);
        $this->assertStringNotContainsString('nothing on your site is changed', $page);
        $this->assertStringNotContainsString('data-discovery-state', ReportRenderer::render(array()));
    }
}
