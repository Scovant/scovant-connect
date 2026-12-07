<?php
/**
 * Read-only mode for agents: while the owner has it switched on, an agent's
 * call — through the MCP Adapter, or on WordPress's abilities REST route with
 * an application password — may only run an ability that declares itself
 * read-only. Everything else, and everything that cannot be read, is
 * refused. Off by default.
 *
 * The rule trusts what each ability declares. An ability that calls itself
 * read-only but changes data is not caught.
 *
 * @package ScovantConnect
 */

declare(strict_types=1);

namespace Scovant\Connect\Agents;

use Scovant\Connect\Diagnostics\Host;

final class ReadOnlyMode
{
    public const OPTION = 'scovant_connect_agents_read_only';

    /** The adapter's tool that runs any other ability; judged by the ability it is asked to run. */
    public const CARRIER = 'mcp-adapter/execute-ability';

    public static function isOn(Host $host): bool
    {
        return '1' === $host->option(self::OPTION, '0');
    }

    /**
     * Why this call is refused, or null when it may go ahead.
     *
     * @param string|null $ability The ability behind the tool being called; null when the tool has none.
     * @param mixed       $args    The call's arguments.
     */
    public static function refusal(Host $host, ?string $ability, $args): ?string
    {
        if (!self::isOn($host)) {
            return null;
        }

        $target = $ability;
        if (self::CARRIER === $ability) {
            $target = is_array($args) && isset($args['ability_name']) && is_string($args['ability_name']) ? $args['ability_name'] : null;
        }
        if (null === $target || '' === $target) {
            return __('This site allows agents to read only, and this call does not say which ability it runs.', 'scovant-connect');
        }

        try {
            foreach ($host->abilityDetails() as $candidate) {
                if (is_array($candidate) && isset($candidate['name']) && $candidate['name'] === $target) {
                    if (AgentActions::declaredReadOnly($candidate['meta'] ?? null)) {
                        return null;
                    }
                    break;
                }
            }
        } catch (\Throwable $error) {
            // Not being able to read the declaration is not permission.
            unset($error);
        }

        /* translators: %s: name of an ability, e.g. woocommerce/product-update. */
        return sprintf(__('This site allows agents to read only. "%s" is not declared read-only, so it was not run.', 'scovant-connect'), $target);
    }
}
