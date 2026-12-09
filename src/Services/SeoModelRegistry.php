<?php

declare(strict_types=1);

namespace Nvl\Seo\Services;

use Illuminate\Container\Container;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use Nvl\Seo\Models\SeoProfile;
use Nvl\Seo\Models\SeoRedirect;
use Nvl\Support\Models\ConfiguredModelResolver;
use Nvl\Support\OwnerRegistry;
use ReflectionMethod;

/** Selects the two extensible SEO roots while retaining fixed child storage.
 * @api
 */
final class SeoModelRegistry
{
    /** @var class-string<SeoProfile>|null */
    private ?string $profileDefinition = null;

    /** @var class-string<SeoRedirect>|null */
    private ?string $redirectDefinition = null;

    /** @var array<class-string<Model>, true> */
    private array $validated = [];

    public function __construct(
        private readonly Repository $configuration,
        private readonly OwnerRegistry $identities,
    ) {}

    /**
     * Freeze both roots before package queries run; capabilities are validated on first use.
     *
     * @internal
     *
     * @return array{profile: class-string<SeoProfile>, redirect: class-string<SeoRedirect>}
     */
    public function prepare(): array
    {
        return [
            'profile' => $this->prepareProfile(),
            'redirect' => $this->prepareRedirect(),
        ];
    }

    /** @return class-string<SeoProfile> */
    public static function profileClass(): string
    {
        $registry = Container::getInstance()->make(self::class);
        $class = $registry->prepareProfile();
        $registry->assertCapabilities($class, SeoProfile::class);

        return $class;
    }

    /** @return class-string<SeoRedirect> */
    public static function redirectClass(): string
    {
        $registry = Container::getInstance()->make(self::class);
        $class = $registry->prepareRedirect();
        $registry->assertCapabilities($class, SeoRedirect::class);

        return $class;
    }

    /** @internal
     * @param  array<string, mixed>  $attributes
     */
    public static function newProfile(array $attributes = []): SeoProfile
    {
        $class = self::profileClass();

        return new $class($attributes);
    }

    /** @internal */
    public static function newRedirect(): SeoRedirect
    {
        $class = self::redirectClass();

        return new $class;
    }

    /** @internal
     * @return Builder<SeoProfile>
     */
    public static function profiles(): Builder
    {
        return self::newProfile()->newQuery();
    }

    /** @internal
     * @return Builder<SeoRedirect>
     */
    public static function redirects(): Builder
    {
        return self::newRedirect()->newQuery();
    }

    /** @return class-string<SeoProfile> */
    private function prepareProfile(): string
    {
        if ($this->profileDefinition !== null) {
            return $this->profileDefinition;
        }
        $configured = $this->configuration->get('nvl-seo.models.profile', SeoProfile::class);
        if (! is_string($configured)) {
            throw new InvalidArgumentException('SeoProfile model configuration must name a concrete SeoProfile subclass.');
        }
        $class = (new ConfiguredModelResolver)->resolve($configured, SeoProfile::class);
        $this->identities->registerReplacement('seo.profiles', SeoProfile::class, $class);

        return $this->profileDefinition = $class;
    }

    /** @return class-string<SeoRedirect> */
    private function prepareRedirect(): string
    {
        if ($this->redirectDefinition !== null) {
            return $this->redirectDefinition;
        }
        $configured = $this->configuration->get('nvl-seo.models.redirect', SeoRedirect::class);
        if (! is_string($configured)) {
            throw new InvalidArgumentException('SeoRedirect model configuration must name a concrete SeoRedirect subclass.');
        }
        $class = (new ConfiguredModelResolver)->resolve($configured, SeoRedirect::class);
        $this->identities->registerReplacement('seo.redirects', SeoRedirect::class, $class);

        return $this->redirectDefinition = $class;
    }

    /** Fixed translations and lock records must share the package-configured source and native casts/hooks.
     * @param  class-string<Model>  $class
     * @param  class-string<Model>  $baseClass
     */
    private function assertCapabilities(string $class, string $baseClass): void
    {
        if (isset($this->validated[$class])) {
            return;
        }
        $model = new $class;
        $base = new $baseClass;
        foreach ($base->getCasts() as $attribute => $cast) {
            if (($model->getCasts()[$attribute] ?? null) !== $cast) {
                throw new InvalidArgumentException('Configured models must retain required package casts.');
            }
        }
        foreach (['save', 'delete', 'increment', 'decrement', 'incrementQuietly', 'decrementQuietly', 'incrementOrDecrement', 'incrementEach', 'decrementEach', 'incrementEachQuietly', 'decrementEachQuietly', 'incrementOrDecrementEach', 'newQueryForRestoration', 'newQuery', 'newModelQuery', 'registerGlobalScopes', 'newEloquentBuilder', 'newInstance', 'newFromBuilder', 'getConnection'] as $method) {
            if ((new ReflectionMethod($model, $method))->getDeclaringClass()->getName()
                !== (new ReflectionMethod($base, $method))->getDeclaringClass()->getName()) {
                throw new InvalidArgumentException('Configured models must retain canonical query and persistence hooks.');
            }
        }
        if ($model->getKeyName() !== $base->getKeyName() || $model->getKeyType() !== 'string' || $model->getIncrementing()) {
            throw new InvalidArgumentException('Configured models must retain native UUID identity.');
        }
        if ($model->getTable() !== $base->getTable() || $model->getConnection() !== $base->getConnection()) {
            throw new InvalidArgumentException('SEO replacement storage must use the package-configured table and connection.');
        }
        $this->validated[$class] = true;
    }
}
