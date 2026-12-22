<?php
/**
 * The llms.txt this site can serve: a short Markdown index of what is already
 * public, built at request time, and the conditions under which it is served.
 *
 * Pure: it asks the Host and decides. The Host is asked for public content
 * only, and every item is checked again here, so nothing that is not public
 * can be listed even if the site hands it over.
 *
 * @package ScovantConnect
 */

declare(strict_types=1);

namespace Scovant\Connect\Content;

use Scovant\Connect\Diagnostics\Host;
use Scovant\Connect\Discovery\SiteConditions;

final class LlmsTxt
{
    /** The request path, as WordPress parses it (no leading slash). */
    public const PATH = 'llms.txt';

    /** '1' when the owner switched the file on. */
    public const OPTION = 'scovant_connect_publish_llms_txt';

    /** Links per section: an index of where to start, not a sitemap. */
    public const LIMIT = 20;

    public const STATE_CANNOT = 'cannot';
    public const STATE_OFF    = 'off';
    public const STATE_ON     = 'on';

    private const WOOCOMMERCE = 'woocommerce/woocommerce.php';
    private const TEXT_LIMIT  = 200;

    /**
     * The first WooCommerce release that answers /llms.txt itself (checked 2026-12-22: absent
     * in 11.3.2, present in 11.4.0). It does so by default while the store is open and nothing
     * else answers; this plugin answers first when its own switch is on.
     */
    private const WOOCOMMERCE_SERVES_FROM = '11.4.0';

    /** Plugins found (2026-12-03, real installs) to ship an llms.txt feature of their own. */
    private const OTHER_GENERATORS = array(
        'wordpress-seo/wp-seo.php'                    => 'Yoast SEO',
        'wordpress-seo-premium/wp-seo-premium.php'    => 'Yoast SEO Premium',
        'seo-by-rank-math/rank-math.php'              => 'Rank Math',
        'all-in-one-seo-pack/all_in_one_seo_pack.php' => 'All in One SEO',
    );

    /** @return string[] names of active plugins that can produce an llms.txt themselves */
    public static function otherGenerators(Host $host): array
    {
        $names = array();
        foreach ($host->activePlugins() as $basename) {
            if (isset(self::OTHER_GENERATORS[$basename])) {
                $names[] = self::OTHER_GENERATORS[$basename];
            }
        }
        if (self::wooCommerceServesItsOwn($host)) {
            $names[] = 'WooCommerce';
        }
        return $names;
    }

    /** Whether the active WooCommerce is a release that answers /llms.txt itself. */
    public static function wooCommerceServesItsOwn(Host $host): bool
    {
        $version = $host->pluginVersion(self::WOOCOMMERCE);
        return null !== $version && version_compare($version, self::WOOCOMMERCE_SERVES_FROM, '>=');
    }

    /**
     * Why the file cannot be served on this site; empty when it can.
     *
     * @return string[] any of search_hidden, coming_soon, not_site_root, plain_permalinks, not_https,
     *                  file_exists, nothing_to_list
     */
    public static function blockers(Host $host): array
    {
        $early = self::blockersBeforeContent($host);
        if (array() !== $early) {
            return $early;
        }
        return array() === self::sections($host) ? array('nothing_to_list') : array();
    }

    public static function isOn(Host $host): bool
    {
        return '1' === $host->option(self::OPTION, '0');
    }

    public static function state(Host $host): string
    {
        return self::view($host)['state'];
    }

    public static function document(Host $host): string
    {
        return self::render($host, self::sections($host));
    }

    /**
     * Everything the admin page needs, with the content read once.
     *
     * @return array{state: string, blockers: string[], on: bool, document: string}
     */
    public static function view(Host $host): array
    {
        $on       = self::isOn($host);
        $blockers = self::blockersBeforeContent($host);
        $sections = array();
        if (array() === $blockers) {
            $sections = self::sections($host);
            if (array() === $sections) {
                $blockers = array('nothing_to_list');
            }
        }
        if (array() !== $blockers) {
            return array('state' => self::STATE_CANNOT, 'blockers' => $blockers, 'on' => $on, 'document' => '');
        }
        return array(
            'state'    => $on ? self::STATE_ON : self::STATE_OFF,
            'blockers' => array(),
            'on'       => $on,
            'document' => self::render($host, $sections),
        );
    }

    /**
     * The answer to a request, or null when the plugin must stay out of it.
     * The content is read once, and only when the file is switched on.
     *
     * @return array{status: int, headers: array<string,string>, body: string}|null
     */
    public static function response(Host $host, string $path, string $method): ?array
    {
        if (self::PATH !== $path || !in_array($method, array('GET', 'HEAD'), true)) {
            return null;
        }
        if (!self::isOn($host) || array() !== self::blockersBeforeContent($host)) {
            return null;
        }
        $sections = self::sections($host);
        if (array() === $sections) {
            return null;
        }
        return array(
            'status'  => 200,
            'headers' => array(
                'Content-Type'           => 'text/markdown; charset=utf-8',
                'Cache-Control'          => 'public, max-age=300',
                'X-Content-Type-Options' => 'nosniff',
            ),
            'body'    => 'HEAD' === $method ? '' : self::render($host, $sections),
        );
    }

    /** The conditions that need no content read. */
    private static function blockersBeforeContent(Host $host): array
    {
        if (!$host->isSearchVisible()) {
            return array('search_hidden');
        }
        if (self::storeIsActive($host) && self::comingSoon($host) && !self::storePagesOnly($host)) {
            return array('coming_soon');
        }
        $site = SiteConditions::blockers($host);
        if (array() !== $site) {
            return $site;
        }
        return $host->hasRootFile(self::PATH) ? array('file_exists') : array();
    }

    /** @param array<string, array<int, array{text: string, url: string}>> $sections */
    private static function render(Host $host, array $sections): string
    {
        $title = self::escape(self::plain($host->siteTitle()));
        if ('' === $title) {
            // The host name of the site's own address; no URL parser needed for that.
            $title = 1 === preg_match('#^[a-z][a-z0-9+.-]*://(?:[^/?\#@]*@)?([^/?\#:]+)#i', $host->homeUrl(), $found) ? $found[1] : '';
        }
        $out     = '# ' . $title . "\n";
        $tagline = self::escape(self::plain($host->siteTagline()));
        if ('' !== $tagline) {
            $out .= "\n> " . $tagline . "\n";
        }
        foreach ($sections as $heading => $links) {
            $out .= "\n## " . $heading . "\n\n";
            foreach ($links as $link) {
                $out .= '- [' . $link['text'] . '](' . $link['url'] . ")\n";
            }
        }
        return $out;
    }

    /** @return array<string, array<int, array{text: string, url: string}>> heading => links; empty sections left out */
    private static function sections(Host $host): array
    {
        $wanted = array('page' => 'Pages', 'post' => 'Posts');
        if (self::storeIsActive($host) && !self::comingSoon($host)) {
            $wanted['product'] = 'Products';
        }
        $sections = array();
        foreach ($wanted as $type => $heading) {
            $links = array();
            foreach ($host->contentItems($type, self::LIMIT) as $item) {
                $link = self::link($host, $item);
                if (null !== $link && count($links) < self::LIMIT) {
                    $links[] = $link;
                }
            }
            if (array() !== $links) {
                $sections[$heading] = $links;
            }
        }
        return $sections;
    }

    /**
     * One list entry, or null for anything that is not a public item of this site.
     *
     * @param mixed $item
     * @return array{text: string, url: string}|null
     */
    private static function link(Host $host, $item): ?array
    {
        if (!is_array($item)) {
            return null;
        }
        $public = isset($item['status'], $item['password'], $item['hidden'])
            && 'publish' === $item['status'] && false === $item['password'] && false === $item['hidden'];
        if (!$public || !isset($item['url']) || !is_string($item['url'])) {
            return null;
        }
        $url = self::url($host, $item['url']);
        if (null === $url) {
            return null;
        }
        $text = self::escape(self::plain(isset($item['title']) && is_string($item['title']) ? $item['title'] : ''));
        return array('text' => '' === $text ? self::escape($url) : $text, 'url' => $url);
    }

    /** A URL on this site, safe inside a Markdown link; null for anything else. */
    private static function url(Host $host, string $url): ?string
    {
        $home = rtrim($host->homeUrl(), '/') . '/';
        if (0 !== strpos($url, $home) || 1 === preg_match('/[\x00-\x1f\x7f<>"\\\\]/', $url)) {
            return null;
        }
        return str_replace(array(' ', '(', ')'), array('%20', '%28', '%29'), $url);
    }

    /** One line of plain text: no tags, no entities, no line breaks, bounded length. */
    private static function plain(string $text): string
    {
        $text = html_entity_decode(wp_strip_all_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = trim((string) preg_replace('/[\s\x00-\x1f\x7f]+/u', ' ', $text));
        if (function_exists('mb_substr')) {
            return rtrim(mb_substr($text, 0, self::TEXT_LIMIT, 'UTF-8'));
        }
        return rtrim(substr($text, 0, self::TEXT_LIMIT));
    }

    /**
     * Text that cannot open or close a Markdown link, start an autolink or
     * carry raw HTML. The characters are replaced, not escaped: a simple link
     * reader (a regular expression, as many are) does not honour a backslash
     * escape and would still see "](" as the start of a URL. Angle brackets
     * can reappear after entities are decoded ("&lt;img&gt;"), so they are
     * replaced here, after decoding.
     */
    private static function escape(string $text): string
    {
        return str_replace(
            array('\\', '[', ']', '<', '>'),
            array('/', '(', ')', "\u{2039}", "\u{203A}"),
            $text
        );
    }

    private static function storeIsActive(Host $host): bool
    {
        return in_array(self::WOOCOMMERCE, $host->activePlugins(), true);
    }

    private static function comingSoon(Host $host): bool
    {
        return 'yes' === $host->option('woocommerce_coming_soon', 'no');
    }

    private static function storePagesOnly(Host $host): bool
    {
        return 'yes' === $host->option('woocommerce_store_pages_only', 'no');
    }
}
