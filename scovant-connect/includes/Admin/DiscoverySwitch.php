<?php
/**
 * The four switches (discovery file, llms.txt, read-only mode for agents, no
 * customer data for agents) and the Scovant verification code: the only place this plugin stores
 * anything. An administrator posts the form on the Scovant Connect page; anyone else, or a
 * request without the page's nonce, changes nothing.
 *
 * @package ScovantConnect
 */

declare(strict_types=1);

namespace Scovant\Connect\Admin;

use Scovant\Connect\Agents\CustomerData;
use Scovant\Connect\Agents\ReadOnlyMode;
use Scovant\Connect\Content\LlmsTxt;
use Scovant\Connect\Diagnostics\Host;
use Scovant\Connect\Diagnostics\WordPressHost;
use Scovant\Connect\Discovery\McpDiscovery;
use Scovant\Connect\Link\SiteVerification;

final class DiscoverySwitch
{
    public const NONCE = 'scovant_connect_mcp_discovery';

    public const RESULT_STORED   = 'stored';
    public const RESULT_NOTHING  = 'nothing';
    public const RESULT_BAD_CODE = 'bad_code';

    /** Added to the page address after a refused code, so the page can say so. */
    public const REFUSED_ARG = 'scovant_connect_code';

    public static function register(): void
    {
        add_action('admin_post_' . ReportRenderer::SWITCH_ACTION, array(self::class, 'handle'));
    }

    public static function handle(): void
    {
        // WordPress adds backslashes to every posted value; a pasted tag has quotes in it.
        // The nonce is checked inside apply(), after the capability.
        // phpcs:ignore WordPress.Security.NonceVerification.Missing
        $result = self::apply(new WordPressHost(), (array) wp_unslash($_POST));

        $page = 'tools.php?page=' . DiagnosticsPage::SLUG;
        if (self::RESULT_BAD_CODE === $result) {
            $page .= '&' . self::REFUSED_ARG . '=refused';
        }
        wp_safe_redirect(admin_url($page));
        exit;
    }

    /**
     * Checks who is asking, then stores the switch. Both checks end the
     * request when they fail, so nothing below them runs.
     *
     * @param array<mixed> $post The posted fields.
     */
    public static function apply(Host $host, array $post): string
    {
        if (!current_user_can(DiagnosticsPage::CAPABILITY)) {
            wp_die(esc_html(__('You do not have permission to change this setting.', 'scovant-connect')), '', array('response' => 403));
            return self::RESULT_NOTHING;
        }
        if (true !== (bool) check_admin_referer(self::NONCE)) {
            return self::RESULT_NOTHING;
        }

        // Which switch: exactly four exist, besides the verification code handled first. Anything else changes nothing.
        $which = isset($post['switch']) && is_string($post['switch']) ? $post['switch'] : '';
        if (ReportRenderer::SWITCH_LINK === $which) {
            // The one stored value that is not on/off. Only a well-formed code, or nothing, is ever stored.
            $code = SiteVerification::extract($post['code'] ?? '');
            if (null === $code) {
                return self::RESULT_BAD_CODE;
            }
            if ('' === $code && in_array($host->option(SiteVerification::OPTION, ''), array('', null, false), true)) {
                // An empty field with nothing stored: there is nothing to remove.
                return self::RESULT_NOTHING;
            }
            update_option(SiteVerification::OPTION, $code, '' !== $code);
            return self::RESULT_STORED;
        }
        if (ReportRenderer::SWITCH_DISCOVERY === $which) {
            $option   = McpDiscovery::OPTION;
            $blockers = McpDiscovery::blockers($host);
        } elseif (ReportRenderer::SWITCH_LLMS === $which) {
            $option   = LlmsTxt::OPTION;
            $blockers = LlmsTxt::blockers($host);
        } elseif (ReportRenderer::SWITCH_AGENTS === $which) {
            // Nothing stands in the way of this one: it only ever refuses calls.
            $option   = ReadOnlyMode::OPTION;
            $blockers = array();
        } elseif (ReportRenderer::SWITCH_CUSTOMER === $which) {
            $option   = CustomerData::OPTION;
            $blockers = array();
        } else {
            return self::RESULT_NOTHING;
        }

        $wanted = isset($post['publish']) && '1' === $post['publish'];
        // Switching a file on is refused where it could not be served; switching off always works.
        $on = $wanted && array() === $blockers;

        update_option($option, $on ? '1' : '0', false);
        return self::RESULT_STORED;
    }
}
