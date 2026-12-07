<?php
/**
 * Applies the agent switches (read-only mode, no customer data) where the MCP Adapter is about to run something for
 * an agent: a tool call, a prompt, a resource read. The adapter offers a
 * filter at each of those points that may stop the call with an error.
 *
 * Only calls that come through the adapter pass here. WordPress's own REST
 * route for running abilities is held to the same rules by RestGuard; the
 * WordPress admin, other REST routes and code are not touched.
 *
 * @package ScovantConnect
 */

declare(strict_types=1);

namespace Scovant\Connect\Agents;

use Scovant\Connect\Diagnostics\Host;
use Scovant\Connect\Diagnostics\WordPressHost;

final class Guard
{
    /** Late, so that a filter of another plugin cannot quietly undo a refusal it ran before. */
    public const PRIORITY = 100000;

    public static function register(): void
    {
        foreach (array('mcp_adapter_pre_tool_call', 'mcp_adapter_pre_prompt_get', 'mcp_adapter_pre_resource_read') as $hook) {
            add_filter($hook, array(self::class, 'filter'), self::PRIORITY, 4);
        }
    }

    /**
     * @param mixed $args      The call's arguments, or an error an earlier filter returned.
     * @param mixed $name      The tool, prompt or resource name (not used: the ability decides).
     * @param mixed $component The adapter's object for the tool, prompt or resource.
     * @param mixed $server    The adapter's server (not used).
     * @return mixed The arguments unchanged, or a WP_Error that stops the call.
     */
    public static function filter($args, $name = null, $component = null, $server = null)
    {
        unset($name, $server);
        return self::decide(new WordPressHost(), $args, $component);
    }

    /**
     * @param mixed $args
     * @param mixed $component
     * @return mixed
     */
    public static function decide(Host $host, $args, $component)
    {
        if (is_wp_error($args)) {
            return $args;
        }
        $refusal = AgentPolicy::refusal($host, self::abilityBehind($component), $args);
        return null === $refusal ? $args : new \WP_Error(AgentPolicy::ERROR_CODE, $refusal);
    }

    /**
     * The ability a tool, prompt or resource runs, as the adapter itself records it.
     *
     * @param mixed $component
     */
    private static function abilityBehind($component): ?string
    {
        if (!is_object($component) || !method_exists($component, 'get_observability_context')) {
            return null;
        }
        try {
            $context = $component->get_observability_context();
        } catch (\Throwable $error) {
            return null;
        }
        $name = is_array($context) && isset($context['ability_name']) ? $context['ability_name'] : null;
        return is_string($name) && '' !== $name ? $name : null;
    }
}
