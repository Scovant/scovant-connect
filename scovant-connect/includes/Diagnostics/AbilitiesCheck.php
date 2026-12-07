<?php
/**
 * The WordPress Abilities API: whether it exists here and how many abilities
 * are registered. Abilities are what an MCP server on this site can offer.
 *
 * @package ScovantConnect
 */

declare(strict_types=1);

namespace Scovant\Connect\Diagnostics;

final class AbilitiesCheck implements Check
{
    public function id(): string
    {
        return 'abilities_api';
    }

    public function title(): string
    {
        return __('Abilities API', 'scovant-connect');
    }

    public function run(Host $host): array
    {
        if (!$host->abilitiesApiAvailable()) {
            return array(
                new Finding('abilities_api', Finding::INFO, $this->title(), __('This WordPress version does not include the Abilities API.', 'scovant-connect')),
            );
        }

        $count = count($host->abilityNames());

        return array(
            new Finding(
                'abilities_api',
                Finding::OK,
                $this->title(),
                /* translators: %d: number of registered abilities. */
                sprintf(__('The Abilities API is available. Registered abilities: %d.', 'scovant-connect'), $count)
            ),
        );
    }
}
