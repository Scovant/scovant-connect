<?php
/**
 * Unit-test bootstrap. The diagnostics are pure classes behind the Host
 * interface, so the only WordPress functions they touch are translation and
 * escaping. Those are stubbed here; everything that needs a real WordPress is
 * covered by tests/smoke (a real install in a container).
 */

declare(strict_types=1);

define('ABSPATH', __DIR__ . '/');

function __(string $text, string $domain = 'default'): string
{
    return $text;
}

function esc_html(string $text): string
{
    return htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
}

function esc_attr(string $text): string
{
    return htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
}

function esc_url(string $url): string
{
    return htmlspecialchars($url, ENT_QUOTES, 'UTF-8');
}

/** As WordPress's: drops script and style elements with their contents, then every tag. */
function wp_strip_all_tags(string $text): string
{
    $text = (string) preg_replace('@<(script|style)[^>]*?>.*?</\\1>@si', '', $text);
    return trim(strip_tags($text));
}

function current_user_can(string $capability): bool
{
    \Scovant\Connect\Tests\WpStubs::$capabilityChecks[] = $capability;
    return \Scovant\Connect\Tests\WpStubs::$can;
}

/** The real one ends the request; here it ends the test's call. */
function wp_die($message = '', $title = '', $args = array()): void
{
    throw new \RuntimeException('wp_die ' . (is_array($args) && isset($args['response']) ? $args['response'] : ''));
}

/** As WordPress's: 1 or 2 for a valid nonce, false otherwise. */
function wp_verify_nonce($nonce, $action = -1)
{
    \Scovant\Connect\Tests\WpStubs::$nonceChecks[] = $action;
    \Scovant\Connect\Tests\WpStubs::$nonceValues[] = $nonce;
    return \Scovant\Connect\Tests\WpStubs::$nonceOk ? 1 : false;
}

function update_option(string $name, $value, $autoload = null): bool
{
    \Scovant\Connect\Tests\WpStubs::$writes[] = array($name, $value, $autoload);
    return true;
}

function add_filter(string $hook, $callback, int $priority = 10, int $acceptedArgs = 1): bool
{
    \Scovant\Connect\Tests\WpStubs::$filters[] = array($hook, $callback, $priority, $acceptedArgs);
    return true;
}

/** The part of WordPress's error object the plugin uses. */
class WP_Error
{
    private string $code;
    private string $message;

    /** @var mixed */
    private $data;

    /** @param mixed $data */
    public function __construct(string $code = '', string $message = '', $data = '')
    {
        $this->code    = $code;
        $this->message = $message;
        $this->data    = $data;
    }

    /** @return mixed */
    public function get_error_data()
    {
        return $this->data;
    }

    public function get_error_code(): string
    {
        return $this->code;
    }

    public function get_error_message(): string
    {
        return $this->message;
    }
}

function is_wp_error($thing): bool
{
    return $thing instanceof WP_Error;
}

/** Stand-in for WordPress's controller of the abilities run route, so the guard can recognise it. */
class WP_REST_Abilities_V1_Run_Controller
{
}

require dirname(__DIR__) . '/vendor/autoload.php';
