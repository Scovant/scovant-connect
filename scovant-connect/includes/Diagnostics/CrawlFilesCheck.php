<?php
/**
 * What crawlers are told: search visibility, robots.txt, sitemap, llms.txt.
 *
 * @package ScovantConnect
 */

declare(strict_types=1);

namespace Scovant\Connect\Diagnostics;

use Scovant\Connect\Content\LlmsTxt;
use Scovant\Connect\Discovery\SiteConditions;

final class CrawlFilesCheck implements Check
{
    public function id(): string
    {
        return 'crawl_files';
    }

    public function title(): string
    {
        return __('Crawler files', 'scovant-connect');
    }

    /** One sentence for each reason the plugin cannot serve an llms.txt here. */
    public static function llmsBlockerText(string $blocker): string
    {
        switch ($blocker) {
            case 'search_hidden':
                return __('Settings → Reading asks search engines not to index this site, so an llms.txt is not offered.', 'scovant-connect');
            case 'coming_soon':
                return __('The store is in "Coming soon" mode, so an llms.txt is not offered until the site is open.', 'scovant-connect');
            case 'file_exists':
                return __('An llms.txt file exists in the site root. The web server delivers that file, so this plugin leaves it alone.', 'scovant-connect');
            case 'nothing_to_list':
                return __('There is no published page, post or product to list yet, so there is nothing to put in an llms.txt.', 'scovant-connect');
        }
        return SiteConditions::text($blocker, '/llms.txt');
    }

    public static function llmsStillOnText(): string
    {
        return __('The llms.txt is still switched on, so it will be served again as soon as this changes. You can switch it off below.', 'scovant-connect');
    }

    /** Said when another active plugin can produce an llms.txt of its own. */
    public static function llmsOtherGeneratorText(Host $host): string
    {
        $names = LlmsTxt::otherGenerators($host);
        if (array() === $names) {
            return '';
        }
        /* translators: %s: comma-separated plugin names. */
        return sprintf(__('%s can also produce an llms.txt. Open /llms.txt first to see whether it already does; if you switch this one on, this one answers.', 'scovant-connect'), implode(', ', $names));
    }

    private static function llmsFinding(Host $host, bool $fileExists): Finding
    {
        $title = __('llms.txt', 'scovant-connect');
        if ($fileExists) {
            return new Finding('llms_txt', Finding::OK, $title, __('An llms.txt file exists in the site root.', 'scovant-connect'));
        }
        $view     = LlmsTxt::view($host);
        $stillOn  = $view['on'] ? ' ' . self::llmsStillOnText() : '';
        $blockers = $view['blockers'];
        if (array() !== $blockers) {
            return new Finding('llms_txt', Finding::INFO, $title, self::llmsBlockerText($blockers[0]) . $stillOn);
        }
        if ($view['on']) {
            return new Finding('llms_txt', Finding::OK, $title, __('The llms.txt is switched on at /llms.txt. Open the link below to confirm that your web server delivers it.', 'scovant-connect'));
        }
        $other = self::llmsOtherGeneratorText($host);
        return new Finding(
            'llms_txt',
            Finding::INFO,
            $title,
            __('There is no llms.txt. The file is optional; you can switch one on below.', 'scovant-connect') . ('' === $other ? '' : ' ' . $other)
        );
    }

    public function run(Host $host): array
    {
        $visible = $host->isSearchVisible();
        $robots  = $host->hasRootFile('robots.txt');
        $llms    = $host->hasRootFile('llms.txt');
        $seo     = SeoPlugins::active($host);
        $core    = $host->coreSitemapsEnabled();

        if ($core) {
            $sitemap = new Finding(
                'sitemap',
                Finding::OK,
                __('Sitemap', 'scovant-connect'),
                __('The WordPress sitemap (/wp-sitemap.xml) is enabled.', 'scovant-connect')
            );
        } elseif (array() !== $seo) {
            $sitemap = new Finding(
                'sitemap',
                Finding::OK,
                __('Sitemap', 'scovant-connect'),
                /* translators: %s: comma-separated names of SEO plugins. */
                sprintf(__('The WordPress sitemap is off; an SEO plugin that provides its own is active (%s).', 'scovant-connect'), SeoPlugins::describe($seo))
            );
        } else {
            $sitemap = new Finding(
                'sitemap',
                Finding::ATTENTION,
                __('Sitemap', 'scovant-connect'),
                __('The WordPress sitemap is off and no SEO plugin that provides one was found.', 'scovant-connect')
            );
        }

        if ($host->wordPressDirectoryIsSiteRoot()) {
            $robotsFinding = new Finding(
                'robots_file',
                Finding::INFO,
                __('robots.txt', 'scovant-connect'),
                $robots
                    ? __('A robots.txt file exists in the site root. It is served as is; WordPress settings and plugins do not change it.', 'scovant-connect')
                    : __('There is no robots.txt file in the site root, so WordPress generates one.', 'scovant-connect')
            );
            $llmsFinding = self::llmsFinding($host, $llms);
        } else {
            $elsewhere     = __('WordPress is installed in a subdirectory or serves the site under a path, so the site root is outside what this plugin reads. This was not checked.', 'scovant-connect');
            $robotsFinding = new Finding('robots_file', Finding::NOT_CHECKED, __('robots.txt', 'scovant-connect'), $elsewhere);
            $llmsFinding   = new Finding('llms_txt', Finding::NOT_CHECKED, __('llms.txt', 'scovant-connect'), $elsewhere);
        }

        return array(
            new Finding(
                'search_visibility',
                $visible ? Finding::OK : Finding::ATTENTION,
                __('Search visibility', 'scovant-connect'),
                $visible
                    ? __('WordPress does not discourage search engines from indexing this site.', 'scovant-connect')
                    : __('Settings → Reading asks search engines not to index this site. WordPress then adds a "noindex, nofollow" robots tag to every page and turns its sitemap off.', 'scovant-connect')
            ),
            $robotsFinding,
            $sitemap,
            $llmsFinding,
        );
    }
}
