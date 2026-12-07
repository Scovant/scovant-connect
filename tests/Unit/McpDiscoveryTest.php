<?php

declare(strict_types=1);

namespace Scovant\Connect\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Scovant\Connect\Diagnostics\Finding;
use Scovant\Connect\Diagnostics\McpAdapterCheck;
use Scovant\Connect\Diagnostics\Runner;
use Scovant\Connect\Discovery\McpDiscovery;
use Scovant\Connect\Tests\FakeHost;

final class McpDiscoveryTest extends TestCase
{
    private const ROUTE = '/mcp/mcp-adapter-default-server';

    private function shop(bool $on = false): FakeHost
    {
        $host          = new FakeHost();
        $host->plugins = array(McpAdapterCheck::ADAPTER => '0.7.2');
        $host->routes  = array('/', '/wp/v2/posts', '/mcp', self::ROUTE);
        if ($on) {
            $host->options[McpDiscovery::OPTION] = '1';
        }
        return $host;
    }

    public function testTheDocumentForAStockShopIsTheGoldenFile(): void
    {
        $golden = (string) file_get_contents(dirname(__DIR__) . '/fixtures/mcp-discovery.golden.json');
        $this->assertSame($golden, McpDiscovery::json($this->shop()));
    }

    public function testEveryLiteralAdapterRouteIsPublishedAndPatternsAreNot(): void
    {
        $host         = $this->shop();
        $host->routes = array('/mcp', self::ROUTE, '/mcp/second/server', '/mcp/(?P<id>[\w-]+)', '/mcp/x"y', '/other/mcp/z');
        $servers      = McpDiscovery::document($host)['mcpServers'];
        $this->assertSame(array('mcp-adapter-default-server', 'second-server'), array_keys($servers));
        $this->assertSame('https://shop.example/wp-json/mcp/second/server', $servers['second-server']['url']);
    }

    public function testARouteThatDoesNotAcceptPostIsNotAnMcpServer(): void
    {
        // WordPress registers a GET-only index for every REST namespace, before the real route.
        $host                = $this->shop();
        $host->routes        = array('/mcp/v1', '/mcp/v1/server');
        $host->getOnlyRoutes = array('/mcp/v1');
        $this->assertSame(array('/mcp/v1/server'), McpDiscovery::routes($host));
        $host->getOnlyRoutes = array('/mcp/v1', '/mcp/v1/server');
        $this->assertSame(array('no_route'), McpDiscovery::blockers($host));
    }

    public function testOddRouteNamesStillGiveAnObjectWithUniqueNames(): void
    {
        $host         = $this->shop();
        $host->routes = array('/mcp/0', '/mcp/a/b', '/mcp/a-b', '/mcp/..', '/mcp/.hidden', "/mcp/x\n");
        $this->assertSame(array('/mcp/0', '/mcp/a/b', '/mcp/a-b'), McpDiscovery::routes($host));
        $decoded = json_decode(McpDiscovery::json($host), false);
        $this->assertIsObject($decoded->mcpServers, 'a numeric name must not turn the map into a list');
        $names = array_keys(get_object_vars($decoded->mcpServers));
        $this->assertCount(3, $names);
        $this->assertSame('https://shop.example/wp-json/mcp/0', $decoded->mcpServers->{'0'}->url);
        $urls = array_map(static function ($server) { return $server->url; }, array_values(get_object_vars($decoded->mcpServers)));
        $this->assertContains('https://shop.example/wp-json/mcp/a/b', $urls);
        $this->assertContains('https://shop.example/wp-json/mcp/a-b', $urls);
    }

    public function testIndexPhpPermalinksAreTreatedLikePlainOnes(): void
    {
        $host             = $this->shop(true);
        $host->permalinks = '/index.php/%postname%/';
        $this->assertSame(array('plain_permalinks'), McpDiscovery::blockers($host));
    }

    public function testTheResponseForbidsSniffing(): void
    {
        $response = McpDiscovery::response($this->shop(true), McpDiscovery::PATH, 'GET');
        $this->assertSame('nosniff', $response['headers']['X-Content-Type-Options']);
    }

    /** @return array<string,array{0:callable,1:string}> */
    public static function blockerCases(): array
    {
        return array(
            'adapter inactive' => array(static function (FakeHost $h): void { $h->plugins = array(); }, 'no_adapter'),
            'no MCP route'     => array(static function (FakeHost $h): void { $h->routes = array('/mcp', '/mcp/(?P<id>\d+)'); }, 'no_route'),
            'subdirectory'     => array(static function (FakeHost $h): void { $h->rootIsSiteRoot = false; }, 'not_site_root'),
            'plain permalinks' => array(static function (FakeHost $h): void { $h->permalinks = ''; }, 'plain_permalinks'),
            'plain http'       => array(static function (FakeHost $h): void { $h->home = 'http://shop.example'; }, 'not_https'),
        );
    }

    /** @dataProvider blockerCases */
    public function testEachMissingConditionBlocksPublicationEvenWhenSwitchedOn(callable $break, string $reason): void
    {
        $host = $this->shop(true);
        $this->assertSame(array(), McpDiscovery::blockers($host));
        $this->assertNotNull(McpDiscovery::response($host, McpDiscovery::PATH, 'GET'));

        $break($host);
        $this->assertSame(array($reason), McpDiscovery::blockers($host));
        $this->assertSame('cannot', McpDiscovery::state($host));
        $this->assertNull(McpDiscovery::response($host, McpDiscovery::PATH, 'GET'));
    }

    public function testPlainHttpIsAllowedOnlyOnALocalOrDevelopmentSite(): void
    {
        $host       = $this->shop();
        $host->home = 'http://localhost:8089';
        $this->assertSame(array('not_https'), McpDiscovery::blockers($host));
        foreach (array('local', 'development') as $type) {
            $host->environment = $type;
            $this->assertSame(array(), McpDiscovery::blockers($host), $type);
        }
        $host->environment = 'staging';
        $this->assertSame(array('not_https'), McpDiscovery::blockers($host));
    }

    public function testNothingIsServedUntilTheOwnerSwitchesItOn(): void
    {
        $host = $this->shop();
        $this->assertSame('off', McpDiscovery::state($host));
        $this->assertNull(McpDiscovery::response($host, McpDiscovery::PATH, 'GET'));
        foreach (array('0', '', false, 'yes', 1) as $notOn) {
            $host->options[McpDiscovery::OPTION] = $notOn;
            $this->assertFalse(McpDiscovery::isOn($host));
        }
        $host->options[McpDiscovery::OPTION] = '1';
        $this->assertSame('on', McpDiscovery::state($host));
    }

    public function testTheResponseIsCacheableJsonAndOnlyForThatPathAndGetOrHead(): void
    {
        $host     = $this->shop(true);
        $response = McpDiscovery::response($host, '.well-known/mcp.json', 'GET');
        $this->assertSame(200, $response['status']);
        $this->assertSame('application/json; charset=utf-8', $response['headers']['Content-Type']);
        $this->assertSame('public, max-age=60', $response['headers']['Cache-Control']);
        $this->assertSame(McpDiscovery::json($host), $response['body']);

        $head = McpDiscovery::response($host, McpDiscovery::PATH, 'HEAD');
        $this->assertSame('', $head['body']);
        $this->assertSame($response['headers'], $head['headers']);

        foreach (array('POST', 'PUT', 'DELETE', 'OPTIONS', '') as $method) {
            $this->assertNull(McpDiscovery::response($host, McpDiscovery::PATH, $method), $method);
        }
        foreach (array('', 'well-known/mcp.json', '.well-known/mcp.json/x', '.well-known/MCP.json', 'shop/.well-known/mcp.json') as $path) {
            $this->assertNull(McpDiscovery::response($host, $path, 'GET'), $path);
        }
    }

    public function testAnyOtherRequestNeverReadsTheOption(): void
    {
        $host = $this->shop(true);
        McpDiscovery::response($host, 'some/page', 'GET');
        $this->assertSame(array(), $host->optionReads);
        McpDiscovery::response($host, McpDiscovery::PATH, 'GET');
        $this->assertSame(array(McpDiscovery::OPTION), $host->optionReads);
    }

    public function testTheFindingSaysSwitchedOnAndNeverPublished(): void
    {
        $find = static function (FakeHost $host): Finding {
            foreach (Runner::standard()->run($host) as $finding) {
                if ('mcp_discovery' === $finding->id) {
                    return $finding;
                }
            }
            throw new \RuntimeException('no mcp_discovery finding');
        };

        $none = $find(new FakeHost());
        $this->assertSame(Finding::INFO, $none->status);
        $this->assertStringContainsString('MCP Adapter', $none->detail);

        $off = $find($this->shop());
        $this->assertSame(Finding::INFO, $off->status);
        $this->assertStringContainsString('switched off', $off->detail);

        $on = $find($this->shop(true));
        $this->assertSame(Finding::OK, $on->status);
        $this->assertStringContainsString('switched on', $on->detail);
        $this->assertStringContainsString('/.well-known/mcp.json', $on->detail);
        $this->assertStringNotContainsStringIgnoringCase('published', $on->detail);

        $host        = $this->shop(true);
        $host->files = array('.well-known/mcp.json');
        $file        = $find($host);
        $this->assertSame(Finding::INFO, $file->status);
        $this->assertStringContainsString('already exists', $file->detail);

        $blocked             = $this->shop(true);
        $blocked->permalinks = '';
        $this->assertStringContainsString('permalinks', $find($blocked)->detail);
        // Still switched on underneath: the owner is told it will come back.
        $this->assertStringContainsString('still switched on', $find($blocked)->detail);
        $this->assertStringContainsString('still switched on', $file->detail);
        $offAndBlocked             = $this->shop();
        $offAndBlocked->permalinks = '';
        $this->assertStringNotContainsString('still switched on', $find($offAndBlocked)->detail);
    }
}
