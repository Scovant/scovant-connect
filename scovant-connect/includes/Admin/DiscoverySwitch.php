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

    /**
     * What the verification-code field may keep. Scovant's dashboard shows the
     * code inside a <meta> tag, so wp_kses() keeps that one tag and strips
     * everything else; sanitize_text_field() would strip the tag itself, and
     * sanitize_key() would lower-case a code that is case-sensitive. What is
     * finally stored is decided by SiteVerification::extract(): 16 to 64
     * letters, digits, "-" or "_".
     */
    private const CODE_TAG = array('meta' => array('name' => true, 'content' => true));

    /** Added to the page address after a refused code, so the page can say so. */
    public const REFUSED_ARG = 'scovant_connect_code';

    public static function register(): void
    {
        add_action('admin_post_' . ReportRenderer::SWITCH_ACTION, array(self::class, 'handle'));
    }

    public static function handle(): void
    {
        // Each field is read on its own and sanitized here. apply() then checks the
        // capability and the nonce before anything is stored, and validates each
        // value against the few it may take.
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- the nonce is checked in apply(), after the capability.
        $post = array(
            '_wpnonce' => isset($_POST['_wpnonce']) ? sanitize_text_field(wp_unslash($_POST['_wpnonce'])) : '',
            'switch'   => isset($_POST['switch']) ? sanitize_key(wp_unslash($_POST['switch'])) : '',
            'publish'  => isset($_POST['publish']) ? sanitize_key(wp_unslash($_POST['publish'])) : '',
            // The code field keeps only the <meta> tag Scovant's dashboard shows (see CODE_TAG); a value that is not text is null, which apply() refuses.
            'code'     => !isset($_POST['code']) ? '' : (is_string($_POST['code']) ? trim(wp_kses(wp_unslash($_POST['code']), self::CODE_TAG)) : null),
        );
        // phpcs:enable WordPress.Security.NonceVerification.Missing
        $result = self::apply(new WordPressHost(), $post);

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
        // The nonce the form sent, already sanitized by handle(); a missing or non-text one is checked as empty.
        $nonce = isset($post['_wpnonce']) && is_string($post['_wpnonce']) ? $post['_wpnonce'] : '';
        if (false === wp_verify_nonce($nonce, self::NONCE)) {
            wp_die(esc_html(__('This form has expired. Reload the Scovant Connect page and try again.', 'scovant-connect')), '', array('response' => 403));
            return self::RESULT_NOTHING;
        }

        // Which switch: exactly four exist, besides the verification code handled first. Anything else changes nothing.
        $which = isset($post['switch']) && is_string($post['switch']) ? $post['switch'] : '';
        if (ReportRenderer::SWITCH_LINK === $which) {
            // The one stored value that is not on/off. Only a well-formed code, or nothing, is ever stored.
            $code = SiteVerification::extract(array_key_exists('code', $post) ? $post['code'] : '');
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
