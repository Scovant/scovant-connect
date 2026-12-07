<?php

declare(strict_types=1);

namespace Scovant\Connect\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Scovant\Connect\Diagnostics\Finding;
use Scovant\Connect\Diagnostics\Runner;
use Scovant\Connect\Tests\FakeHost;

final class DiagnosticsTest extends TestCase
{
    /** @return array<string,Finding> */
    private function findings(FakeHost $host): array
    {
        $byId = array();
        foreach (Runner::standard()->run($host) as $finding) {
            $this->assertArrayNotHasKey($finding->id, $byId, 'finding ids are unique');
            $byId[$finding->id] = $finding;
        }
        return $byId;
    }

    public function testAHealthyStockSiteNeedsNoAttention(): void
    {
        $findings = $this->findings(new FakeHost());
        foreach ($findings as $finding) {
            $this->assertNotSame(Finding::ATTENTION, $finding->status, $finding->id);
            $this->assertNotSame(Finding::NOT_CHECKED, $finding->status, $finding->id);
        }
        $this->assertSame(Finding::INFO, $findings['wordpress_version']->status);
        $this->assertStringContainsString('7.1.5', $findings['wordpress_version']->detail);
        $this->assertStringContainsString('8.3.6', $findings['php_version']->detail);
        $this->assertSame(Finding::OK, $findings['https']->status);
        $this->assertSame(Finding::OK, $findings['search_visibility']->status);
        $this->assertSame(Finding::OK, $findings['sitemap']->status);
        $this->assertSame(Finding::OK, $findings['permalinks']->status);
    }

    public function testPlainHttpNeedsAttention(): void
    {
        $host = new FakeHost();
        $host->home = 'http://shop.example';
        $this->assertSame(Finding::ATTENTION, $this->findings($host)['https']->status);
    }

    public function testDiscouragedSearchVisibilityNeedsAttention(): void
    {
        $host = new FakeHost();
        $host->searchVisible = false;
        $this->assertSame(Finding::ATTENTION, $this->findings($host)['search_visibility']->status);
    }

    public function testAPhysicalRobotsFileIsReportedBecauseWordPressDoesNotControlIt(): void
    {
        $host = new FakeHost();
        $this->assertStringContainsString('generates', $this->findings($host)['robots_file']->detail);
        $host->files = array('robots.txt');
        $finding = $this->findings($host)['robots_file'];
        $this->assertSame(Finding::INFO, $finding->status);
        $this->assertStringContainsString('file', $finding->detail);
    }

    public function testRootFilesAreNotCheckedWhenWordPressIsNotInTheSiteRoot(): void
    {
        // WordPress in a subdirectory: its folder is not where /robots.txt is served from,
        // so "no file here" would be our limit stated as a fact about the site.
        $host = new FakeHost();
        $host->rootIsSiteRoot = false;
        $host->files = array('robots.txt', 'llms.txt');
        $findings = $this->findings($host);
        foreach (array('robots_file', 'llms_txt') as $id) {
            $this->assertSame(Finding::NOT_CHECKED, $findings[$id]->status, $id);
            $this->assertStringContainsString('subdirectory', $findings[$id]->detail);
        }
        $this->assertSame(Finding::OK, $findings['search_visibility']->status);
    }

    public function testDiscouragedSearchVisibilitySaysWhatWordPressDoes(): void
    {
        $host = new FakeHost();
        $host->searchVisible = false;
        $detail = $this->findings($host)['search_visibility']->detail;
        $this->assertStringContainsString('noindex', $detail);
        $this->assertStringNotContainsString('Many AI crawlers', $detail);
    }

    public function testNoSitemapSourceNeedsAttention(): void
    {
        $host = new FakeHost();
        $host->coreSitemaps = false;
        $this->assertSame(Finding::ATTENTION, $this->findings($host)['sitemap']->status);
        // An SEO plugin that replaces the core sitemap is a sitemap source.
        $host->plugins = array('wordpress-seo/wp-seo.php' => '26.0');
        $finding = $this->findings($host)['sitemap'];
        $this->assertSame(Finding::OK, $finding->status);
        $this->assertStringContainsString('Yoast SEO', $finding->detail);
    }

    public function testPlainPermalinksNeedAttention(): void
    {
        $host = new FakeHost();
        $host->permalinks = '';
        $this->assertSame(Finding::ATTENTION, $this->findings($host)['permalinks']->status);
    }

    public function testLlmsTxtIsOptionalAndNeverADefect(): void
    {
        $host = new FakeHost();
        $this->assertSame(Finding::INFO, $this->findings($host)['llms_txt']->status);
        $host->files = array('llms.txt');
        $this->assertSame(Finding::OK, $this->findings($host)['llms_txt']->status);
    }

    public function testTwoSeoPluginsNeedAttention(): void
    {
        $host = new FakeHost();
        $this->assertSame(Finding::INFO, $this->findings($host)['seo_plugins']->status);
        $host->plugins = array('wordpress-seo/wp-seo.php' => '26.0');
        $one = $this->findings($host)['seo_plugins'];
        $this->assertSame(Finding::INFO, $one->status);
        $this->assertStringContainsString('Yoast SEO 26.0', $one->detail);
        $host->plugins['seo-by-rank-math/rank-math.php'] = '1.0.250';
        $two = $this->findings($host)['seo_plugins'];
        $this->assertSame(Finding::ATTENTION, $two->status);
        $this->assertStringContainsString('Rank Math', $two->detail);
    }

    public function testWooCommerceFindingsAppearOnlyWithWooCommerce(): void
    {
        $host = new FakeHost();
        $without = $this->findings($host);
        $this->assertSame(Finding::INFO, $without['woocommerce']->status);
        $this->assertArrayNotHasKey('store_visibility', $without);

        $host->plugins = array('woocommerce/woocommerce.php' => '11.3.1');
        $with = $this->findings($host);
        $this->assertStringContainsString('11.3.1', $with['woocommerce']->detail);
        $this->assertSame(Finding::OK, $with['store_visibility']->status);

        $host->options['woocommerce_coming_soon'] = 'yes';
        $this->assertSame(Finding::ATTENTION, $this->findings($host)['store_visibility']->status);
        $this->assertStringContainsString('whole site', $this->findings($host)['store_visibility']->detail);

        // WooCommerce can hide only the store pages and leave the rest of the site open.
        $host->options['woocommerce_store_pages_only'] = 'yes';
        $pagesOnly = $this->findings($host)['store_visibility'];
        $this->assertSame(Finding::ATTENTION, $pagesOnly->status);
        $this->assertStringContainsString('store pages', $pagesOnly->detail);
        $this->assertStringNotContainsString('whole site', $pagesOnly->detail);
    }

    public function testAbilitiesAreCountedWhenTheApiExists(): void
    {
        $host = new FakeHost();
        $host->abilities = array('core/get-site-info', 'woocommerce/products-list', 'woocommerce/orders-list');
        $finding = $this->findings($host)['abilities_api'];
        $this->assertSame(Finding::OK, $finding->status);
        $this->assertStringContainsString('3', $finding->detail);

        $host->abilitiesApi = false;
        $absent = $this->findings($host)['abilities_api'];
        $this->assertSame(Finding::INFO, $absent->status);
        $this->assertStringNotContainsString('3', $absent->detail);
    }

    public function testAnAbilityListingFailureIsNotCheckedNotAbsent(): void
    {
        $host = new FakeHost();
        $host->failAbilities = new \RuntimeException('registry not ready');
        $findings = $this->findings($host);
        $this->assertSame(Finding::NOT_CHECKED, $findings['abilities_api']->status);
        // One failing check never costs the others.
        $this->assertSame(Finding::OK, $findings['https']->status);
        $this->assertArrayHasKey('mcp_adapter', $findings);
    }

    public function testTheMcpAdapterIsReportedWithItsRouteAndItsSignInRequirement(): void
    {
        $host = new FakeHost();
        $none = $this->findings($host)['mcp_adapter'];
        $this->assertSame(Finding::INFO, $none->status);

        $host->plugins = array('mcp-adapter/mcp-adapter.php' => '0.7.2');
        $host->routes = array('/wp/v2/posts', '/mcp/mcp-adapter-default-server');
        $active = $this->findings($host)['mcp_adapter'];
        $this->assertSame(Finding::OK, $active->status);
        $this->assertStringContainsString('0.7.2', $active->detail);
        $this->assertStringContainsString('/wp-json/mcp/mcp-adapter-default-server', $active->detail);
        $this->assertStringContainsString('signed-in', $active->detail);

        // Active but no MCP route registered: say so, do not call it working.
        $host->routes = array('/wp/v2/posts');
        $this->assertSame(Finding::ATTENTION, $this->findings($host)['mcp_adapter']->status);
    }

    public function testNoFindingEverClaimsAScore(): void
    {
        $host = new FakeHost();
        $host->plugins = array('woocommerce/woocommerce.php' => '11.3.1', 'mcp-adapter/mcp-adapter.php' => '0.7.2');
        foreach ($this->findings($host) as $finding) {
            foreach (array('score', 'rating', 'grade') as $word) {
                $this->assertStringNotContainsStringIgnoringCase($word, $finding->title . ' ' . $finding->detail, $finding->id);
            }
        }
    }
}
