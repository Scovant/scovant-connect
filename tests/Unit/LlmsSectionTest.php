<?php

declare(strict_types=1);

namespace Scovant\Connect\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Scovant\Connect\Admin\ReportRenderer;
use Scovant\Connect\Content\LlmsTxt;
use Scovant\Connect\Tests\FakeHost;

final class LlmsSectionTest extends TestCase
{
    private const ACTION = 'https://shop.example/wp-admin/admin-post.php';
    private const NONCE  = '<input type="hidden" name="_wpnonce" value="abc123" />';

    private function site(bool $on = false): FakeHost
    {
        $host          = new FakeHost();
        $host->content = array('page' => array(
            array('title' => 'Home <script>alert(1)</script>', 'url' => 'https://shop.example/', 'status' => 'publish', 'password' => false, 'hidden' => false),
        ));
        if ($on) {
            $host->options[LlmsTxt::OPTION] = '1';
        }
        return $host;
    }

    private function section(FakeHost $host): string
    {
        return ReportRenderer::llmsSection($host, self::ACTION, self::NONCE);
    }

    public function testOffShowsTheExactFileWhatItListsAndASwitchOnForm(): void
    {
        $html = $this->section($this->site());
        $this->assertStringContainsString('data-llms-state="off"', $html);
        $this->assertStringContainsString('https://shop.example/llms.txt', $html);
        $this->assertStringContainsString(htmlspecialchars(LlmsTxt::document($this->site()), ENT_QUOTES, 'UTF-8'), $html);
        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringContainsString('Drafts, private, scheduled and password-protected', $html);
        $this->assertStringContainsString('name="switch" value="llms_txt"', $html);
        $this->assertStringContainsString('name="publish" value="1"', $html);
        $this->assertStringContainsString(self::NONCE, $html);
        $this->assertStringNotContainsString('name="switch" value="mcp_discovery"', $html);
    }

    public function testOnLinksTheFileAndOffersToSwitchOff(): void
    {
        $html = $this->section($this->site(true));
        $this->assertStringContainsString('data-llms-state="on"', $html);
        $this->assertStringContainsString('<a href="https://shop.example/llms.txt"', $html);
        $this->assertStringContainsString('name="publish" value="0"', $html);
        $this->assertStringNotContainsStringIgnoringCase('published,', $html);
        $this->assertStringNotContainsString('is published', $html);
    }

    public function testASiteThatCannotServeItGetsTheReasonAndASwitchOnlyToTakeItBack(): void
    {
        $hidden                = $this->site();
        $hidden->searchVisible = false;
        $html                  = $this->section($hidden);
        $this->assertStringContainsString('data-llms-state="cannot"', $html);
        $this->assertStringContainsString('search engines', $html);
        $this->assertStringNotContainsString('<form', $html);
        $this->assertStringNotContainsString('<pre>', $html, 'no preview of content for a site that asked not to be indexed');

        $stillOn                = $this->site(true);
        $stillOn->searchVisible = false;
        $html                   = $this->section($stillOn);
        $this->assertStringContainsString('still switched on', $html);
        $this->assertStringContainsString('name="publish" value="0"', $html);
        $this->assertStringNotContainsString('name="publish" value="1"', $html);
    }

    public function testAnotherPluginThatCanProduceTheFileIsNamedBeforeSwitchingOn(): void
    {
        $host                                               = $this->site();
        $host->plugins['seo-by-rank-math/rank-math.php']    = '1.0.283';
        $html                                               = $this->section($host);
        $this->assertStringContainsString('Rank Math can also produce an llms.txt', $html);
        $this->assertStringContainsString('name="publish" value="1"', $html, 'the switch is still offered');
    }

    public function testThePageCarriesBothSectionsAndEachFormNamesItsSwitch(): void
    {
        $host = $this->site();
        $page = ReportRenderer::render(array(), ReportRenderer::discoverySection($host, self::ACTION, self::NONCE) . $this->section($host));
        $this->assertStringContainsString('data-discovery-state="cannot"', $page);
        $this->assertStringContainsString('data-llms-state="off"', $page);
        $this->assertStringContainsString('each switch stores one setting', $page);
    }

    public function testOnAStoreWhereWooCommerceServesItsOwnTheOwnerIsWarnedThatThisOneReplacesIt(): void
    {
        $off                                         = $this->site();
        $off->plugins['woocommerce/woocommerce.php'] = '11.4.1';
        $html                                        = $this->section($off);
        $this->assertStringContainsString('WooCommerce (11.4 and later) serves an llms.txt of its own', $html);
        $this->assertStringContainsString('is no longer served', $html);
        $this->assertStringNotContainsString('WooCommerce can also produce', $html, 'one message about WooCommerce, not two');
        $this->assertStringContainsString('name="publish" value="1"', $html, 'the switch is still offered');

        $on                                         = $this->site(true);
        $on->plugins['woocommerce/woocommerce.php'] = '11.4.1';
        $html                                       = $this->section($on);
        $this->assertStringContainsString('own llms.txt is not served. Switch this off to return to it.', $html);
        $this->assertStringContainsString('name="publish" value="0"', $html);

        foreach (array(false, true) as $state) {
            $older                                         = $this->site($state);
            $older->plugins['woocommerce/woocommerce.php'] = '11.3.2';
            $this->assertStringNotContainsString('WooCommerce (11.4', $this->section($older));
            $this->assertStringNotContainsString('own llms.txt is not served', $this->section($older));
        }

        // With an SEO plugin as well, each gets its own sentence.
        $both                                            = $this->site();
        $both->plugins['woocommerce/woocommerce.php']    = '11.4.1';
        $both->plugins['seo-by-rank-math/rank-math.php'] = '1.0.283';
        $html                                            = $this->section($both);
        $this->assertStringContainsString('Rank Math can also produce an llms.txt', $html);
        $this->assertStringContainsString('WooCommerce (11.4 and later) serves', $html);
    }
}
