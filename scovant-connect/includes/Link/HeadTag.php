<?php
/**
 * Prints the verification tag in the head of the front page while a code is
 * stored. No other page carries it, nor do the front page's numbered pages: Scovant reads the site's root address.
 *
 * @package ScovantConnect
 */

declare(strict_types=1);

namespace Scovant\Connect\Link;

use Scovant\Connect\Diagnostics\Host;
use Scovant\Connect\Diagnostics\WordPressHost;

final class HeadTag
{
    public static function register(): void
    {
        add_action('wp_head', array(self::class, 'output'), 1);
    }

    public static function output(): void
    {
        // Built by SiteVerification::tag(), which escapes the one value in it.
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        echo self::tagFor(new WordPressHost(), is_front_page(), is_paged());
    }

    /** The tag for this page view: only the front page itself, not its numbered pages. */
    public static function tagFor(Host $host, bool $frontPage, bool $paged): string
    {
        return $frontPage && !$paged ? SiteVerification::tag($host) : '';
    }
}
