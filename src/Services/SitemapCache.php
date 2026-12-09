<?php

declare(strict_types=1);

namespace Nvl\Seo\Services;

use Illuminate\Contracts\Cache\Repository;
use LogicException;
use Nvl\Seo\Contracts\SitemapArtifactStore;
use Nvl\Seo\Support\SeoConfiguration;
use Nvl\Seo\Support\SeoScope;
use Throwable;

/**
 * Owns sitemap cache key construction and invalidation.
 *
 * @internal
 */
final readonly class SitemapCache
{
    /**
     * Create the versioned sitemap cache-key manager.
     */
    public function __construct(
        private Repository $cache,
        private SitemapArtifactStore $artifacts,
    ) {}

    /**
     * Return the current versioned artifact key prefix for one scope.
     */
    public function key(string $scope): string
    {
        return $this->capture($scope)['key'];
    }

    /**
     * Return the immutable filesystem namespace for the current scope version.
     */
    public function namespace(string $scope): string
    {
        return $this->capture($scope)['namespace'];
    }

    /**
     * Capture tenant/site/origin/version facts for safe deferred work.
     *
     * @return array{connection:string,tenantId:string,site:string,origin:string,scope:string,version:int,key:string,namespace:string}
     */
    public function capture(string $scope): array
    {
        $scope = SeoScope::normalize($scope);
        $facts = $this->facts($scope);
        $base = $this->baseKey($facts);
        $version = $this->version($this->versionKey($facts));
        $key = $base.':v'.$version;

        return [
            'connection' => $facts['connection'],
            'tenantId' => $facts['tenant'],
            'site' => $facts['site'],
            'origin' => $facts['origin'],
            'scope' => $scope,
            'version' => $version,
            'key' => $key,
            'namespace' => hash('sha256', $key),
        ];
    }

    /**
     * Advance the scope version so completed artifacts become unreachable atomically.
     *
     * Cleanup failures are reported after invalidation because surfacing them
     * would make a committed profile write appear to have failed.
     */
    public function forget(string $scope): bool
    {
        return $this->forgetCaptured($this->capture($scope));
    }

    /**
     * Invalidate exactly the identity captured with the committed mutation.
     *
     * @param  array{connection:string,tenantId:string,site:string,origin:string,scope:string,version:int,key:string,namespace:string}  $identity
     */
    public function forgetCaptured(array $identity): bool
    {
        try {
            $base = $this->baseKey([
                'connection' => $identity['connection'],
                'tenant' => $identity['tenantId'],
                'site' => $identity['site'],
                'origin' => $identity['origin'],
                'scope' => $identity['scope'],
            ]);
            $versionKey = $this->versionKey([
                'connection' => $identity['connection'], 'tenant' => $identity['tenantId'], 'site' => $identity['site'], 'origin' => $identity['origin'], 'scope' => $identity['scope'],
            ]);
            $this->cache->add($versionKey, 1);
            $version = $this->cache->increment($versionKey);

            if (! is_int($version) || $version < 2) {
                throw new LogicException(
                    'The sitemap cache store cannot atomically advance its version.',
                );
            }
        } catch (Throwable $exception) {
            report($exception);

            return false;
        }

        try {
            $this->artifacts->deleteNamespace($identity['namespace']);
        } catch (Throwable $exception) {
            report($exception);
        }

        return true;
    }

    /** @param array{connection:string,tenant:string,site:string,origin:string,scope:string} $facts */
    private function baseKey(array $facts): string
    {
        return SeoConfiguration::string('nvl-seo.sitemap.cache_key', 'nvl:seo:sitemap')
            .':'.hash('sha256', json_encode($facts, JSON_THROW_ON_ERROR));
    }

    /**
     * Use one site version key for invalidation.
     *
     * @param  array{connection:string,tenant:string,site:string,origin:string,scope:string}  $facts
     */
    private function versionKey(array $facts): string
    {
        return $this->baseKey($facts).':version';
    }

    /** @return array{connection:string,tenant:string,site:string,origin:string,scope:string} */
    private function facts(string $scope): array
    {
        $connection = (SeoModelRegistry::newProfile())->getConnection()->getName() ?? 'default';

        $applicationUrl = config('app.url', 'http://localhost');
        $origin = SeoConfiguration::string('nvl-seo.site.base_url', is_string($applicationUrl) ? $applicationUrl : 'http://localhost');

        return [
            'connection' => $connection,
            'tenant' => '*',
            'site' => SeoScope::normalize($scope),
            'origin' => rtrim($origin, '/'),
            'scope' => $scope,
        ];
    }

    private function version(string $key): int
    {
        $version = $this->cache->get($key);

        if ($version === null) {
            return 1;
        }

        if (is_int($version) && $version >= 1) {
            return $version;
        }

        if (is_string($version) && preg_match('/^[1-9][0-9]*$/D', $version) === 1) {
            return (int) $version;
        }

        throw new LogicException(
            'The sitemap cache version contains an invalid value.',
        );
    }
}
