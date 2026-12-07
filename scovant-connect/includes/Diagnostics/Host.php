<?php
/**
 * What the diagnostics may ask about the site they run on.
 *
 * Every method is a local read. Nothing here makes a network request, and
 * nothing here writes: code behind this interface cannot change the site.
 *
 * @package ScovantConnect
 */

declare(strict_types=1);

namespace Scovant\Connect\Diagnostics;

interface Host
{
    public function wpVersion(): string;

    public function phpVersion(): string;

    public function homeUrl(): string;

    /** False when Settings → Reading asks search engines not to index the site. */
    public function isSearchVisible(): bool;

    /**
     * True when the WordPress directory is the directory the site's root URL is
     * served from. False for WordPress in a subdirectory or a site under a path:
     * there, a file in the WordPress directory is not the site's /robots.txt.
     */
    public function wordPressDirectoryIsSiteRoot(): bool;

    /** Whether a file with this name exists in the WordPress root directory. */
    public function hasRootFile(string $name): bool;

    /** The permalink structure; an empty string means "Plain". */
    public function permalinkStructure(): string;

    public function coreSitemapsEnabled(): bool;

    /** @return string[] basenames of active plugins, e.g. "woocommerce/woocommerce.php" */
    public function activePlugins(): array;

    public function pluginVersion(string $basename): ?string;

    public function abilitiesApiAvailable(): bool;

    /** @return string[] names of the registered abilities */
    public function abilityNames(): array;

    /**
     * Every registered ability with the metadata its author declared, untouched.
     *
     * @return array<int, array{name: string, label: string, meta: mixed}>
     */
    public function abilityDetails(): array;

    /** True when the current request signed in with a WordPress application password. */
    public function requestUsedApplicationPassword(): bool;

    /** @return string[] registered REST routes, e.g. "/wp/v2/posts" */
    public function restRoutes(): array;

    public function siteTitle(): string;

    public function siteTagline(): string;

    /**
     * Up to $limit public items of one kind ("page", "post" or "product"), in
     * the order they should be listed: published, without a password, and for
     * products visible in the catalog. Each item states those facts itself, so
     * the caller can check them again.
     *
     * @return array<int, array{title: string, url: string, status: string, password: bool, hidden: bool}>
     */
    public function contentItems(string $type, int $limit): array;

    /** @return string[] the registered REST routes that accept POST */
    public function restPostRoutes(): array;

    /** The public URL of a REST route, e.g. "/mcp/server" → "https://site/wp-json/mcp/server". */
    public function restUrl(string $route): string;

    /** WordPress's environment type: "production", "staging", "development" or "local". */
    public function environmentType(): string;

    /**
     * @param mixed $default
     * @return mixed
     */
    public function option(string $name, $default = null);
}
