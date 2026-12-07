<?php

declare(strict_types=1);

namespace Nvl\Seo\Support;

use InvalidArgumentException;

/**
 * Validates the configured public sitemap artifact paths served by the host.
 */
final class SeoRouteConfiguration
{
    /**
     * Return the validated sitemap URI.
     */
    public static function sitemapPath(): string
    {
        return self::path('nvl-seo.routes.sitemap_path', 'sitemap.xml');
    }

    /**
     * Return the validated sitemap chunk URI containing one chunk placeholder.
     */
    public static function sitemapChunkPath(): string
    {
        $path = self::path(
            'nvl-seo.routes.sitemap_chunk_path',
            'sitemap-{chunk}.xml',
            true,
        );

        if (substr_count($path, '{chunk}') !== 1) {
            throw new InvalidArgumentException(
                'nvl-seo.routes.sitemap_chunk_path must contain exactly one {chunk} placeholder.',
            );
        }

        return $path;
    }

    /**
     * Validate one URI path.
     */
    private static function path(string $key, string $default, bool $allowChunk = false): string
    {
        $path = config($key, $default);

        if (! is_string($path)) {
            throw new InvalidArgumentException("{$key} must be a string.");
        }

        $path = trim($path, '/');
        $candidate = $allowChunk ? str_replace('{chunk}', '1', $path) : $path;

        if ($path === ''
            || str_contains($path, '..')
            || str_contains($path, '//')
            || preg_match('#^[A-Za-z0-9][A-Za-z0-9/_.-]*$#', $candidate) !== 1) {
            throw new InvalidArgumentException("{$key} must be a safe, non-empty route path.");
        }

        return $path;
    }

    private function __construct() {}
}
