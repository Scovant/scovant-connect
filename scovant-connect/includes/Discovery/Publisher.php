<?php
/**
 * Answers a request for /.well-known/mcp.json or /llms.txt when the owner
 * switched that file on and the site can serve it. Every other request passes
 * through untouched.
 *
 * @package ScovantConnect
 */

declare(strict_types=1);

namespace Scovant\Connect\Discovery;

use Scovant\Connect\Content\LlmsTxt;
use Scovant\Connect\Diagnostics\Host;
use Scovant\Connect\Diagnostics\WordPressHost;

final class Publisher
{
    /**
     * llms.txt lists site content, so it is answered late: a plugin that
     * closes the site to visitors (maintenance mode, members only) acts first
     * and the request never reaches this. The discovery file names only an
     * endpoint that is itself sign-in protected, so it is answered early.
     */
    public const LLMS_PRIORITY = 1000;

    public static function register(): void
    {
        add_action('parse_request', array(self::class, 'maybeServeDiscovery'), 1);
        add_action('template_redirect', array(self::class, 'maybeServeLlms'), self::LLMS_PRIORITY);
    }

    /**
     * The answer for this request, or null when it is not ours to answer.
     *
     * @param mixed        $wp     The request as WordPress parsed it.
     * @param array<mixed> $server The request's server variables.
     * @param string       $only   The one path this caller may answer.
     * @return array{status: int, headers: array<string,string>, body: string}|null
     */
    public static function answerFor(Host $host, $wp, array $server, string $only): ?array
    {
        $path = is_object($wp) && isset($wp->request) && is_string($wp->request) ? $wp->request : '';
        if ($only !== $path || (McpDiscovery::PATH !== $path && LlmsTxt::PATH !== $path)) {
            return null;
        }
        $method = isset($server['REQUEST_METHOD']) && is_string($server['REQUEST_METHOD']) ? strtoupper($server['REQUEST_METHOD']) : '';
        try {
            return McpDiscovery::PATH === $path
                ? McpDiscovery::response($host, $path, $method)
                : LlmsTxt::response($host, $path, $method);
        } catch (\Throwable $error) {
            // Our own failure must not turn into a broken answer: leave the request to WordPress.
            return null;
        }
    }

    /** @param mixed $wp The request as WordPress parsed it. */
    public static function maybeServeDiscovery($wp): void
    {
        self::send(self::answerFor(new WordPressHost(), $wp, self::server(), McpDiscovery::PATH));
    }

    public static function maybeServeLlms(): void
    {
        global $wp;
        self::send(self::answerFor(new WordPressHost(), $wp, self::server(), LlmsTxt::PATH));
    }

    /**
     * The one server value the responder needs: the request method, sanitized.
     *
     * @return array{REQUEST_METHOD: string}
     */
    private static function server(): array
    {
        return array(
            'REQUEST_METHOD' => isset($_SERVER['REQUEST_METHOD']) ? sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD'])) : '',
        );
    }

    /** @param array{status: int, headers: array<string,string>, body: string}|null $response */
    private static function send(?array $response): void
    {
        // If something already sent output, a clean answer is no longer possible: stay out.
        if (null === $response || headers_sent()) {
            return;
        }

        status_header($response['status']);
        // A public, cacheable document must not carry a cookie another plugin queued.
        header_remove('Set-Cookie');
        foreach ($response['headers'] as $name => $value) {
            header($name . ': ' . $value);
        }
        // A document built by McpDiscovery or LlmsTxt; both validate what they put in it.
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        echo $response['body'];
        exit;
    }
}
