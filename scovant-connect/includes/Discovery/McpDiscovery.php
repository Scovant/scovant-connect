<?php
/**
 * The MCP discovery document this site can publish at /.well-known/mcp.json,
 * and the conditions under which it may be served.
 *
 * Pure: it asks the Host and decides. It never serves an endpoint that is not
 * registered right now, and it reads the stored setting only for a request to
 * the discovery path itself.
 *
 * @package ScovantConnect
 */

declare(strict_types=1);

namespace Scovant\Connect\Discovery;

use Scovant\Connect\Diagnostics\Host;
use Scovant\Connect\Diagnostics\McpAdapterCheck;

final class McpDiscovery
{
    /** The request path, as WordPress parses it (no leading slash). */
    public const PATH = '.well-known/mcp.json';

    /** The plugin's only stored setting: '1' when the owner switched publication on. */
    public const OPTION = 'scovant_connect_publish_mcp_discovery';

    public const STATE_CANNOT = 'cannot';
    public const STATE_OFF    = 'off';
    public const STATE_ON     = 'on';

    private const LITERAL_ROUTE = '#\\A/mcp/[A-Za-z0-9][A-Za-z0-9._-]*(?:/[A-Za-z0-9][A-Za-z0-9._-]*)*\\z#';

    /**
     * The adapter's MCP routes that a client can actually call: plain paths
     * that accept POST. A route that is a pattern is not an address, and a
     * route that only answers GET (WordPress registers such an index for every
     * REST namespace) is not an MCP server, so neither is ever announced.
     *
     * @return string[]
     */
    public static function routes(Host $host): array
    {
        $routes = array();
        foreach ($host->restPostRoutes() as $route) {
            if (1 === preg_match(self::LITERAL_ROUTE, $route)) {
                $routes[] = $route;
            }
        }
        return array_values(array_unique($routes));
    }

    /**
     * Why the file cannot be served on this site; empty when it can.
     *
     * @return string[] any of no_adapter, no_route, not_site_root, plain_permalinks, not_https
     */
    public static function blockers(Host $host): array
    {
        if (!in_array(McpAdapterCheck::ADAPTER, $host->activePlugins(), true)) {
            return array('no_adapter');
        }
        if (array() === self::routes($host)) {
            return array('no_route');
        }
        return SiteConditions::blockers($host);
    }

    /**
     * Server names are the route below /mcp/ with slashes as dashes, made
     * unique: two routes never share an entry.
     *
     * @return array{mcpServers: array<string, array{url: string, transport: string}>}
     */
    public static function document(Host $host): array
    {
        $servers = array();
        foreach (self::routes($host) as $route) {
            $base = str_replace('/', '-', substr($route, strlen('/mcp/')));
            $name = $base;
            for ($n = 2; array_key_exists($name, $servers); $n++) {
                $name = $base . '-' . $n;
            }
            $servers[$name] = array(
                'url'       => $host->restUrl($route),
                'transport' => 'streamable-http',
            );
        }
        return array('mcpServers' => $servers);
    }

    public static function json(Host $host): string
    {
        $document = self::document($host);
        // An object even when a name is numeric: PHP would otherwise emit a JSON list.
        $document['mcpServers'] = (object) $document['mcpServers'];
        return json_encode($document, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
    }

    public static function isOn(Host $host): bool
    {
        return '1' === $host->option(self::OPTION, '0');
    }

    public static function state(Host $host): string
    {
        if (array() !== self::blockers($host)) {
            return self::STATE_CANNOT;
        }
        return self::isOn($host) ? self::STATE_ON : self::STATE_OFF;
    }

    /**
     * The answer to a request, or null when the plugin must stay out of it.
     *
     * @return array{status: int, headers: array<string,string>, body: string}|null
     */
    public static function response(Host $host, string $path, string $method): ?array
    {
        if (self::PATH !== $path || !in_array($method, array('GET', 'HEAD'), true)) {
            return null;
        }
        if (!self::isOn($host) || array() !== self::blockers($host)) {
            return null;
        }
        return array(
            'status'  => 200,
            'headers' => array(
                'Content-Type'  => 'application/json; charset=utf-8',
                'Cache-Control' => 'public, max-age=60',
                'X-Content-Type-Options' => 'nosniff',
            ),
            'body'    => 'HEAD' === $method ? '' : self::json($host),
        );
    }
}
