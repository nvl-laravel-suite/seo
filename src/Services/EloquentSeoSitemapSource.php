<?php

declare(strict_types=1);

namespace Nvl\Seo\Services;

use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use LogicException;
use Nvl\Seo\Contracts\OwnershipSafeSitemapSource;
use Nvl\Seo\Models\SeoProfile;
use Nvl\Seo\Models\SeoProfileTranslation;
use Nvl\Seo\Ownership\SeoOwnership;
use Nvl\Seo\Support\SeoRouteConfiguration;
use Nvl\Seo\ValueObjects\SitemapEntry;
use Nvl\Support\Contracts\LocaleCatalog;

/**
 * Streams all indexable profile translations from bounded Eloquent chunks.
 *
 * @internal
 */
final readonly class EloquentSeoSitemapSource implements OwnershipSafeSitemapSource
{
    private const BATCH_SIZE = 500;

    public function __construct(
        private AbsoluteUrl $urls,
        private LocaleCatalog $locales,
        private ?SitemapLocationPolicy $locations = null,
        private ?SitemapRegistry $sources = null,
    ) {}

    /**
     * @return iterable<SitemapEntry>
     */
    public function entries(string $scope): iterable
    {
        $profiles = SeoModelRegistry::profiles()
            ->select([
                ...(SeoOwnership::declared() ? ['owner_scope_key'] : []),
                'id',
                'scope',
                'seoable_type',
                'seoable_id',
                'sitemap_priority',
                'sitemap_change_frequency',
                'updated_at',
            ])
            ->where('scope', $scope)
            ->whereNotIn('seoable_type', $this->sources?->ownedProfileTypes() ?? [])
            ->active()
            ->where('is_indexable', true)
            ->where('sitemap_included', true)
            ->with([
                'translations',
            ])
            ->lazyById(self::BATCH_SIZE, column: 'id');

        foreach ($profiles->chunk(self::BATCH_SIZE) as $batch) {
            $deletedOwners = $this->deletedOwners($batch);

            foreach ($batch as $profile) {
                if (isset($deletedOwners[$profile->seoable_type][$profile->seoable_id])) {
                    continue;
                }

                foreach ($this->entriesForProfile($profile) as $entry) {
                    yield $entry;
                }
            }
        }
    }

    /** @return list<string> */
    public function ownershipResources(): array
    {
        return ['seo.profiles', 'seo.translations'];
    }

    /**
     * @return list<string>
     *
     * Project canonical URLs and alternates for an eligible profile with loaded translations.
     * @return iterable<SitemapEntry>
     */
    public function entriesForProfile(SeoProfile $profile): iterable
    {
        $sitemapUrl = $this->urls->resolve(SeoRouteConfiguration::sitemapPath());

        if ($sitemapUrl === null) {
            throw new LogicException('The configured sitemap URL cannot be resolved.');
        }

        $locations = $this->locationPolicy();
        $alternates = [];
        $entryUrls = [];
        $translations = $profile->translations->sortBy('locale', SORT_STRING);

        foreach ($translations as $translation) {
            $url = $this->urls->resolve($translation->canonical_url ?? $translation->path);

            if ($url !== null) {
                $alternates[$translation->locale] = $url;

                if (! $this->rendersNoindex($translation) && $locations->allows($url, $sitemapUrl)) {
                    $entryUrls[$translation->locale] = $url;
                }
            }
        }

        $fallbackLocale = $this->locales->fallbacks()[0] ?? null;
        if (is_string($fallbackLocale) && isset($alternates[$fallbackLocale])) {
            $alternates['x-default'] = $alternates[$fallbackLocale];
        }

        foreach ($translations as $translation) {
            $url = $entryUrls[$translation->locale] ?? null;

            if ($url === null) {
                continue;
            }

            yield new SitemapEntry(
                url: $url,
                lastModified: $this->lastModified($profile, $translation),
                changeFrequency: $profile->sitemap_change_frequency,
                priority: $profile->sitemap_priority,
                alternates: $alternates,
            );
        }
    }

    /**
     * Determine whether a localized robots override renders the locale noindex.
     */
    private function rendersNoindex(SeoProfileTranslation $translation): bool
    {
        if ($translation->robots === null) {
            return false;
        }

        $directives = array_map('trim', explode(',', strtolower($translation->robots)));

        return in_array('noindex', $directives, true) || in_array('none', $directives, true);
    }

    /**
     * Return the later of the profile and translation change times.
     */
    private function lastModified(SeoProfile $profile, SeoProfileTranslation $translation): ?DateTimeInterface
    {
        $changes = array_filter(
            [$profile->getAttribute('updated_at'), $translation->getAttribute('updated_at')],
            static fn (mixed $changed): bool => $changed instanceof DateTimeInterface,
        );

        return $changes === [] ? null : max($changes);
    }

    /**
     * Return owner identities in one profile batch whose resolvable owner model was deleted or soft deleted.
     *
     * Host global scopes other than soft deletion are ignored so generation does not depend on request context.
     *
     * @param  iterable<SeoProfile>  $profiles
     * @return array<string, array<string, true>>
     */
    private function deletedOwners(iterable $profiles): array
    {
        $identifiers = [];

        foreach ($profiles as $profile) {
            $identifiers[$profile->seoable_type][] = $profile->seoable_id;
        }

        $deleted = [];

        foreach ($identifiers as $type => $ids) {
            $ownerClass = Relation::getMorphedModel($type) ?? $type;

            if (! is_a($ownerClass, Model::class, true)) {
                continue;
            }

            $owner = new $ownerClass;
            $existing = [];
            $keys = $owner->newQuery()
                ->withoutGlobalScopesExcept([SoftDeletingScope::class])
                ->whereKey($ids)
                ->pluck($owner->getKeyName());

            foreach ($keys as $key) {
                if (is_string($key) || is_int($key)) {
                    $existing[] = (string) $key;
                }
            }

            foreach (array_diff($ids, $existing) as $id) {
                $deleted[$type][$id] = true;
            }
        }

        return $deleted;
    }

    /**
     * Return the shared sitemap location policy.
     */
    private function locationPolicy(): SitemapLocationPolicy
    {
        return $this->locations ?? new SitemapLocationPolicy;
    }
}
