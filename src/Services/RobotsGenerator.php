<?php

declare(strict_types=1);

namespace Nvl\Seo\Services;

use LogicException;
use Nvl\Seo\Support\SeoConfiguration;
use Nvl\Seo\Support\SeoRouteConfiguration;

/**
 * Renders a configurable robots.txt without conflating crawl and index rules.
 *
 * @api
 */
final readonly class RobotsGenerator
{
    public function __construct(
        private AbsoluteUrl $urls,
    ) {}

    public function generate(): string
    {
        $userAgent = SeoConfiguration::string('nvl-seo.robots.user_agent', '*');

        if (preg_match('/^(?:\*|[A-Za-z][A-Za-z0-9_-]*)$/D', $userAgent) !== 1) {
            throw new LogicException('nvl-seo.robots.user_agent must be a valid crawler product token.');
        }

        $lines = ['User-agent: '.$userAgent];

        foreach ($this->pathList(config('nvl-seo.robots.allow', ['/']), 'allow') as $path) {
            $lines[] = 'Allow: '.$path;
        }

        foreach ($this->pathList(config('nvl-seo.robots.disallow', []), 'disallow') as $path) {
            $lines[] = 'Disallow: '.$path;
        }

        if ((bool) config('nvl-seo.robots.include_sitemap', true)) {
            $sitemap = $this->urls->resolve(
                SeoRouteConfiguration::sitemapPath(),
            );

            if ($sitemap !== null) {
                $lines[] = '';
                $lines[] = 'Sitemap: '.$sitemap;
            }
        }

        $content = implode("\n", $lines)."\n";
        $maximumBytes = min(
            512_000,
            SeoConfiguration::positiveInteger('nvl-seo.robots.maximum_bytes', 512_000),
        );

        if (strlen($content) > $maximumBytes) {
            throw new LogicException(
                "The generated robots.txt exceeds the configured {$maximumBytes}-byte limit.",
            );
        }

        return $content;
    }

    /**
     * @return list<string>
     */
    private function pathList(mixed $value, string $key): array
    {
        if (! is_array($value)) {
            throw new LogicException("nvl-seo.robots.{$key} must be an array of paths.");
        }

        $paths = [];

        foreach ($value as $path) {
            if (! is_string($path)
                || $path === ''
                || mb_strlen($path) > 2048
                || ! str_starts_with($path, '/')
                || str_contains($path, '#')
                || preg_match('/[\x00-\x20\x7F]/', $path) === 1) {
                throw new LogicException(
                    "Every nvl-seo.robots.{$key} value must be a non-empty crawler path without whitespace, controls, or fragment markers.",
                );
            }

            $paths[] = $path;
        }

        return $paths;
    }
}
