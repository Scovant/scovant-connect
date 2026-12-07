<?php
/**
 * Whether this site's MCP server can be found: the state of the optional
 * discovery file at /.well-known/mcp.json.
 *
 * @package ScovantConnect
 */

declare(strict_types=1);

namespace Scovant\Connect\Diagnostics;

use Scovant\Connect\Discovery\McpDiscovery;

final class McpDiscoveryCheck implements Check
{
    public const ROOT_FILE = '.well-known/mcp.json';

    public function id(): string
    {
        return 'mcp_discovery';
    }

    public function title(): string
    {
        return __('MCP discovery file', 'scovant-connect');
    }

    /** One sentence for each reason the file cannot be served here. */
    public static function blockerText(string $blocker): string
    {
        switch ($blocker) {
            case 'no_adapter':
                return __('The MCP Adapter plugin is not active, so there is no MCP server to announce.', 'scovant-connect');
            case 'no_route':
                return __('The MCP Adapter is active but has registered no MCP server address, so there is nothing to announce.', 'scovant-connect');
            case 'not_site_root':
            case 'plain_permalinks':
            case 'not_https':
                return \Scovant\Connect\Discovery\SiteConditions::text($blocker, '/.well-known/mcp.json');
        }
        return __('This site cannot serve the discovery file.', 'scovant-connect');
    }

    /** Said when the file cannot be served but the owner's switch is still on. */
    public static function stillOnText(): string
    {
        return __('The discovery file is still switched on, so it will be served again as soon as this changes. You can switch it off below.', 'scovant-connect');
    }

    public function run(Host $host): array
    {
        $stillOn  = McpDiscovery::isOn($host) ? ' ' . self::stillOnText() : '';
        $blockers = McpDiscovery::blockers($host);
        if (array() !== $blockers) {
            return array(new Finding('mcp_discovery', Finding::INFO, $this->title(), self::blockerText($blockers[0]) . $stillOn));
        }

        if ($host->hasRootFile(self::ROOT_FILE)) {
            return array(
                new Finding(
                    'mcp_discovery',
                    Finding::INFO,
                    $this->title(),
                    __('A file /.well-known/mcp.json already exists in the site root. The web server delivers that file, so the switch below has no effect on it.', 'scovant-connect') . $stillOn
                ),
            );
        }

        if (!McpDiscovery::isOn($host)) {
            return array(
                new Finding(
                    'mcp_discovery',
                    Finding::INFO,
                    $this->title(),
                    __('The discovery file is switched off: a client that does not already know the MCP server address cannot find it. You can switch it on below.', 'scovant-connect')
                ),
            );
        }

        return array(
            new Finding(
                'mcp_discovery',
                Finding::OK,
                $this->title(),
                __('The discovery file is switched on at /.well-known/mcp.json. Open the link below to confirm that your web server delivers it.', 'scovant-connect')
            ),
        );
    }
}
