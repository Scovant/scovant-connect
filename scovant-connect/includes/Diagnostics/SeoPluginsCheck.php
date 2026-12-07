<?php
/**
 * Which SEO plugins are active. Two at once may both output structured data.
 *
 * @package ScovantConnect
 */

declare(strict_types=1);

namespace Scovant\Connect\Diagnostics;

final class SeoPluginsCheck implements Check
{
    public function id(): string
    {
        return 'seo_plugins';
    }

    public function title(): string
    {
        return __('SEO plugins', 'scovant-connect');
    }

    public function run(Host $host): array
    {
        $active = SeoPlugins::active($host);
        $count  = count($active);

        if (0 === $count) {
            $status = Finding::INFO;
            $detail = __('No known SEO plugin is active.', 'scovant-connect');
        } elseif (1 === $count) {
            $status = Finding::INFO;
            /* translators: %s: name and version of an SEO plugin. */
            $detail = sprintf(__('Active: %s.', 'scovant-connect'), SeoPlugins::describe($active));
        } else {
            $status = Finding::ATTENTION;
            /* translators: %s: comma-separated names and versions of SEO plugins. */
            $detail = sprintf(__('More than one SEO plugin is active (%s). Each may output its own structured data and sitemap, and the copies can disagree.', 'scovant-connect'), SeoPlugins::describe($active));
        }

        return array(new Finding('seo_plugins', $status, $this->title(), $detail));
    }
}
