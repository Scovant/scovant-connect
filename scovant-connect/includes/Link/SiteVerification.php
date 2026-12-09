<?php
/**
 * Linking the site to a Scovant workspace: Scovant issues a verification code
 * and then looks for it in a tag on the site's front page. The owner pastes
 * the code here; this class decides whether it is a code and builds the tag.
 *
 * Nothing is sent anywhere. Scovant fetches the page itself.
 *
 * @package ScovantConnect
 */

declare(strict_types=1);

namespace Scovant\Connect\Link;

use Scovant\Connect\Diagnostics\Host;

final class SiteVerification
{
    public const OPTION    = 'scovant_connect_site_verification';
    public const META_NAME = 'scovant-site-verification';

    /**
     * A code is 16 to 64 letters, digits, "_" or "-" and nothing else. The
     * value ends up inside an HTML attribute on a public page, so anything
     * that is not exactly this shape is not a code.
     *
     * @param mixed $value
     */
    public static function valid($value): bool
    {
        return is_string($value) && 1 === preg_match('/\A[A-Za-z0-9_-]{16,64}\z/', $value);
    }

    /**
     * The code inside what an owner pasted. Scovant's dashboard shows the code
     * wrapped two ways — the whole tag, and a DNS value — so exactly those two
     * shapes are unwrapped. Returns the code, an empty string for an empty
     * field, or null when what was pasted is none of these.
     *
     * @param mixed $pasted
     */
    public static function extract($pasted): ?string
    {
        if (!is_string($pasted)) {
            return null;
        }
        $text = trim($pasted);
        if ('' === $text || self::valid($text)) {
            return $text;
        }
        $shape = '([A-Za-z0-9_-]{16,64})';
        foreach (array(
            '/\A<meta\s+name="' . self::META_NAME . '"\s+content="' . $shape . '"\s*\/?>\z/',
            // The same tag with the attributes the other way round: WordPress 7.2's
            // wp_kses(), which the form handler runs first, writes them in that order.
            '/\A<meta\s+content="' . $shape . '"\s+name="' . self::META_NAME . '"\s*\/?>\z/',
            '/\A' . self::META_NAME . '=' . $shape . '\z/',
        ) as $wrapper) {
            if (1 === preg_match($wrapper, $text, $found)) {
                return $found[1];
            }
        }
        return null;
    }

    /** The stored code, or an empty string when none (or something else) is stored. */
    public static function code(Host $host): string
    {
        $stored = $host->option(self::OPTION, '');
        return self::valid($stored) ? $stored : '';
    }

    /** The tag for the front page's head, or an empty string when no code is stored. */
    public static function tag(Host $host): string
    {
        $code = self::code($host);
        if ('' === $code) {
            return '';
        }
        return '<meta name="' . esc_attr(self::META_NAME) . '" content="' . esc_attr($code) . '" />' . "\n";
    }
}
