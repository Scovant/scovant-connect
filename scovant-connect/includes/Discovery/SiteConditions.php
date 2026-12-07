<?php
/**
 * Whether WordPress can answer a file at the root of this site's address.
 * Shared by everything the plugin serves there.
 *
 * @package ScovantConnect
 */

declare(strict_types=1);

namespace Scovant\Connect\Discovery;

use Scovant\Connect\Diagnostics\Host;

final class SiteConditions
{
    /** @return string[] any of not_site_root, plain_permalinks, not_https */
    public static function blockers(Host $host): array
    {
        $blockers = array();
        if (!$host->wordPressDirectoryIsSiteRoot()) {
            $blockers[] = 'not_site_root';
        }
        $permalinks = $host->permalinkStructure();
        // With "index.php" permalinks the web server passes only /index.php/… to WordPress.
        if ('' === $permalinks || 0 === strpos(ltrim($permalinks, '/'), 'index.php')) {
            $blockers[] = 'plain_permalinks';
        }
        $https = 0 === stripos($host->homeUrl(), 'https://');
        if (!$https && !in_array($host->environmentType(), array('local', 'development'), true)) {
            $blockers[] = 'not_https';
        }
        return $blockers;
    }

    /** One sentence for each reason; $file is the address, e.g. "/llms.txt". */
    public static function text(string $blocker, string $file): string
    {
        switch ($blocker) {
            case 'not_site_root':
                /* translators: %s: address of a file, e.g. /llms.txt */
                return sprintf(__('WordPress does not serve the root of this site address, so it cannot answer %s.', 'scovant-connect'), $file);
            case 'plain_permalinks':
                /* translators: %s: address of a file, e.g. /llms.txt */
                return sprintf(__('Plain or index.php permalinks are in use, so the web server does not pass %s to WordPress. Choose another permalinks structure first.', 'scovant-connect'), $file);
            case 'not_https':
                return __('The site address is not HTTPS. This file is offered only on HTTPS sites.', 'scovant-connect');
        }
        return __('This site cannot serve the file.', 'scovant-connect');
    }
}
