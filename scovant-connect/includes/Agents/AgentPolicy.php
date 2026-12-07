<?php
/**
 * The two agent switches taken together: read-only mode, then the
 * customer-data switch. One place, so that every path an agent's call can
 * arrive on is held to the same rules.
 *
 * @package ScovantConnect
 */

declare(strict_types=1);

namespace Scovant\Connect\Agents;

use Scovant\Connect\Diagnostics\Host;

final class AgentPolicy
{
    public const ERROR_CODE = 'scovant_connect_agent_refused';

    public static function anyOn(Host $host): bool
    {
        return ReadOnlyMode::isOn($host) || CustomerData::isOn($host);
    }

    /**
     * @param string|null $ability The ability behind the call; null when there is none.
     * @param mixed       $args    The call's arguments.
     */
    public static function refusal(Host $host, ?string $ability, $args): ?string
    {
        $readOnly = ReadOnlyMode::refusal($host, $ability, $args);
        return null !== $readOnly ? $readOnly : CustomerData::refusal($host, $ability, $args);
    }
}
