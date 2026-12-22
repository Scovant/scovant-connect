<?php

declare(strict_types=1);

namespace Scovant\Connect\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Scovant\Connect\Content\LlmsTxt;
use Scovant\Connect\Diagnostics\Finding;
use Scovant\Connect\Diagnostics\Runner;
use Scovant\Connect\Tests\FakeHost;

final class LlmsTxtTest extends TestCase
{
    /** @param array<string,mixed> $extra */
    private static function item(string $title, string $url, array $extra = array()): array
    {
        return array_merge(array('title' => $title, 'url' => $url, 'status' => 'publish', 'password' => false, 'hidden' => false), $extra);
    }

    private function shop(bool $on = false): FakeHost
    {
        $host          = new FakeHost();
        $host->tagline = 'Hand-made things, shipped weekly.';
        $host->plugins = array('woocommerce/woocommerce.php' => '11.3.1');
        $host->content = array(
            'page'    => array(self::item('Home', 'https://shop.example/'), self::item('About us', 'https://shop.example/about/')),
            'post'    => array(self::item('Spring collection', 'https://shop.example/spring-collection/')),
            'product' => array(self::item('Blue mug', 'https://shop.example/product/blue-mug/')),
        );
        if ($on) {
            $host->options[LlmsTxt::OPTION] = '1';
        }
        return $host;
    }

    public function testTheDocumentForAStockShopIsTheGoldenFile(): void
    {
        $golden = (string) file_get_contents(dirname(__DIR__) . '/fixtures/llms.golden.txt');
        $this->assertSame($golden, LlmsTxt::document($this->shop()));
    }

    public function testNothingThatIsNotPublicIsEverListedWhateverTheSiteReturns(): void
    {
        $host                   = $this->shop();
        $host->content['post'] = array(
            self::item('Public', 'https://shop.example/public/'),
            self::item('Draft', 'https://shop.example/?p=7', array('status' => 'draft')),
            self::item('Private', 'https://shop.example/private/', array('status' => 'private')),
            self::item('Scheduled', 'https://shop.example/later/', array('status' => 'future')),
            self::item('Pending', 'https://shop.example/pending/', array('status' => 'pending')),
            self::item('Trashed', 'https://shop.example/trash/', array('status' => 'trash')),
            self::item('Locked', 'https://shop.example/locked/', array('password' => true)),
            self::item('No status', 'https://shop.example/nostatus/', array('status' => null)),
            array('title' => 'No fields', 'url' => 'https://shop.example/nofields/'),
            'not even an array',
        );
        $host->content['product'] = array(
            self::item('Shown', 'https://shop.example/product/shown/'),
            self::item('Hidden', 'https://shop.example/product/hidden/', array('hidden' => true)),
        );
        $document = LlmsTxt::document($host);
        $this->assertStringContainsString('[Public](https://shop.example/public/)', $document);
        $this->assertStringContainsString('[Shown](', $document);
        foreach (array('Draft', 'Private', 'Scheduled', 'Pending', 'Trashed', 'Locked', 'No status', 'No fields', 'Hidden', 'not even') as $leak) {
            $this->assertStringNotContainsString($leak, $document, $leak);
        }
    }

    public function testASiteWithoutATitleIsHeadedByItsHostName(): void
    {
        foreach (array('https://shop.example' => 'shop.example', 'https://shop.example:8443/blog' => 'shop.example', 'https://user@shop.example/' => 'shop.example', 'HTTPS://Shop.Example/' => 'Shop.Example') as $home => $heading) {
            $host        = $this->shop();
            $host->title = '  ';
            $host->home  = $home;
            $host->content = array('page' => array(self::item('Home', rtrim($home, '/') . '/')));
            $this->assertStringStartsWith('# ' . $heading . "\n", LlmsTxt::document($host), $home);
        }
    }

    public function testATitleFromTheSiteCannotBreakTheMarkdownOrAddALink(): void
    {
        $host                   = $this->shop();
        $host->content['post'] = array(
            self::item("Sale](https://evil.example) [x", 'https://shop.example/a/'),
            self::item("Two\nlines\r\n# and a heading", 'https://shop.example/b/'),
            self::item('<b>Bold</b> &amp; <script>alert(1)</script>plain', 'https://shop.example/c/'),
            self::item('   ', 'https://shop.example/untitled/'),
            self::item('Odd url', 'https://shop.example/a (b)/c d'),
            self::item('Not web', 'javascript:alert(1)'),
            self::item('Elsewhere', 'https://evil.example/x'),
            self::item(str_repeat('long ', 100), 'https://shop.example/long/'),
        );
        $document = LlmsTxt::document($host);
        $links    = array();
        // The same naive reading Scovant Core's own parser uses.
        preg_match_all('/\[(?:[^\]]*)\]\((https?:\/\/[^)]+)\)/', $document, $links);
        foreach ($links[1] as $url) {
            $this->assertStringStartsWith('https://shop.example/', $url, 'only this site is ever linked');
        }
        $this->assertCount(9, $links[1]);
        $this->assertStringContainsString('- [Sale)(https://evil.example) (x](https://shop.example/a/)', $document);
        $this->assertStringContainsString('- [Two lines # and a heading](https://shop.example/b/)', $document);
        $this->assertStringContainsString('- [Bold & plain](https://shop.example/c/)', $document, 'a script element goes with its contents, as WordPress strips it');
        $this->assertStringContainsString('- [https://shop.example/untitled/](https://shop.example/untitled/)', $document);
        $this->assertStringContainsString('(https://shop.example/a%20%28b%29/c%20d)', $document);
        $this->assertStringNotContainsString('javascript:', $document);
        $this->assertStringNotContainsString('Elsewhere', $document);
        foreach (explode("\n", $document) as $line) {
            $this->assertLessThanOrEqual(400, strlen($line));
            $this->assertDoesNotMatchRegularExpression('/^#{1,6} (?!Example Shop$|Pages$|Posts$|Products$)/', $line, 'no heading from site text');
        }
    }

    public function testEntityEncodedMarkupInATitleNeverBecomesMarkup(): void
    {
        $host                   = $this->shop();
        $host->title            = '[Evil](https://evil.example/h1) &lt;b&gt;';
        $host->tagline          = '&lt;script&gt;alert(1)&lt;/script&gt;';
        $host->content['post'] = array(
            self::item('&lt;img src=x onerror=alert(1)&gt;', 'https://shop.example/a/'),
            self::item('&lt;https://evil.example&gt;', 'https://shop.example/b/'),
            self::item('&lt;a href="https://evil.example"&gt;click&lt;/a&gt;', 'https://shop.example/c/'),
            self::item('&amp;lt;b&amp;gt; twice encoded', 'https://shop.example/d/'),
            self::item('Price < 5 and > 3', 'https://shop.example/e/'),
        );
        $document = LlmsTxt::document($host);
        $this->assertStringNotContainsString('<', $document);
        $this->assertStringNotContainsString('>', str_replace("\n> ", '', $document), 'no angle bracket except the tagline marker');
        $this->assertStringStartsWith("# (Evil)(https://evil.example/h1) \u{2039}b\u{203A}\n", $document);
        $links = array();
        preg_match_all('/\[(?:[^\]]*)\]\((https?:\/\/[^)]+)\)/', $document, $links);
        foreach ($links[1] as $url) {
            $this->assertStringStartsWith('https://shop.example/', $url);
        }
        $this->assertStringContainsString("- [Price \u{2039} 5 and \u{203A} 3](https://shop.example/e/)", $document);
    }

    public function testOneRequestAsksTheSiteForEachKindOfContentOnce(): void
    {
        $host = $this->shop(true);
        LlmsTxt::response($host, LlmsTxt::PATH, 'GET');
        $this->assertSame(array('page', 'post', 'product'), array_column($host->contentReads, 0));

        $forPage = $this->shop();
        $view    = LlmsTxt::view($forPage);
        $this->assertSame(array('page', 'post', 'product'), array_column($forPage->contentReads, 0));
        $this->assertSame(array('state' => 'off', 'blockers' => array(), 'on' => false, 'document' => LlmsTxt::document($this->shop())), $view);
        $blocked                = $this->shop(true);
        $blocked->searchVisible = false;
        $this->assertSame(array('state' => 'cannot', 'blockers' => array('search_hidden'), 'on' => true, 'document' => ''), LlmsTxt::view($blocked));
        $this->assertSame(array(), $blocked->contentReads, 'a site that asked not to be indexed is not even queried');
    }

    public function testTheSiteTitleAndTaglineAreOneLineOfPlainText(): void
    {
        $host          = $this->shop();
        $host->title   = "My <i>Shop</i>\n## Injected";
        $host->tagline = "First\n\n## Second [x](https://evil.example)";
        $document      = LlmsTxt::document($host);
        $lines         = explode("\n", $document);
        $this->assertSame('# My Shop ## Injected', $lines[0]);
        $this->assertSame('> First ## Second (x)(https://evil.example)', $lines[2]);
        $host->tagline = 'ends with a backslash \\';
        $host->content = array('page' => array(self::item('Trailing \\', 'https://shop.example/t/')));
        $this->assertStringContainsString('- [Trailing /](https://shop.example/t/)', LlmsTxt::document($host));
        $host->title = '  ';
        $this->assertStringStartsWith("# shop.example\n", LlmsTxt::document($host));
    }

    public function testSectionsAreBoundedOmittedWhenEmptyAndProductsNeedAnOpenStore(): void
    {
        $host                   = $this->shop();
        $host->tagline          = '';
        $host->content['post'] = array();
        $many                   = array();
        for ($i = 1; $i <= 30; $i++) {
            $many[] = self::item('Page ' . $i, 'https://shop.example/p' . $i . '/');
        }
        $host->content['page'] = $many;
        $document               = LlmsTxt::document($host);
        $this->assertStringNotContainsString('## Posts', $document);
        $this->assertStringNotContainsString("\n> ", $document);
        $this->assertSame(LlmsTxt::LIMIT, substr_count($document, '- [Page '));
        $this->assertStringContainsString('## Products', $document);
        foreach ($host->contentReads as $read) {
            $this->assertLessThanOrEqual(LlmsTxt::LIMIT, $read[1], 'the site is never asked for more than the limit');
        }

        $noStore          = $this->shop();
        $noStore->plugins = array();
        $this->assertStringNotContainsString('## Products', LlmsTxt::document($noStore));
        $this->assertNotContains('product', array_column($noStore->contentReads, 0));

        $storePagesOnly                                          = $this->shop();
        $storePagesOnly->options['woocommerce_coming_soon']      = 'yes';
        $storePagesOnly->options['woocommerce_store_pages_only'] = 'yes';
        $this->assertSame(array(), LlmsTxt::blockers($storePagesOnly));
        $this->assertStringNotContainsString('## Products', LlmsTxt::document($storePagesOnly));
    }

    /** @return array<string,array{0:callable,1:string}> */
    public static function blockerCases(): array
    {
        return array(
            'search engines discouraged' => array(static function (FakeHost $h): void { $h->searchVisible = false; }, 'search_hidden'),
            'whole site coming soon'     => array(static function (FakeHost $h): void { $h->options['woocommerce_coming_soon'] = 'yes'; }, 'coming_soon'),
            'subdirectory'               => array(static function (FakeHost $h): void { $h->rootIsSiteRoot = false; }, 'not_site_root'),
            'plain permalinks'           => array(static function (FakeHost $h): void { $h->permalinks = ''; }, 'plain_permalinks'),
            'plain http'                 => array(static function (FakeHost $h): void { $h->home = 'http://shop.example'; }, 'not_https'),
            'a real file exists'         => array(static function (FakeHost $h): void { $h->files = array('llms.txt'); }, 'file_exists'),
            'nothing public to list'     => array(static function (FakeHost $h): void { $h->content = array(); }, 'nothing_to_list'),
        );
    }

    /** @dataProvider blockerCases */
    public function testEachMissingConditionBlocksTheFileEvenWhenSwitchedOn(callable $break, string $reason): void
    {
        $host = $this->shop(true);
        $this->assertSame(array(), LlmsTxt::blockers($host));
        $this->assertNotNull(LlmsTxt::response($host, LlmsTxt::PATH, 'GET'));
        $break($host);
        $this->assertSame(array($reason), LlmsTxt::blockers($host));
        $this->assertSame('cannot', LlmsTxt::state($host));
        $this->assertNull(LlmsTxt::response($host, LlmsTxt::PATH, 'GET'));
    }

    public function testNothingIsServedUntilSwitchedOnAndOnlyForThatPathAndGetOrHead(): void
    {
        $off = $this->shop();
        $this->assertSame('off', LlmsTxt::state($off));
        $this->assertNull(LlmsTxt::response($off, LlmsTxt::PATH, 'GET'));

        $host     = $this->shop(true);
        $response = LlmsTxt::response($host, 'llms.txt', 'GET');
        $this->assertSame(200, $response['status']);
        $this->assertSame('text/markdown; charset=utf-8', $response['headers']['Content-Type']);
        $this->assertSame('public, max-age=300', $response['headers']['Cache-Control']);
        $this->assertSame('nosniff', $response['headers']['X-Content-Type-Options']);
        $this->assertSame(LlmsTxt::document($host), $response['body']);
        $this->assertSame('', LlmsTxt::response($host, LlmsTxt::PATH, 'HEAD')['body']);
        foreach (array('POST', 'DELETE', '') as $method) {
            $this->assertNull(LlmsTxt::response($host, LlmsTxt::PATH, $method));
        }
        foreach (array('', 'LLMS.txt', 'llms.txt/x', 'blog/llms.txt', 'llms-full.txt') as $path) {
            $this->assertNull(LlmsTxt::response($host, $path, 'GET'), $path);
        }
    }

    public function testAnyOtherRequestReadsNeitherTheOptionNorTheContent(): void
    {
        $host = $this->shop(true);
        LlmsTxt::response($host, 'some/page', 'GET');
        $this->assertSame(array(), $host->optionReads);
        $this->assertSame(array(), $host->contentReads);
        $off = $this->shop();
        LlmsTxt::response($off, LlmsTxt::PATH, 'GET');
        $this->assertSame(array(), $off->contentReads, 'switched off: the content is not queried for a visitor');
    }

    public function testTheSwitchesAreIndependent(): void
    {
        $host = $this->shop(true);
        $this->assertNotSame(LlmsTxt::OPTION, \Scovant\Connect\Discovery\McpDiscovery::OPTION);
        $this->assertFalse(\Scovant\Connect\Discovery\McpDiscovery::isOn($host));
    }

    public function testTheFindingReportsTheStateAndNamesAnotherGenerator(): void
    {
        $find = static function (FakeHost $host): Finding {
            foreach (Runner::standard()->run($host) as $finding) {
                if ('llms_txt' === $finding->id) {
                    return $finding;
                }
            }
            throw new \RuntimeException('no llms_txt finding');
        };
        $off = $find($this->shop());
        $this->assertSame(Finding::INFO, $off->status);
        $this->assertStringContainsString('optional', $off->detail);
        $this->assertStringContainsString('switch', $off->detail);

        $on = $find($this->shop(true));
        $this->assertSame(Finding::OK, $on->status);
        $this->assertStringContainsString('switched on', $on->detail);
        $this->assertStringNotContainsStringIgnoringCase('published', $on->detail);

        $blocked                = $this->shop(true);
        $blocked->searchVisible = false;
        $this->assertStringContainsString('still switched on', $find($blocked)->detail);

        $withYoast                                      = $this->shop();
        $withYoast->plugins['wordpress-seo/wp-seo.php'] = '29.0';
        $this->assertStringContainsString('Yoast SEO', $find($withYoast)->detail);
        $this->assertSame(array('Yoast SEO'), LlmsTxt::otherGenerators($withYoast));
        $withSeoPress                                     = $this->shop();
        $withSeoPress->plugins['wp-seopress/seopress.php'] = '10.4';
        $this->assertSame(array(), LlmsTxt::otherGenerators($withSeoPress));
    }

    public function testWooCommerceThatServesItsOwnLlmsTxtIsNamedAndTheFindingDoesNotSayThereIsNone(): void
    {
        $find = static function (FakeHost $host): Finding {
            foreach (Runner::standard()->run($host) as $finding) {
                if ('llms_txt' === $finding->id) {
                    return $finding;
                }
            }
            throw new \RuntimeException('no llms_txt finding');
        };
        // WooCommerce 11.4.0 is the first release that answers /llms.txt itself.
        foreach (array('11.4.0', '11.4.1', '12.0.0') as $version) {
            $host                                         = $this->shop();
            $host->plugins['woocommerce/woocommerce.php'] = $version;
            $this->assertSame(array('WooCommerce'), LlmsTxt::otherGenerators($host), $version);
            $detail = $find($host)->detail;
            $this->assertStringContainsString('WooCommerce', $detail, $version);
            $this->assertStringNotContainsString('There is no llms.txt', $detail, $version);
            $this->assertStringContainsString('switch', $detail, $version);
            $this->assertStringContainsString('is no longer served', $detail, $version);

            $on                                         = $this->shop(true);
            $on->plugins['woocommerce/woocommerce.php'] = $version;
            $this->assertSame(Finding::OK, $find($on)->status);
            $this->assertStringContainsString('WooCommerce\'s own llms.txt is not served', $find($on)->detail, $version);
        }
        $this->assertStringNotContainsString('WooCommerce', $find($this->shop(true))->detail, '11.3.1 serves none');

        $older                                         = $this->shop();
        $older->plugins['woocommerce/woocommerce.php'] = '11.3.2';
        $this->assertSame(array(), LlmsTxt::otherGenerators($older));
        $this->assertStringContainsString('There is no llms.txt', $find($older)->detail);

        // In "Coming soon" mode neither plugin serves the file; the blocker is the whole message.
        $soon                                         = $this->shop();
        $soon->plugins['woocommerce/woocommerce.php'] = '11.4.1';
        $soon->options['woocommerce_coming_soon']     = 'yes';
        $this->assertStringContainsString('Coming soon', $find($soon)->detail);
        $this->assertStringNotContainsString('can also produce', $find($soon)->detail);

        // Another generator of any kind: the plugin cannot know that there is no file.
        $yoast                                      = $this->shop();
        $yoast->plugins['wordpress-seo/wp-seo.php'] = '29.0';
        $this->assertStringNotContainsString('There is no llms.txt', $find($yoast)->detail);
    }
}
