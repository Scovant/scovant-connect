<?php
/**
 * The official MCP Adapter plugin: active or not, and whether its REST route
 * is registered.
 *
 * @package ScovantConnect
 */

declare(strict_types=1);

namespace Scovant\Connect\Diagnostics;

final class McpAdapterCheck implements Check
{
    public const ADAPTER      = 'mcp-adapter/mcp-adapter.php';
    private const ROUTE_PREFIX = '/mcp/';

    public function id(): string
    {
        return 'mcp_adapter';
    }

    public function title(): string
    {
        return __('MCP Adapter', 'scovant-connect');
    }

    public function run(Host $host): array
    {
        if (!in_array(self::ADAPTER, $host->activePlugins(), true)) {
            return array(
                new Finding('mcp_adapter', Finding::INFO, $this->title(), __('The MCP Adapter plugin is not active, so this site offers no MCP server through it.', 'scovant-connect')),
            );
        }

        $version = (string) $host->pluginVersion(self::ADAPTER);
        $route   = null;
        foreach ($host->restRoutes() as $candidate) {
            if (0 === strpos($candidate, self::ROUTE_PREFIX) && strlen($candidate) > strlen(self::ROUTE_PREFIX)) {
                $route = $candidate;
                break;
            }
        }

        if (null === $route) {
            return array(
                new Finding(
                    'mcp_adapter',
                    Finding::ATTENTION,
                    $this->title(),
                    /* translators: %s: MCP Adapter version number. */
                    sprintf(__('MCP Adapter %s is active, but no MCP route is registered in the REST API.', 'scovant-connect'), $version)
                ),
            );
        }

        return array(
            new Finding(
                'mcp_adapter',
                Finding::OK,
                $this->title(),
                sprintf(
                    /* translators: 1: MCP Adapter version number, 2: URL path of the MCP server. */
                    __('MCP Adapter %1$s is active. Its server is at %2$s and answers only a signed-in WordPress user (for example, with an Application Password); a scanner without credentials cannot list its tools.', 'scovant-connect'),
                    $version,
                    '/wp-json' . $route
                )
            ),
        );
    }
}
