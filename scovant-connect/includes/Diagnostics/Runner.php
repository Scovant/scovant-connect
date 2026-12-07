<?php
/**
 * Runs the checks. A check that throws becomes a "not checked" finding: our
 * own failure is never reported as something missing on the site, and it never
 * costs the other checks or the admin page.
 *
 * @package ScovantConnect
 */

declare(strict_types=1);

namespace Scovant\Connect\Diagnostics;

final class Runner
{
    /** @var Check[] */
    private array $checks;

    /** @param Check[] $checks */
    public function __construct(array $checks)
    {
        $this->checks = $checks;
    }

    public static function standard(): self
    {
        return new self(
            array(
                new EnvironmentCheck(),
                new CrawlFilesCheck(),
                new SeoPluginsCheck(),
                new StoreCheck(),
                new AbilitiesCheck(),
                new McpAdapterCheck(),
                new McpDiscoveryCheck(),
                new AgentActionsCheck(),
                new SiteLinkCheck(),
            )
        );
    }

    /** @return Finding[] */
    public function run(Host $host): array
    {
        $findings = array();
        foreach ($this->checks as $check) {
            try {
                foreach ($check->run($host) as $finding) {
                    $findings[] = $finding;
                }
            } catch (\Throwable $error) {
                $findings[] = new Finding(
                    $check->id(),
                    Finding::NOT_CHECKED,
                    $check->title(),
                    __('This check could not run on this site, so nothing is reported for it.', 'scovant-connect')
                );
            }
        }
        return $findings;
    }
}
