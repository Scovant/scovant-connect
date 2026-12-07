<?php
/**
 * WooCommerce: version and whether the shop is open to visitors.
 *
 * @package ScovantConnect
 */

declare(strict_types=1);

namespace Scovant\Connect\Diagnostics;

final class StoreCheck implements Check
{
    public const WOOCOMMERCE = 'woocommerce/woocommerce.php';

    public function id(): string
    {
        return 'woocommerce';
    }

    public function title(): string
    {
        return __('WooCommerce', 'scovant-connect');
    }

    public function run(Host $host): array
    {
        if (!in_array(self::WOOCOMMERCE, $host->activePlugins(), true)) {
            return array(
                new Finding('woocommerce', Finding::INFO, $this->title(), __('WooCommerce is not active.', 'scovant-connect')),
            );
        }

        $version    = (string) $host->pluginVersion(self::WOOCOMMERCE);
        $comingSoon = 'yes' === $host->option('woocommerce_coming_soon', 'no');
        $pagesOnly  = 'yes' === $host->option('woocommerce_store_pages_only', 'no');
        if (!$comingSoon) {
            $visibility = __('WooCommerce "Coming soon" mode is off.', 'scovant-connect');
        } elseif ($pagesOnly) {
            $visibility = __('WooCommerce "Coming soon" mode is on for the store pages. Visitors and AI agents see a placeholder instead of the shop.', 'scovant-connect');
        } else {
            $visibility = __('WooCommerce "Coming soon" mode is on for the whole site. Visitors and AI agents see a placeholder instead of the site.', 'scovant-connect');
        }

        return array(
            new Finding(
                'woocommerce',
                Finding::INFO,
                $this->title(),
                '' === $version
                    ? __('WooCommerce is active.', 'scovant-connect')
                    /* translators: %s: WooCommerce version number. */
                    : sprintf(__('WooCommerce %s is active.', 'scovant-connect'), $version)
            ),
            new Finding(
                'store_visibility',
                $comingSoon ? Finding::ATTENTION : Finding::OK,
                __('Store visibility', 'scovant-connect'),
                $visibility
            ),
        );
    }
}
