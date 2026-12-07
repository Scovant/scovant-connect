<?php

declare(strict_types=1);

namespace Scovant\Connect\Tests;

use Scovant\Connect\Diagnostics\Host;

/** A site described by plain values; defaults are a healthy stock WordPress. */
final class FakeHost implements Host
{
    public string $wp = '7.1.5';
    public string $php = '8.3.6';
    public string $home = 'https://shop.example';
    public bool $searchVisible = true;
    public bool $rootIsSiteRoot = true;
    /** @var string[] */
    public array $files = array();
    public string $permalinks = '/%postname%/';
    public bool $coreSitemaps = true;
    /** @var array<string,string> plugin basename => version */
    public array $plugins = array();
    public bool $abilitiesApi = true;
    /** @var string[] */
    public array $abilities = array();
    /** @var string[] */
    public array $routes = array();
    /** @var string[] routes that do not accept POST (e.g. a namespace index) */
    public array $getOnlyRoutes = array();
    /** @var array<string,mixed> */
    public array $options = array();
    /** @var array<int,mixed> abilities with their declared metadata; may hold junk on purpose */
    public array $abilityDetails = array();
    public int $abilityDetailReads = 0;
    public bool $usedApplicationPassword = false;
    public int $appPasswordChecks = 0;
    public ?\Throwable $failAppPassword = null;
    public ?\Throwable $failAbilities = null;
    public string $title = 'Example Shop';
    public string $tagline = '';
    /**
     * Content by type, in the order the site would return it. Deliberately able
     * to hold items a real query must never return, so the document's own
     * filter is tested too.
     *
     * @var array<string,array<int,array<string,mixed>>>
     */
    public array $content = array();
    /** @var array<int,array{0:string,1:int}> the (type, limit) of every content read */
    public array $contentReads = array();
    public ?\Throwable $failRoutes = null;
    public string $environment = 'production';
    /** @var string[] names of the options that were read */
    public array $optionReads = array();

    public function wpVersion(): string
    {
        return $this->wp;
    }

    public function phpVersion(): string
    {
        return $this->php;
    }

    public function homeUrl(): string
    {
        return $this->home;
    }

    public function isSearchVisible(): bool
    {
        return $this->searchVisible;
    }

    public function wordPressDirectoryIsSiteRoot(): bool
    {
        return $this->rootIsSiteRoot;
    }

    public function hasRootFile(string $name): bool
    {
        return in_array($name, $this->files, true);
    }

    public function permalinkStructure(): string
    {
        return $this->permalinks;
    }

    public function coreSitemapsEnabled(): bool
    {
        return $this->coreSitemaps;
    }

    public function activePlugins(): array
    {
        return array_keys($this->plugins);
    }

    public function pluginVersion(string $basename): ?string
    {
        return $this->plugins[$basename] ?? null;
    }

    public function abilitiesApiAvailable(): bool
    {
        return $this->abilitiesApi;
    }

    public function abilityNames(): array
    {
        if (null !== $this->failAbilities) {
            throw $this->failAbilities;
        }
        return $this->abilities;
    }

    public function abilityDetails(): array
    {
        ++$this->abilityDetailReads;
        if (null !== $this->failAbilities) {
            throw $this->failAbilities;
        }
        return $this->abilityDetails;
    }

    public function requestUsedApplicationPassword(): bool
    {
        ++$this->appPasswordChecks;
        if (null !== $this->failAppPassword) {
            throw $this->failAppPassword;
        }
        return $this->usedApplicationPassword;
    }

    public function restRoutes(): array
    {
        return $this->routes;
    }

    public function siteTitle(): string
    {
        return $this->title;
    }

    public function siteTagline(): string
    {
        return $this->tagline;
    }

    public function contentItems(string $type, int $limit): array
    {
        $this->contentReads[] = array($type, $limit);
        return $this->content[$type] ?? array();
    }

    public function restPostRoutes(): array
    {
        if (null !== $this->failRoutes) {
            throw $this->failRoutes;
        }
        return array_values(array_diff($this->routes, $this->getOnlyRoutes));
    }

    public function restUrl(string $route): string
    {
        return rtrim($this->home, '/') . '/wp-json' . $route;
    }

    public function environmentType(): string
    {
        return $this->environment;
    }

    public function option(string $name, $default = null)
    {
        $this->optionReads[] = $name;
        return $this->options[$name] ?? $default;
    }
}
