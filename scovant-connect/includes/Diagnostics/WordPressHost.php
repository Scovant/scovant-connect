<?php
/**
 * The real site: every Host method answered from WordPress itself.
 *
 * Local reads only. No HTTP requests, no writes.
 *
 * @package ScovantConnect
 */

declare(strict_types=1);

namespace Scovant\Connect\Diagnostics;

final class WordPressHost implements Host
{
    public function wpVersion(): string
    {
        return (string) get_bloginfo('version');
    }

    public function phpVersion(): string
    {
        return PHP_VERSION;
    }

    public function homeUrl(): string
    {
        return (string) home_url('/');
    }

    public function isSearchVisible(): bool
    {
        return '0' !== (string) get_option('blog_public', '1');
    }

    public function wordPressDirectoryIsSiteRoot(): bool
    {
        $home = untrailingslashit((string) home_url());
        $site = untrailingslashit((string) site_url());
        $path = (string) wp_parse_url($home, PHP_URL_PATH);
        return $home === $site && '' === trim($path, '/');
    }

    public function hasRootFile(string $name): bool
    {
        // A fixed set of names: this never reads a path taken from input.
        if (!in_array($name, array('robots.txt', 'llms.txt', '.well-known/mcp.json'), true)) {
            return false;
        }
        return is_file(ABSPATH . $name);
    }

    public function permalinkStructure(): string
    {
        return (string) get_option('permalink_structure', '');
    }

    public function coreSitemapsEnabled(): bool
    {
        if (!function_exists('wp_sitemaps_get_server')) {
            return false;
        }
        return (bool) wp_sitemaps_get_server()->sitemaps_enabled();
    }

    public function activePlugins(): array
    {
        $active = (array) get_option('active_plugins', array());
        if (is_multisite()) {
            $active = array_merge($active, array_keys((array) get_site_option('active_sitewide_plugins', array())));
        }
        return array_values(array_unique(array_filter($active, 'is_string')));
    }

    public function pluginVersion(string $basename): ?string
    {
        if (!function_exists('get_plugin_data')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        $file = WP_PLUGIN_DIR . '/' . $basename;
        if (0 !== validate_file($basename) || !is_file($file)) {
            return null;
        }
        $data    = get_plugin_data($file, false, false);
        $version = isset($data['Version']) ? (string) $data['Version'] : '';
        return '' === $version ? null : $version;
    }

    public function abilitiesApiAvailable(): bool
    {
        return function_exists('wp_get_abilities');
    }

    public function abilityNames(): array
    {
        $names = array();
        foreach (wp_get_abilities() as $ability) {
            if (is_object($ability) && method_exists($ability, 'get_name')) {
                $names[] = (string) $ability->get_name();
            }
        }
        return $names;
    }

    public function abilityDetails(): array
    {
        if (!function_exists('wp_get_abilities')) {
            return array();
        }
        $details = array();
        foreach (wp_get_abilities() as $ability) {
            if (!is_object($ability) || !method_exists($ability, 'get_name')) {
                continue;
            }
            $details[] = array(
                'name'  => (string) $ability->get_name(),
                'label' => method_exists($ability, 'get_label') ? (string) $ability->get_label() : '',
                'meta'  => method_exists($ability, 'get_meta') ? $ability->get_meta() : null,
            );
        }
        return $details;
    }

    public function requestUsedApplicationPassword(): bool
    {
        return function_exists('rest_get_authenticated_app_password') && null !== rest_get_authenticated_app_password();
    }

    public function restRoutes(): array
    {
        return array_map('strval', array_keys(rest_get_server()->get_routes()));
    }

    public function siteTitle(): string
    {
        return (string) get_bloginfo('name');
    }

    public function siteTagline(): string
    {
        return (string) get_bloginfo('description');
    }

    public function contentItems(string $type, int $limit): array
    {
        if (!in_array($type, array('page', 'post', 'product'), true) || $limit < 1 || !post_type_exists($type)) {
            return array();
        }
        // Read as a signed-out visitor, whoever is asking: plugins that hide
        // content from visitors filter by the current user, and the document
        // is public and cacheable. Restored before returning.
        $asker = get_current_user_id();
        wp_set_current_user(0);
        try {
            return $this->publicItems($type, $limit);
        } finally {
            wp_set_current_user($asker);
        }
    }

    /** @return array<int, array{title: string, url: string, status: string, password: bool, hidden: bool}> */
    private function publicItems(string $type, int $limit): array
    {
        $query = array(
            'post_type'              => $type,
            'post_status'            => 'publish',
            'has_password'           => false,
            'posts_per_page'         => $limit,
            'orderby'                => 'page' === $type ? array('menu_order' => 'ASC', 'title' => 'ASC') : array('date' => 'DESC'),
            'no_found_rows'          => true,
            'ignore_sticky_posts'    => true,
            'update_post_meta_cache' => false,
            'suppress_filters'       => false,
        );
        $hiddenTerms = array();
        $posts       = array();
        if ('page' === $type) {
            // Pages that only make sense to a signed-in shopper are not an index entry,
            // and neither is the shop page of a store that is not open yet.
            $skip = array();
            foreach (array('woocommerce_cart_page_id', 'woocommerce_checkout_page_id', 'woocommerce_myaccount_page_id') as $option) {
                $skip[] = (int) get_option($option, 0);
            }
            if ('yes' === get_option('woocommerce_coming_soon', 'no')) {
                $skip[] = (int) get_option('woocommerce_shop_page_id', 0);
            }
            // The front page goes first, even on a site with more pages than the limit.
            $front = 'page' === get_option('show_on_front') ? (int) get_option('page_on_front', 0) : 0;
            if ($front > 0 && !in_array($front, $skip, true)) {
                $frontPost = get_post($front);
                if ($frontPost instanceof \WP_Post && 'page' === $frontPost->post_type) {
                    $posts[]                 = $frontPost;
                    $skip[]                  = $front;
                    $query['posts_per_page'] = $limit - 1;
                }
            }
            // Left out below rather than in the query: an exclusion list makes the query uncacheable.
            $skip                    = array_values(array_filter($skip));
            $wanted                  = $query['posts_per_page'];
            $query['posts_per_page'] = $wanted > 0 ? $wanted + count($skip) : 0;
        }
        if ('product' === $type && taxonomy_exists('product_visibility')) {
            $hiddenTerms = array('exclude-from-catalog');
            if ('yes' === get_option('woocommerce_hide_out_of_stock_items', 'no')) {
                $hiddenTerms[] = 'outofstock';
            }
            // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- one bounded query, only for /llms.txt and the admin page.
            $query['tax_query'] = array(
                array(
                    'taxonomy' => 'product_visibility',
                    'field'    => 'name',
                    'terms'    => $hiddenTerms,
                    'operator' => 'NOT IN',
                ),
            );
        }
        if ($query['posts_per_page'] > 0) {
            $found = get_posts($query);
            if ('page' === $type) {
                $kept = array();
                foreach ($found as $candidate) {
                    if (count($kept) < $wanted && !in_array((int) $candidate->ID, $skip, true)) {
                        $kept[] = $candidate;
                    }
                }
                $found = $kept;
            }
            $posts = array_merge($posts, $found);
        }

        $items = array();
        foreach ($posts as $post) {
            $items[] = array(
                'title'    => (string) get_the_title($post),
                'url'      => (string) get_permalink($post),
                'status'   => (string) get_post_status($post),
                'password' => '' !== (string) $post->post_password,
                'hidden'   => array() !== $hiddenTerms && has_term($hiddenTerms, 'product_visibility', $post),
            );
        }
        return $items;
    }

    public function restPostRoutes(): array
    {
        $routes = array();
        foreach (rest_get_server()->get_routes() as $route => $handlers) {
            foreach ((array) $handlers as $handler) {
                if (is_array($handler) && !empty($handler['methods']['POST'])) {
                    $routes[] = (string) $route;
                    break;
                }
            }
        }
        return $routes;
    }

    public function restUrl(string $route): string
    {
        return (string) rest_url(ltrim($route, '/'));
    }

    public function environmentType(): string
    {
        return (string) wp_get_environment_type();
    }

    public function option(string $name, $default = null)
    {
        return get_option($name, $default);
    }
}
