<?php
/**
 * What a connected agent can do on this site: the abilities the MCP Adapter
 * exposes, grouped by what each ability declares about itself.
 *
 * The grouping repeats the ability author's own declaration. Nothing here
 * runs an ability or checks what it really does.
 *
 * @package ScovantConnect
 */

declare(strict_types=1);

namespace Scovant\Connect\Agents;

use Scovant\Connect\Diagnostics\Host;
use Scovant\Connect\Diagnostics\McpAdapterCheck;

final class AgentActions
{
    public const READS          = 'reads';
    public const READS_PERSONAL = 'reads_personal';
    public const CHANGES        = 'changes';
    public const DELETES        = 'deletes';
    public const UNDECLARED     = 'undeclared';

    public const STATE_NO_API     = 'no_api';
    public const STATE_NO_ADAPTER = 'no_adapter';
    public const STATE_LIST       = 'list';


    private const ROUTE_PREFIX = '/mcp/';

    /** Reads known to return order or customer data, labelled as such on the page. */
    private const PERSONAL_READS = array('woocommerce/orders-query', 'woocommerce/order-notes-query');

    /** The order groups are listed in. */
    private const ORDER = array(self::READS, self::READS_PERSONAL, self::CHANGES, self::DELETES, self::UNDECLARED);

    public static function state(Host $host): string
    {
        if (!$host->abilitiesApiAvailable()) {
            return self::STATE_NO_API;
        }
        return self::adapterVisible($host) ? self::STATE_LIST : self::STATE_NO_ADAPTER;
    }

    /**
     * The adapter can be its own plugin or a copy another plugin carries. Either
     * way its server shows up as a REST route under /mcp/. A server registered
     * under another address is not visible from here.
     */
    private static function adapterVisible(Host $host): bool
    {
        if (in_array(McpAdapterCheck::ADAPTER, $host->activePlugins(), true)) {
            return true;
        }
        foreach ($host->restRoutes() as $route) {
            if (is_string($route) && 0 === strpos($route, self::ROUTE_PREFIX) && strlen($route) > strlen(self::ROUTE_PREFIX)) {
                return true;
            }
        }
        return false;
    }

    /**
     * The adapter's own exposure rule: an explicit `mcp.public` wins, otherwise
     * the general `public` flag is inherited; malformed metadata is not exposed.
     *
     * @param mixed $meta The ability's metadata as registered.
     */
    public static function exposed($meta): bool
    {
        if (!is_array($meta)) {
            return false;
        }
        $mcp = $meta['mcp'] ?? array();
        if (!is_array($mcp)) {
            return false;
        }
        if (isset($mcp['public'])) {
            return (bool) $mcp['public'];
        }
        return true === ($meta['public'] ?? false);
    }

    /**
     * @param mixed $meta The ability's metadata as registered.
     */
    public static function group(string $name, $meta): string
    {
        $annotations = is_array($meta) && isset($meta['annotations']) && is_array($meta['annotations']) ? $meta['annotations'] : null;
        if (null === $annotations) {
            return self::UNDECLARED;
        }
        // WordPress fills in every annotation the author left out with null: null means "not stated".
        $destructive = $annotations['destructive'] ?? false;
        if (true === $destructive) {
            return self::DELETES;
        }
        if (false !== $destructive) {
            return self::UNDECLARED;
        }
        $readonly = $annotations['readonly'] ?? null;
        if (true === $readonly) {
            return in_array($name, self::PERSONAL_READS, true) ? self::READS_PERSONAL : self::READS;
        }
        return false === $readonly ? self::CHANGES : self::UNDECLARED;
    }

    /**
     * True only when the ability says, in so many words, that it reads and does
     * not destroy. Anything unclear is not read-only.
     *
     * @param mixed $meta The ability's metadata as registered.
     */
    public static function declaredReadOnly($meta): bool
    {
        // The name only chooses between the two kinds of read.
        return self::READS === self::group('', $meta);
    }

    /**
     * The abilities the adapter exposes, reads first.
     *
     * @return array<int, array{name: string, label: string, group: string}>
     */
    public static function rows(Host $host): array
    {
        $rows = array();
        foreach ($host->abilityDetails() as $ability) {
            if (!is_array($ability) || !isset($ability['name']) || !is_string($ability['name']) || '' === $ability['name']) {
                continue;
            }
            $meta = $ability['meta'] ?? null;
            if (!self::exposed($meta)) {
                continue;
            }
            $label  = isset($ability['label']) && is_string($ability['label']) && '' !== $ability['label'] ? $ability['label'] : $ability['name'];
            $rows[] = array('name' => $ability['name'], 'label' => $label, 'group' => self::group($ability['name'], $meta));
        }
        usort(
            $rows,
            static function (array $a, array $b): int {
                $byGroup = array_search($a['group'], self::ORDER, true) <=> array_search($b['group'], self::ORDER, true);
                return 0 !== $byGroup ? $byGroup : strcmp($a['name'], $b['name']);
            }
        );
        return $rows;
    }

    /**
     * @param array<int, array{name: string, label: string, group: string}> $rows
     * @return array{total: int, changing: int}
     */
    public static function counts(array $rows): array
    {
        $changing = 0;
        foreach ($rows as $row) {
            if (self::READS !== $row['group'] && self::READS_PERSONAL !== $row['group']) {
                ++$changing;
            }
        }
        return array('total' => count($rows), 'changing' => $changing);
    }
}
