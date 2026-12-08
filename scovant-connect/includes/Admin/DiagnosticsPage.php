<?php
/**
 * The admin page: Tools → Scovant Connect. Administrators only.
 *
 * The page reads and displays. Its forms, one per switch, post to
 * DiscoverySwitch, which checks the capability and the nonce again.
 *
 * @package ScovantConnect
 */

declare(strict_types=1);

namespace Scovant\Connect\Admin;

use Scovant\Connect\Diagnostics\Runner;
use Scovant\Connect\Diagnostics\WordPressHost;

final class DiagnosticsPage
{
    public const SLUG       = 'scovant-connect';
    public const CAPABILITY = 'manage_options';

    public static function register(): void
    {
        add_action('admin_menu', array(self::class, 'addMenu'));
    }

    public static function addMenu(): void
    {
        add_management_page(
            __('Scovant Connect', 'scovant-connect'),
            __('Scovant Connect', 'scovant-connect'),
            self::CAPABILITY,
            self::SLUG,
            array(self::class, 'render')
        );
    }

    public static function render(): void
    {
        if (!current_user_can(self::CAPABILITY)) {
            wp_die(esc_html(__('You do not have permission to view this page.', 'scovant-connect')), '', array('response' => 403));
        }

        $host = new WordPressHost();
        try {
            $discovery = ReportRenderer::discoverySection(
                $host,
                admin_url('admin-post.php'),
                wp_nonce_field(DiscoverySwitch::NONCE, '_wpnonce', true, false)
            );
        } catch (\Throwable $error) {
            $discovery = '';
        }
        try {
            $discovery .= ReportRenderer::agentsSection(
                $host,
                admin_url('admin-post.php'),
                wp_nonce_field(DiscoverySwitch::NONCE, '_wpnonce', true, false)
            );
        } catch (\Throwable $error) {
            unset($error);
            $discovery .= ReportRenderer::agentsFallback(admin_url('admin-post.php'), wp_nonce_field(DiscoverySwitch::NONCE, '_wpnonce', true, false));
        }
        try {
            // Display only: whether to show the "not saved" line after a redirect from the form handler.
            // phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only, compared with one fixed value.
            $refused    = isset($_GET[DiscoverySwitch::REFUSED_ARG])
                && 'refused' === sanitize_key(wp_unslash($_GET[DiscoverySwitch::REFUSED_ARG]));
            // phpcs:enable WordPress.Security.NonceVerification.Recommended
            $discovery .= ReportRenderer::linkSection(
                $host,
                admin_url('admin-post.php'),
                wp_nonce_field(DiscoverySwitch::NONCE, '_wpnonce', true, false),
                $refused
            );
        } catch (\Throwable $error) {
            unset($error);
            $discovery .= ReportRenderer::linkFallback(admin_url('admin-post.php'), wp_nonce_field(DiscoverySwitch::NONCE, '_wpnonce', true, false));
        }
        try {
            $discovery .= ReportRenderer::llmsSection(
                $host,
                admin_url('admin-post.php'),
                wp_nonce_field(DiscoverySwitch::NONCE, '_wpnonce', true, false)
            );
        } catch (\Throwable $error) {
            // One section failing must not cost the page or the other section.
            unset($error);
        }

        // Every value inside is escaped by the renderer.
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        echo ReportRenderer::render(Runner::standard()->run($host), $discovery);
    }
}
