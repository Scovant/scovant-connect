<?php
/**
 * What connected agents can do: how many abilities the MCP Adapter exposes,
 * how many of them change data, and whether read-only mode is on.
 *
 * @package ScovantConnect
 */

declare(strict_types=1);

namespace Scovant\Connect\Diagnostics;

use Scovant\Connect\Agents\AgentActions;
use Scovant\Connect\Agents\ReadOnlyMode;

final class AgentActionsCheck implements Check
{
    public function id(): string
    {
        return 'agent_actions';
    }

    public function title(): string
    {
        return __('What agents can do', 'scovant-connect');
    }

    public function run(Host $host): array
    {
        $state = AgentActions::state($host);
        if (AgentActions::STATE_NO_API === $state) {
            return array($this->finding(Finding::INFO, __('This WordPress version has no abilities, so there is nothing for an agent to call.', 'scovant-connect')));
        }
        if (AgentActions::STATE_NO_ADAPTER === $state) {
            return array($this->finding(Finding::INFO, __('The MCP Adapter plugin is not active and no MCP server is registered at the usual address, so there is no list to show. A server that another plugin registers elsewhere is something this page cannot see.', 'scovant-connect')));
        }

        $counts = AgentActions::counts(AgentActions::rows($host));
        if (ReadOnlyMode::isOn($host)) {
            return array(
                $this->finding(
                    Finding::OK,
                    sprintf(
                        /* translators: 1: number of abilities, 2: number of them that change data. */
                        __('Read-only mode for agents is on. %1$d abilities are open to a connected agent; calls to the %2$d that are not declared read-only are refused.', 'scovant-connect'),
                        $counts['total'],
                        $counts['changing']
                    )
                ),
            );
        }
        if (0 === $counts['changing']) {
            return array(
                $this->finding(
                    Finding::OK,
                    /* translators: %d: number of abilities. */
                    sprintf(__('%d abilities are open to a connected agent, and all of them are declared read-only.', 'scovant-connect'), $counts['total'])
                ),
            );
        }
        return array(
            $this->finding(
                Finding::INFO,
                sprintf(
                    /* translators: 1: number of abilities, 2: number of them that change data. */
                    __('%1$d abilities are open to a connected agent that signs in as a user allowed to run them; %2$d of them can change or delete data. The list is below.', 'scovant-connect'),
                    $counts['total'],
                    $counts['changing']
                )
            ),
        );
    }

    private function finding(string $status, string $detail): Finding
    {
        return new Finding('agent_actions', $status, $this->title(), $detail);
    }
}
