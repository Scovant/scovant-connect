<?php
/**
 * SEO plugins that output their own sitemap and structured data.
 *
 * @package ScovantConnect
 */

declare(strict_types=1);

namespace Scovant\Connect\Diagnostics;

final class SeoPlugins
{
    /** Plugin basename => name as its author writes it. */
    public const KNOWN = array(
        'wordpress-seo/wp-seo.php'                    => 'Yoast SEO',
        'wordpress-seo-premium/wp-seo-premium.php'    => 'Yoast SEO Premium',
        'seo-by-rank-math/rank-math.php'              => 'Rank Math',
        'all-in-one-seo-pack/all_in_one_seo_pack.php' => 'All in One SEO',
        'wp-seopress/seopress.php'                    => 'SEOPress',
        'autodescription/autodescription.php'         => 'The SEO Framework',
    );

    /** @return array<string,string> name => version ("" when unknown) of the active ones */
    public static function active(Host $host): array
    {
        $active = array();
        foreach ($host->activePlugins() as $basename) {
            if (isset(self::KNOWN[$basename])) {
                $active[self::KNOWN[$basename]] = (string) $host->pluginVersion($basename);
            }
        }
        return $active;
    }

    /** @param array<string,string> $active */
    public static function describe(array $active): string
    {
        $parts = array();
        foreach ($active as $name => $version) {
            $parts[] = '' === $version ? $name : $name . ' ' . $version;
        }
        return implode(', ', $parts);
    }
}
