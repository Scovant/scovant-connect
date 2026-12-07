<?php
/**
 * Versions, HTTPS and permalinks.
 *
 * @package ScovantConnect
 */

declare(strict_types=1);

namespace Scovant\Connect\Diagnostics;

final class EnvironmentCheck implements Check
{
    public function id(): string
    {
        return 'environment';
    }

    public function title(): string
    {
        return __('WordPress environment', 'scovant-connect');
    }

    public function run(Host $host): array
    {
        $https = 0 === stripos($host->homeUrl(), 'https://');
        $plain = '' === $host->permalinkStructure();

        return array(
            new Finding(
                'wordpress_version',
                Finding::INFO,
                __('WordPress version', 'scovant-connect'),
                /* translators: %s: WordPress version number. */
                sprintf(__('WordPress %s.', 'scovant-connect'), $host->wpVersion())
            ),
            new Finding(
                'php_version',
                Finding::INFO,
                __('PHP version', 'scovant-connect'),
                /* translators: %s: PHP version number. */
                sprintf(__('PHP %s.', 'scovant-connect'), $host->phpVersion())
            ),
            new Finding(
                'https',
                $https ? Finding::OK : Finding::ATTENTION,
                __('HTTPS', 'scovant-connect'),
                $https
                    ? __('The site address uses HTTPS.', 'scovant-connect')
                    : __('The site address does not use HTTPS. Browser features for AI agents, such as WebMCP, work only on HTTPS pages.', 'scovant-connect')
            ),
            new Finding(
                'permalinks',
                $plain ? Finding::ATTENTION : Finding::OK,
                __('Permalinks', 'scovant-connect'),
                $plain
                    ? __('Permalinks are set to "Plain". Page addresses carry no words, and the REST API is not reachable under /wp-json/.', 'scovant-connect')
                    : __('Permalinks use a readable structure.', 'scovant-connect')
            ),
        );
    }
}
