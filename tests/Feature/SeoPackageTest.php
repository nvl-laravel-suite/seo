<?php

declare(strict_types=1);

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Nvl\Seo\Contracts\SeoAuthorization;
use Nvl\Seo\Contracts\SitemapSource;
use Nvl\Seo\Contracts\StructuredDataProvider;
use Nvl\Seo\Definitions\Tables\SeoTables;
use Nvl\Seo\Enums\SeoAbility;
use Nvl\Seo\Enums\StructuredDataType;
use Nvl\Seo\Exceptions\InvalidSeoMutationException;
use Nvl\Seo\Exceptions\SeoPathConflictException;
use Nvl\Seo\Exceptions\SeoRedirectLoopException;
use Nvl\Seo\Exceptions\StaleSeoProfileException;
use Nvl\Seo\Exceptions\StaleSeoRedirectException;
use Nvl\Seo\Models\SeoProfile;
use Nvl\Seo\Rules\ValidStructuredData;
use Nvl\Seo\Services\AbsoluteUrl;
use Nvl\Seo\Services\SeoDoctor;
use Nvl\Seo\Services\SeoHeadRenderer;
use Nvl\Seo\Services\SeoProfiles;
use Nvl\Seo\Services\SeoReader;
use Nvl\Seo\Services\SeoRedirects;
use Nvl\Seo\Services\SeoRouteResolver;
use Nvl\Seo\Services\SitemapCache;
use Nvl\Seo\Services\SitemapGenerator;
use Nvl\Seo\Services\SitemapRegistry;
use Nvl\Seo\Services\StructuredDataBuilder;
use Nvl\Seo\Services\StructuredDataRegistry;
use Nvl\Seo\Support\SeoAuthorizationContext;
use Nvl\Seo\Tests\Fixtures\SeoManagementInput;
use Nvl\Seo\Tests\Fixtures\TestIntegerSeoOwner;
use Nvl\Seo\Tests\Fixtures\TestSeoOwner;
use Nvl\Seo\Tests\Fixtures\TestStringSeoOwner;
use Nvl\Seo\ValueObjects\SeoImage;
use Nvl\Seo\ValueObjects\SitemapEntry;
use Nvl\Seo\ValueObjects\StructuredDataNode;
use Nvl\Support\Enums\SystemActor;
use Nvl\Translatable\Contracts\TranslationResourceAuthorizer;
use Nvl\Translatable\Enums\TranslationResourceAbility;
use Nvl\Translatable\Enums\TranslationSyncMode;
use Nvl\Translatable\Exceptions\TranslationResourceException;
use Nvl\Translatable\Services\TranslationResourceRegistry;
use Nvl\Translatable\Services\TranslationResourceVersioner;
use Nvl\Translatable\Services\TranslationWriter;
use Nvl\Translatable\TranslationResourceDefinition;

function seoOwner(string $name = 'Article'): TestSeoOwner
{
    return TestSeoOwner::query()->create(['name' => $name]);
}

function seoPayload(array $overrides = []): array
{
    return array_replace_recursive([
        'isIndexable' => true,
        'isFollowable' => true,
        'sitemapIncluded' => true,
        'sitemapPriority' => '0.8',
        'sitemapChangeFrequency' => 'weekly',
        'translations' => [
            'en' => [
                'path' => '/products/red-dress/',
                'title' => 'Red Dress',
                'description' => 'A red dress.',
                'imageUrl' => 'https://cdn.example.test/red.jpg',
                'imageAlt' => 'Red dress',
                'structuredData' => [
                    '@context' => 'https://schema.org',
                    '@type' => 'Product',
                    'name' => 'Red Dress',
                ],
            ],
            'bg' => [
                'path' => '/bg/produkti/chervena-roklya',
                'title' => 'Червена рокля',
                'description' => 'Червена рокля.',
            ],
        ],
    ], $overrides);
}

it('resolves unowned provider facts and authorization from canonical persisted owners', function (): void {
    $owner = seoOwner('Persisted owner');
    app(SeoProfiles::class)->sync(SystemActor::Background, $owner, seoPayload());
    $owner->name = 'Dirty caller';
    $owner->setRelation('untrusted', new TestSeoOwner(['name' => 'Injected relation']));
    app()->instance(SeoAuthorization::class, new class implements SeoAuthorization
    {
        public function authorize(SeoAuthorizationContext $context): void
        {
            expect($context->owner?->getAttribute('name'))->toBe('Persisted owner')
                ->and($context->owner?->getRelations())->toBe([]);
        }
    });

    $resolved = app(SeoReader::class)->resolve(SystemActor::Background, $owner, 'en');
    $node = collect($resolved['structuredData'][0]['@graph'])->firstWhere('@type', 'Thing');
    expect($node['name'])->toBe('Persisted owner');
});

it('rejects mutated SEO input identity and reloads stale profile status', function (): void {
    $owner = seoOwner('Canonical owner');
    $profile = app(SeoProfiles::class)->sync(SystemActor::Background, $owner, seoPayload());
    $profile->status = 'inactive';
    $profile->save();
    $profile->status = 'active';
    expect(app(SeoReader::class)->resolve(SystemActor::Background, $profile, 'en')['canonicalUrl'])->toBeNull();

    $owner->setTable('foreign_seo_table');
    expect(fn () => app(SeoReader::class)->resolve(SystemActor::Background, $owner, 'en'))
        ->toThrow(InvalidSeoMutationException::class);
});

it('rejects profile scope spoofing and unavailable owners', function (): void {
    $owner = seoOwner('Private owner');
    $profile = app(SeoProfiles::class)->sync(SystemActor::Background, $owner, seoPayload(), 'private');
    $contexts = [];
    app()->instance(SeoAuthorization::class, new class($contexts) implements SeoAuthorization
    {
        public function __construct(private array &$contexts) {}

        public function authorize(SeoAuthorizationContext $context): void
        {
            $this->contexts[] = $context;
        }
    });
    $reader = app(SeoReader::class);

    expect(fn () => $reader->resolve(SystemActor::Background, $profile, 'en', 'public'))
        ->toThrow(InvalidSeoMutationException::class)
        ->and($reader->resolve(SystemActor::Background, $profile, 'en', 'private')['canonicalUrl'])
        ->toBe('https://example.test/products/red-dress')
        ->and($contexts)->toHaveCount(1)
        ->and($contexts[0]->owner)->toBeInstanceOf(TestSeoOwner::class)
        ->and($contexts[0]->owner->is($owner))->toBeTrue()
        ->and($contexts[0]->profile?->is($profile))->toBeTrue()
        ->and($contexts[0]->scope)->toBe('private');

    SeoProfile::query()->whereKey($profile->id)->update(['archived_at' => now()]);
    expect($reader->resolve(SystemActor::Background, $profile, 'en')['canonicalUrl'])->toBeNull();
    SeoProfile::query()->whereKey($profile->id)->update(['archived_at' => null]);

    $originalScopes = TestSeoOwner::getAllGlobalScopes();
    try {
        TestSeoOwner::addGlobalScope('hidden-owner', static function (Builder $query): void {
            $query->where('name', '!=', 'Private owner');
        });
        expect(fn () => $reader->resolve(SystemActor::Background, $profile, 'en'))->toThrow(ModelNotFoundException::class);
    } finally {
        TestSeoOwner::setAllGlobalScopes($originalScopes);
    }

    $owner->delete();
    expect(fn () => $reader->resolve(SystemActor::Background, $profile, 'en'))->toThrow(ModelNotFoundException::class);
});

it('registers migrations, type sources, and centralized translation management', function (): void {
    expect(Schema::hasTable(SeoTables::Profiles))->toBeTrue()
        ->and(Schema::hasTable(SeoTables::I18n))->toBeTrue()
        ->and(app(TranslationResourceRegistry::class)->has('seo.profiles'))->toBeTrue()
        ->and(app(StructuredDataRegistry::class)->keys())
        ->toContain('test.configured-resource');
});

it('atomically attaches localized SEO to any persisted model', function (): void {
    $owner = seoOwner();
    $profile = app(SeoProfiles::class)->sync(SystemActor::Background, $owner, seoPayload());

    expect($profile)->toBeInstanceOf(SeoProfile::class)
        ->and($profile->seoable_type)->toBe($owner->getMorphClass())
        ->and($profile->seoable_id)->toBe($owner->getKey())
        ->and($profile->translations)->toHaveCount(2)
        ->and($profile->getTranslation('en')?->getAttribute('path'))->toBe('/products/red-dress')
        ->and($owner->seoProfile()?->is($profile))->toBeTrue();
});

it('normalizes scopes and locales consistently across writes and route reads', function (): void {
    $owner = seoOwner();
    $profile = app(SeoProfiles::class)->sync(SystemActor::Background,
        owner: $owner,
        data: seoPayload(),
        scope: ' Store.Front ',
    );

    expect($profile->scope)->toBe('store.front')
        ->and($owner->seoProfile('STORE.FRONT')?->is($profile))->toBeTrue()
        ->and(app(SeoRouteResolver::class)->resolve(
            '/products/red-dress',
            'EN',
            'STORE.FRONT',
        )?->is($profile))->toBeTrue()
        ->and(fn () => app(SeoProfiles::class)->sync(SystemActor::Background,
            seoOwner('Invalid scope'),
            seoPayload(),
            'invalid scope',
        ))->toThrow(InvalidSeoMutationException::class);
});

it('supports explicit patch and replace translation semantics', function (): void {
    $owner = seoOwner();
    $action = app(SeoProfiles::class);
    $profile = $action->sync(SystemActor::Background, $owner, seoPayload());

    $action->sync(SystemActor::Background, $owner, [
        'translations' => [
            'en' => ['title' => 'Updated title'],
        ],
    ]);
    $profile->refresh()->load('translations');

    expect($profile->translations)->toHaveCount(2)
        ->and($profile->getTranslation('en')?->getAttribute('title'))->toBe('Updated title')
        ->and($profile->getTranslation('en')?->getAttribute('description'))->toBe('A red dress.');

    $action->sync(SystemActor::Background,
        $owner,
        [
            'translations' => [
                'en' => ['title' => 'Only English'],
            ],
        ],
        translationMode: TranslationSyncMode::Replace,
    );
    $profile->refresh()->load('translations');

    expect($profile->translations)->toHaveCount(1)
        ->and($profile->translations->first()?->locale)->toBe('en');
});

it('enforces unique normalized paths per scope and locale in the database', function (): void {
    $action = app(SeoProfiles::class);
    $action->sync(SystemActor::Background, seoOwner('One'), seoPayload());

    expect(fn () => $action->sync(SystemActor::Background,
        seoOwner('Two'),
        seoPayload([
            'translations' => [
                'en' => [
                    'path' => 'products//red-dress',
                    'title' => 'Duplicate',
                ],
                'bg' => [
                    'path' => '/bg/other',
                    'title' => 'Other',
                ],
            ],
        ]),
    ))->toThrow(SeoPathConflictException::class);
});

it('resolves canonical hreflang social robots and structured metadata', function (): void {
    $owner = seoOwner();
    app(SeoProfiles::class)->sync(SystemActor::Background, $owner, seoPayload([
        'isIndexable' => false,
        'maxSnippet' => 120,
    ]));

    $seo = app(SeoReader::class)->resolve(SystemActor::Background, $owner, 'bg');

    expect($seo['title'])->toBe('Червена рокля | Example')
        ->and($seo['canonicalUrl'])->toBe('https://example.test/bg/produkti/chervena-roklya')
        ->and($seo['robots'])->toContain('noindex', 'max-snippet:120')
        ->and($seo['alternates'])->toHaveKeys(['en', 'bg', 'x-default'])
        ->and($seo['openGraph']['og:title'])->toBe('Червена рокля')
        ->and($seo['openGraphLocales'])->toBe(['en'])
        ->and($seo['twitter']['twitter:card'])->toBe('summary_large_image');
});

it('falls back each localized field while preserving intentional empty values', function (): void {
    $owner = seoOwner();
    app(SeoProfiles::class)->sync(SystemActor::Background, $owner, seoPayload([
        'translations' => [
            'bg' => [
                'title' => null,
                'description' => '',
                'imageUrl' => null,
                'imageAlt' => null,
                'structuredData' => null,
            ],
        ],
    ]));

    $seo = app(SeoReader::class)->resolve(SystemActor::Background, $owner, 'bg');

    expect($seo['title'])->toBe('Red Dress | Example')
        ->and($seo['description'])->toBeNull()
        ->and($seo['openGraph']['og:image'])->toBe('https://cdn.example.test/red.jpg')
        ->and($seo['openGraph']['og:image:alt'])->toBe('Red dress')
        ->and($seo['structuredData'])->toHaveCount(1);
});

it('rejects non-http absolute urls and renders every configured default robots directive', function (): void {
    config()->set([
        'nvl-seo.defaults.robots.max_snippet' => 160,
        'nvl-seo.defaults.robots.max_video_preview' => 30,
    ]);

    $seo = app(SeoReader::class)->resolve(SystemActor::Background, seoOwner(), 'en');

    expect(app(AbsoluteUrl::class)->resolve('ftp://files.example.test/catalog.xml'))->toBeNull()
        ->and(app(AbsoluteUrl::class)->resolve('/catalog'))->toBe('https://example.test/catalog')
        ->and($seo['robots'])->toContain(
            'max-snippet:160',
            'max-image-preview:large',
            'max-video-preview:30',
        );
});

it('rejects invalid crawler assets and protects structured data identity', function (): void {
    $builder = app(StructuredDataBuilder::class);
    $schema = $builder->schema('Article', [
        '@context' => 'https://malicious.example.test',
        '@type' => 'WrongType',
        'headline' => 'Safe headline',
    ]);

    expect($schema['@context'])->toBe('https://schema.org')
        ->and($schema['@type'])->toBe('Article')
        ->and(fn () => new SeoImage('/relative.jpg'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new SitemapEntry('javascript:alert(1)'))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn () => $builder->breadcrumbs([]))
        ->toThrow(InvalidArgumentException::class);
});

it('composes resource-aware providers and editor overrides into one linked graph', function (): void {
    $registry = app(StructuredDataRegistry::class);
    $registry->register(
        key: 'catalog.product',
        resourceClass: TestSeoOwner::class,
        provider: new class implements StructuredDataProvider
        {
            public function provide(
                Model $resource,
                array $context,
            ): iterable {
                yield StructuredDataNode::make(
                    type: StructuredDataType::Product,
                    id: $context['canonicalUrl'].'#product',
                    properties: [
                        'name' => $resource->getAttribute('name'),
                        'url' => $context['canonicalUrl'],
                        'mainEntityOfPage' => ['@id' => $context['canonicalUrl'].'#webpage'],
                        'brand' => [
                            '@type' => 'Organization',
                            'name' => 'Generated brand',
                        ],
                    ],
                );
            }
        },
        priority: 100,
    );
    $owner = seoOwner('Generated product name');
    app(SeoProfiles::class)->sync(SystemActor::Background, $owner, seoPayload([
        'translations' => [
            'en' => [
                'structuredData' => [
                    '@context' => 'https://schema.org',
                    '@type' => 'Product',
                    '@id' => 'https://example.test/products/red-dress#product',
                    'name' => 'Editor product name',
                    'sku' => 'SKU-1',
                ],
            ],
        ],
    ]));

    $resolved = app(SeoReader::class)->resolve(SystemActor::Background, $owner, 'en');
    $graph = $resolved['structuredData'][0]['@graph'];
    $nodes = collect($graph)->keyBy('@id');

    expect($resolved['structuredData'])->toHaveCount(1)
        ->and($resolved['structuredData'][0]['@context'])->toBe('https://schema.org')
        ->and($nodes)->toHaveKeys([
            'https://example.test#website',
            'https://example.test/products/red-dress#webpage',
            'https://example.test/products/red-dress#product',
        ])
        ->and($nodes['https://example.test/products/red-dress#product']['name'])
        ->toBe('Editor product name')
        ->and($nodes['https://example.test/products/red-dress#product']['sku'])->toBe('SKU-1')
        ->and($nodes['https://example.test/products/red-dress#product']['brand']['name'])
        ->toBe('Generated brand');
});

it('validates JSON-LD graph grammar without restricting future schema types', function (): void {
    $failures = [];
    $rule = new ValidStructuredData;

    $rule->validate('structuredData', [
        '@context' => 'https://untrusted.example.test',
        '@type' => 'Product',
    ], static function (string $message) use (&$failures): void {
        $failures[] = $message;
    });

    expect($failures)->toHaveCount(1)
        ->and(fn () => app(StructuredDataRegistry::class)->register(
            'duplicate',
            TestSeoOwner::class,
            new class implements StructuredDataProvider
            {
                public function provide(
                    Model $resource,
                    array $context,
                ): iterable {
                    yield StructuredDataNode::make('FutureSchemaType');
                }
            },
        ))->not->toThrow(InvalidArgumentException::class)
        ->and(app(StructuredDataBuilder::class)->schema('FutureSchemaType', []))
        ->toHaveKey('@type', 'FutureSchemaType');
});

it('renders escaped head tags and script-safe json ld', function (): void {
    $owner = seoOwner();
    app(SeoProfiles::class)->sync(SystemActor::Background, $owner, seoPayload([
        'translations' => [
            'en' => [
                'title' => '<script>alert(1)</script>',
                'description' => '"quoted"',
                'structuredData' => [
                    '@context' => 'https://schema.org',
                    '@type' => 'Thing',
                    'name' => '</script><script>alert(1)</script>',
                ],
            ],
        ],
    ]));

    $html = app(SeoHeadRenderer::class)->render($owner, SystemActor::Background, 'en');

    expect($html)->toContain('&lt;script&gt;alert(1)&lt;/script&gt;')
        ->and($html)->toContain('&quot;quoted&quot;')
        ->and($html)->toContain('property="og:locale:alternate" content="bg"')
        ->and($html)->toContain('\\u003C/script\\u003E')
        ->and($html)->not->toContain('</script><script>alert(1)</script>');
});

it('resolves routes, generates localized sitemap XML, and serves public files', function (): void {
    $owner = seoOwner();
    $profile = app(SeoProfiles::class)->sync(SystemActor::Background, $owner, seoPayload());

    expect(app(SeoRouteResolver::class)->resolve(
        'products/red-dress/',
        'en',
    )?->is($profile))->toBeTrue();

    $xml = app(SitemapGenerator::class)->generate();

    expect($xml)->toContain('<urlset')
        ->and($xml)->toContain('https://example.test/products/red-dress')
        ->and($xml)->toContain('hreflang="bg"');

    $this->get('/sitemap.xml')
        ->assertOk()
        ->assertHeader('content-type', 'application/xml; charset=UTF-8')
        ->assertSee('https://example.test/products/red-dress', false);
    $this->get('/robots.txt')
        ->assertOk()
        ->assertHeader('content-type', 'text/plain; charset=UTF-8')
        ->assertSee('Sitemap: https://example.test/sitemap.xml', false);
});

it('deletes profiles and cascades localized rows', function (): void {
    $owner = seoOwner();
    $profile = app(SeoProfiles::class)->sync(SystemActor::Background, $owner, seoPayload());

    expect(app(SeoProfiles::class)->delete(SystemActor::Background, $profile))->toBeTrue()
        ->and(SeoProfile::query()->count())->toBe(0)
        ->and(DB::table(SeoTables::I18n)->count())->toBe(0);
});

it('authorizes cleanup against the canonical soft-deleted owner', function (): void {
    $owner = seoOwner();
    $profile = app(SeoProfiles::class)->sync(SystemActor::Background, $owner, seoPayload());
    $owner->delete();
    $seen = null;
    app()->instance(SeoAuthorization::class, new class($seen) implements SeoAuthorization
    {
        public function __construct(private mixed &$seen) {}

        public function authorize(SeoAuthorizationContext $context): void
        {
            $this->seen = $context;
        }
    });

    expect(TestSeoOwner::query()->find($owner->id))->toBeNull()
        ->and(app(SeoProfiles::class)->delete(SystemActor::Background, $profile, $profile->revision))->toBeTrue()
        ->and($seen->ability)->toBe(SeoAbility::Delete)
        ->and($seen->owner->is($owner))->toBeTrue()
        ->and($seen->owner->trashed())->toBeTrue()
        ->and(SeoProfile::query()->find($profile->id))->toBeNull()
        ->and(DB::table(SeoTables::I18n)->where('seo_profile_id', $profile->id)->count())->toBe(0);
});

it('authorizes archive and delete with a null owner when the owner was hard-deleted out-of-band but refuses scoped-out live owners', function (): void {
    $owner = seoOwner('Orphaned owner');
    $profile = app(SeoProfiles::class)->sync(SystemActor::Background, $owner, seoPayload());
    DB::table($owner->getTable())->where('id', $owner->getKey())->delete();

    $seen = [];
    app()->instance(SeoAuthorization::class, new class($seen) implements SeoAuthorization
    {
        /** @param  list<SeoAuthorizationContext>  $seen */
        public function __construct(private array &$seen) {}

        public function authorize(SeoAuthorizationContext $context): void
        {
            $this->seen[] = $context;
        }
    });

    $archived = app(SeoProfiles::class)->archive(SystemActor::Background, $profile, true, $profile->revision);
    expect($archived->status)->toBe('archived')
        ->and(app(SeoProfiles::class)->delete(SystemActor::Background, $archived, $archived->revision))->toBeTrue()
        ->and($seen)->toHaveCount(2)
        ->and($seen[0]->ability)->toBe(SeoAbility::Archive)
        ->and($seen[0]->owner)->toBeNull()
        ->and($seen[1]->ability)->toBe(SeoAbility::Delete)
        ->and($seen[1]->owner)->toBeNull()
        ->and(SeoProfile::query()->find($profile->id))->toBeNull();

    $integerOwner = TestIntegerSeoOwner::query()->create(['name' => 'Integer owner']);
    $integerProfile = app(SeoProfiles::class)->sync(SystemActor::Background, $integerOwner, seoPayload());
    $integerOwner->delete();
    expect(app(SeoProfiles::class)->delete(SystemActor::Background, $integerProfile, $integerProfile->revision))->toBeTrue();

    $hiddenOwner = seoOwner('Hidden owner');
    $hiddenProfile = app(SeoProfiles::class)->sync(SystemActor::Background, $hiddenOwner, seoPayload());
    $originalScopes = TestSeoOwner::getAllGlobalScopes();
    try {
        TestSeoOwner::addGlobalScope('hide-owner', static function (Builder $query): void {
            $query->where('name', '!=', 'Hidden owner');
        });
        expect(fn () => app(SeoProfiles::class)->archive(SystemActor::Background, $hiddenProfile, true, $hiddenProfile->revision))
            ->toThrow(ModelNotFoundException::class)
            ->and(fn () => app(SeoProfiles::class)->delete(SystemActor::Background, $hiddenProfile, $hiddenProfile->revision))
            ->toThrow(ModelNotFoundException::class);
    } finally {
        TestSeoOwner::setAllGlobalScopes($originalScopes);
    }
});

it('rejects stale profile writes and excludes archived profiles from runtime resolution', function (): void {
    $owner = seoOwner();
    $action = app(SeoProfiles::class);
    $profile = $action->sync(SystemActor::Background, $owner, seoPayload());
    $revision = $profile->revision;

    $updated = $action->sync(SystemActor::Background, $owner, seoPayload([
        'expected_revision' => $revision,
        'translations' => ['en' => ['title' => 'Fresh']],
    ]));

    expect(fn () => $action->sync(SystemActor::Background, $owner, seoPayload([
        'expected_revision' => $revision,
        'translations' => ['en' => ['title' => 'Stale']],
    ])))->toThrow(StaleSeoProfileException::class);

    app(SeoProfiles::class)->archive(SystemActor::Background, $updated, true, $updated->revision);

    expect(app(SeoRouteResolver::class)->resolve('/products/red-dress', 'en'))->toBeNull();
});

it('provides typed management actions while management routes stay disabled', function (): void {
    app()->instance(SeoAuthorization::class, new class implements SeoAuthorization
    {
        public function authorize(SeoAuthorizationContext $context): void {}
    });
    $owner = seoOwner();
    $profile = app(SeoProfiles::class)->sync(SystemActor::Background, $owner, seoPayload());
    $target = seoOwner('Duplicate target');
    $duplicate = app(SeoProfiles::class)->duplicate(SystemActor::Background, $profile, $target, 'secondary');
    $page = app(SeoReader::class)->paginate(SystemActor::Background, ['per_page' => 10]);
    $preview = app(SeoReader::class)->resolve(SystemActor::Background, $profile, 'en');
    $status = app(SeoProfiles::class)->status(SystemActor::Background);

    expect($duplicate->seoable_id)->toBe($target->getKey())
        ->and($page->total())->toBe(2)
        ->and($preview['title'])->toBe('Red Dress | Example')
        ->and($status)->toBe(['active' => 2, 'archived' => 0, 'total' => 2])
        ->and(fn () => app(SeoProfiles::class)->duplicate(SystemActor::Background,
            $profile,
            $target,
            'secondary',
        ))->toThrow(StaleSeoProfileException::class);

    $this->getJson('/nvl/api/v1/seo/profiles')->assertNotFound();
});

it('normalizes redirect identity and rejects unsupported locales and stale creates', function (): void {
    $action = app(SeoRedirects::class);
    $redirect = $action->sync(SystemActor::Background, null, [
        'sourcePath' => '/localized',
        'target' => '/destination',
        'locale' => 'EN',
        'expected_revision' => 0,
    ]);

    expect($redirect->locale)->toBe('en')
        ->and(fn () => $action->sync(SystemActor::Background, null, [
            'sourcePath' => '/localized',
            'target' => '/replacement',
            'locale' => 'en',
            'expected_revision' => 0,
        ]))->toThrow(StaleSeoRedirectException::class)
        ->and(fn () => $action->sync(SystemActor::Background, null, [
            'sourcePath' => '/unsupported',
            'target' => '/destination',
            'locale' => 'fr',
        ]))->toThrow(InvalidSeoMutationException::class);
});

it('ignores expired redirects while flattening a new chain', function (): void {
    $action = app(SeoRedirects::class);
    $action->sync(SystemActor::Background, null, [
        'sourcePath' => '/expired',
        'target' => '/old-target',
        'expiresAt' => now()->subMinute()->toAtomString(),
    ]);
    $redirect = $action->sync(SystemActor::Background, null, [
        'sourcePath' => '/source',
        'target' => '/expired',
    ]);

    expect($redirect->target)->toBe('/expired');
});

it('preserves safe query strings and fragments on internal redirect targets', function (): void {
    $action = app(SeoRedirects::class);
    $redirect = $action->sync(SystemActor::Background,
        null,
        [
            'sourcePath' => '/campaign',
            'target' => '/landing/?utm_source=legacy#offer',
            'metadata' => ['source' => 'legacy-import'],
        ],
    );
    $updated = $action->sync(SystemActor::Background,
        $redirect,
        [
            'sourcePath' => '/campaign',
            'target' => '/landing/?utm_source=current#offer',
            'expected_revision' => $redirect->revision,
        ],
    );

    expect($updated->target)->toBe('/landing?utm_source=current#offer')
        ->and($updated->metadata)->toBe(['source' => 'legacy-import'])
        ->and(fn () => $action->sync(SystemActor::Background,
            null,
            [
                'sourcePath' => '/self-query',
                'target' => '/self-query?campaign=legacy',
            ],
        ))->toThrow(SeoRedirectLoopException::class)
        ->and(fn () => app(SeoRedirects::class)->sync(SystemActor::Background,
            null,
            [
                'sourcePath' => '/network-path',
                'target' => '//malicious.example.test/path',
            ],
        ))->toThrow(InvalidSeoMutationException::class);
});

it('exposes an authorized alias-based management API with mandatory revisions', function (): void {
    config()->set([
        'nvl-seo.management.enabled' => true,
        'nvl-seo.management.path' => 'api/internal/seo',
        'nvl-seo.management.name' => 'internal.seo',
        'nvl-seo.management.middleware' => ['api'],
        'nvl-seo.authorization.ability' => 'manage-seo',
    ]);
    Gate::define(
        'manage-seo',
        static fn (
            ?Authenticatable $actor,
            SeoAuthorizationContext $context,
        ): bool => $context->owner?->getAttribute('name') !== 'Denied owner',
    );
    require __DIR__.'/../Fixtures/management.php';
    app('router')->getRoutes()->refreshNameLookups();
    $owner = seoOwner('Managed owner');

    expect(Route::has('internal.seo.profiles.index'))->toBeTrue()
        ->and(Route::has('nvl.seo.management.profiles.index'))->toBeFalse();

    $this->postJson('/api/internal/seo/profiles', [
        'ownerAlias' => 'article',
        'ownerId' => $owner->getKey(),
        'profile' => [
            'translations' => [
                'en' => [
                    'path' => '/misspelled',
                    'titel' => 'Misspelled title',
                ],
            ],
        ],
    ])->assertUnprocessable();

    $created = $this->postJson('/api/internal/seo/profiles', [
        'ownerAlias' => 'article',
        'ownerId' => $owner->getKey(),
        'profile' => [
            'translations' => [
                'en' => [
                    'path' => '/managed',
                    'title' => 'Managed title',
                ],
            ],
        ],
    ])
        ->assertCreated()
        ->assertJsonPath('data.ownerAlias', 'article')
        ->assertJsonPath('data.ownerMorphType', $owner->getMorphClass());
    $profileId = $created->json('data.id');
    $revision = $created->json('data.revision');

    expect($profileId)->toBeString()
        ->and($revision)->toBeInt();

    $this->postJson('/api/internal/seo/profiles', [
        'ownerAlias' => 'article',
        'ownerId' => $owner->getKey(),
        'profile' => [
            'expected_revision' => $revision,
            'translations' => [
                'en' => ['title' => 'Create endpoint update'],
            ],
        ],
    ])->assertUnprocessable();

    $this->putJson("/api/internal/seo/profiles/{$profileId}", [
        'translations' => ['en' => ['title' => 'Missing revision']],
    ])->assertUnprocessable();

    expect(SeoProfile::query()->find($profileId))->toBeInstanceOf(SeoProfile::class);
    $this->putJson("/api/internal/seo/profiles/{$profileId}", [
        'expected_revision' => $revision,
        'translations' => ['en' => ['title' => 'Updated title']],
        'titel' => 'Unsupported root field',
    ])->assertUnprocessable();
    $this->putJson("/api/internal/seo/profiles/{$profileId}", [
        'expected_revision' => $revision,
        'translations' => ['en' => ['title' => 'Updated title']],
    ])
        ->assertOk()
        ->assertJsonPath('data.translations.en.title', 'Updated title');
    $this->putJson("/api/internal/seo/profiles/{$profileId}", [
        'expected_revision' => $revision,
        'translations' => ['en' => ['title' => 'Stale title']],
    ])
        ->assertConflict()
        ->assertJsonPath('error.code', 'stale_seo_profile')
        ->assertJsonPath('error.context.profileId', $profileId);

    $integerOwner = TestIntegerSeoOwner::query()->create([
        'name' => 'Integer managed owner',
    ]);
    $this->postJson('/api/internal/seo/profiles', [
        'ownerAlias' => 'integer-article',
        'ownerId' => $integerOwner->getKey(),
        'profile' => [
            'translations' => [
                'en' => [
                    'path' => '/managed-integer',
                    'title' => 'Managed integer owner',
                ],
            ],
        ],
    ])
        ->assertCreated()
        ->assertJsonPath('data.ownerAlias', 'integer-article')
        ->assertJsonPath('data.ownerId', (string) $integerOwner->getKey());

    $denied = seoOwner('Denied owner');
    $this->postJson('/api/internal/seo/profiles', [
        'ownerAlias' => 'article',
        'ownerId' => $denied->getKey(),
        'profile' => ['translations' => ['en' => ['title' => 'Denied']]],
    ])->assertForbidden();
});

it('accepts valid schema types that begin with digits', function (): void {
    $failures = [];
    $rule = new ValidStructuredData;
    $rule->validate('structuredData', [
        '@context' => 'https://schema.org',
        '@type' => '3DModel',
        'name' => 'Product model',
    ], static function (string $message) use (&$failures): void {
        $failures[] = $message;
    });

    expect($failures)->toBeEmpty()
        ->and(StructuredDataNode::make('3DModel')->type)->toBe('3DModel');
});

it('requires SEO domain actions for centralized translation mutations', function (): void {
    $profile = app(SeoProfiles::class)->sync(SystemActor::Background, seoOwner(), seoPayload());
    $revision = $profile->revision;
    $cache = app(SitemapCache::class);
    $key = $cache->key($profile->scope);
    $version = app(TranslationResourceVersioner::class)->version($profile);
    app()->instance(TranslationResourceAuthorizer::class, new class implements TranslationResourceAuthorizer
    {
        public function allows(Authenticatable|SystemActor $actor, TranslationResourceAbility $ability, TranslationResourceDefinition $resource, ?Model $record = null): bool
        {
            return true;
        }
    });

    expect(fn () => app(TranslationWriter::class)->sync(
        $profile,
        ['en' => ['title' => 'Central write']],
        SystemActor::Background,
        expectedVersion: $version,
    ))->toThrow(TranslationResourceException::class, 'owning package service')
        ->and($profile->fresh()?->revision)->toBe($revision)
        ->and($cache->key($profile->scope))->toBe($key);
});

it('caches sitemap builds, returns etags, and rejects duplicate source keys', function (): void {
    $this->commitDatabaseFixture();
    $source = new class implements SitemapSource
    {
        public int $scans = 0;

        public function entries(string $scope): iterable
        {
            $this->scans++;

            yield new SitemapEntry('https://example.test/additional');
        }
    };
    $registry = app(SitemapRegistry::class);
    $registry->register($source, 'test.counting');
    $generator = app(SitemapGenerator::class);
    $generator->generate();
    $generator->generate();
    $response = $this->get('/sitemap.xml')->assertOk();
    $etag = $response->headers->get('ETag');

    expect($source->scans)->toBe(1)
        ->and($etag)->toBeString()
        ->and(fn () => $registry->register($source, 'test.counting'))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn () => $registry->register($source, '   '))
        ->toThrow(InvalidArgumentException::class);

    $this->withHeader('If-None-Match', $etag)->get('/sitemap.xml')
        ->assertStatus(304);
});

it('enforces the configured uncompressed sitemap byte limit', function (): void {
    config()->set([
        'nvl-seo.sitemap.cache_seconds' => 0,
        'nvl-seo.sitemap.max_bytes' => 100,
    ]);
    app(SeoProfiles::class)->sync(SystemActor::Background, seoOwner(), seoPayload());

    expect(fn () => app(SitemapGenerator::class)->generate())
        ->toThrow(LogicException::class, 'byte artifact limit');
});

it('flattens redirect chains, rejects loops and stale revisions, and records hits', function (): void {
    $action = app(SeoRedirects::class);
    $first = $action->sync(SystemActor::Background, null, [
        'sourcePath' => '/old',
        'target' => '/new',
    ]);
    $second = $action->sync(SystemActor::Background, null, [
        'sourcePath' => '/older',
        'target' => '/old',
    ]);

    expect($second->target)->toBe('/new')
        ->and(app(SeoRedirects::class)->resolve(SystemActor::Background, '/older')['target'])->toBe('/new')
        ->and($second->fresh()?->hit_count)->toBe(1)
        ->and(fn () => $action->sync(SystemActor::Background, $first, [
            'sourcePath' => '/old',
            'target' => '/newer',
            'expected_revision' => $first->revision - 1,
        ]))->toThrow(StaleSeoRedirectException::class)
        ->and(fn () => $action->sync(SystemActor::Background, null, [
            'sourcePath' => '/new',
            'target' => '/older',
        ]))->toThrow(SeoRedirectLoopException::class)
        ->and(fn () => $action->sync(SystemActor::Background, null, [
            'sourcePath' => '/unsafe',
            'target' => 'javascript:alert(1)',
        ]))->toThrow(InvalidSeoMutationException::class);

    $action->sync(SystemActor::Background, null, [
        'sourcePath' => '/absolute-hop',
        'target' => 'https://example.test/final?campaign=legacy#offer',
    ]);
    $preserved = $action->sync(SystemActor::Background, null, [
        'sourcePath' => '/before-absolute-hop',
        'target' => '/absolute-hop',
    ]);

    expect($preserved->target)
        ->toBe('https://example.test/final?campaign=legacy#offer');
});

it('lists every scope for one authorized owner without including other owners', function (): void {
    $owner = seoOwner();
    $other = seoOwner('Other article');
    $writer = app(SeoProfiles::class);
    $writer->sync(SystemActor::Background, $owner, seoPayload());
    $writer->sync(SystemActor::Background, $owner, seoPayload(), 'second-site');
    $writer->sync(SystemActor::Background, $other, seoPayload(['translations' => [
        'en' => ['path' => '/other'], 'bg' => ['path' => '/bg/other'],
    ]]));
    $contexts = new ArrayObject;
    app()->instance(SeoAuthorization::class, new class($contexts) implements SeoAuthorization
    {
        public function __construct(private ArrayObject $contexts) {}

        public function authorize(SeoAuthorizationContext $context): void
        {
            $this->contexts[] = $context;
        }
    });

    $page = app(SeoReader::class)->paginate(SystemActor::Background, ['ownerAlias' => 'article', 'per_page' => 1, 'ownerId' => $owner->id]);

    expect($page->total())->toBe(2)
        ->and($page->count())->toBe(1)
        ->and($contexts[0]->owner?->getKey())->toBe($owner->id)
        ->and($contexts[0]->scope)->toBeNull();
});

it('requires an owner alias when filtering profile management by owner identity', function (): void {
    expect(fn () => SeoManagementInput::profiles(['ownerId' => 'owner-1']))
        ->toThrow(ValidationException::class);
    expect(fn () => app(SeoReader::class)->paginate(SystemActor::Background, ['ownerId' => 'owner-1']))
        ->toThrow(InvalidArgumentException::class);
});

it('retains sparse native management patches with explicit nulls and typed revisions', function (): void {
    $patch = SeoManagementInput::update([
        'expectedRevision' => '4',
        'isIndexable' => '0',
        'maxSnippet' => null,
        'translations' => ['bg' => ['title' => null]],
    ]);

    expect($patch['expected_revision'])->toBe(4)
        ->and($patch['isIndexable'])->toBeFalse()
        ->and($patch['maxSnippet'])->toBeNull()
        ->and($patch['translations'])->toBe(['bg' => ['title' => null]])
        ->and($patch)->not->toHaveKeys(['isFollowable', 'metadata', 'sitemapIncluded', 'expectedRevision']);

    expect(SeoManagementInput::profiles(['perPage' => '5', 'page' => '2']))
        ->toBe(['page' => 2, 'per_page' => 5]);
});

it('rejects unsupported native management patch fields before reaching services', function (array $input): void {
    expect(fn () => SeoManagementInput::update(['expected_revision' => 1, ...$input]))
        ->toThrow(ValidationException::class);
})->with([
    'protected owner' => [['ownerId' => 'another-owner']],
    'unknown field' => [['unsupported' => true]],
    'unknown locale field' => [['translations' => ['en' => ['unsupported' => true]]]],
]);

it('uses the resolved canonical integer key for owner profile filtering', function (): void {
    $owner = TestIntegerSeoOwner::query()->create(['name' => 'Native integer']);
    app(SeoProfiles::class)->sync(SystemActor::Background, $owner, seoPayload());
    app()->instance(SeoAuthorization::class, new class implements SeoAuthorization
    {
        public function authorize(SeoAuthorizationContext $context): void {}
    });
    $page = app(SeoReader::class)->paginate(SystemActor::Background, ['ownerAlias' => 'integer-article', 'ownerId' => '00'.$owner->getKey()]);

    expect($page->total())->toBe(1);
});

it('keeps case-distinct and padded owner identities isolated under native package collation', function (): void {
    $driver = DB::connection()->getDriverName();
    if ($driver === 'sqlite') {
        Schema::table(SeoTables::get(SeoTables::Profiles), static function (Blueprint $table): void {
            $table->string('seoable_id')->collation('NOCASE')->change();
        });
    }
    $owner = new TestStringSeoOwner;
    $owner->forceFill(['id' => 'Owner-A', 'name' => 'Upper'])->save();
    $foreign = new TestStringSeoOwner;
    $foreign->forceFill(['id' => 'owner-a', 'name' => 'Lower'])->save();
    $profile = app(SeoProfiles::class)->sync(SystemActor::Background, $owner, seoPayload(), 'one');
    app(SeoProfiles::class)->sync(SystemActor::Background, $foreign, seoPayload(), 'two');
    $padded = $profile->replicate();
    $padded->forceFill(['scope' => 'three', 'seoable_id' => 'Owner-A '])->save();
    app()->instance(SeoAuthorization::class, new class implements SeoAuthorization
    {
        public function authorize(SeoAuthorizationContext $context): void {}
    });

    $page = app(SeoReader::class)->paginate(SystemActor::Background, ['ownerAlias' => 'string-article', 'ownerId' => $owner->getKey()]);
    expect($page->total())->toBe(1)
        ->and($page->items()[0]->seoable_id)->toBe('Owner-A');
});

it('keeps owner reads and mutations separate from collating or trimmed identities', function (
    string $ownerId,
    string $foreignId,
    string $operation,
): void {
    $driver = DB::connection()->getDriverName();
    if ($driver === 'sqlite') {
        Schema::table(SeoTables::get(SeoTables::Profiles), static function (Blueprint $table): void {
            $table->string('seoable_id')->collation('NOCASE')->change();
        });
    }
    $owner = new TestStringSeoOwner;
    $owner->forceFill(['id' => $ownerId, 'name' => 'Requested owner'])->save();
    $foreign = new TestStringSeoOwner;
    $foreign->forceFill(['id' => $foreignId, 'name' => 'Foreign owner'])->save();
    $profile = app(SeoProfiles::class)->sync(SystemActor::Background, $foreign, seoPayload(), 'audit');
    app()->instance(SeoAuthorization::class, new class implements SeoAuthorization
    {
        public function authorize(SeoAuthorizationContext $context): void {}
    });

    if ($operation === 'profile') {
        expect(app(SeoReader::class)->forOwner(SystemActor::Background, $owner, 'audit'))->toBeNull();
    } elseif ($operation === 'revision') {
        $revision = app(SeoReader::class)->revisions(SystemActor::Background, $owner, 'audit');
        expect($revision['profileId'])->toBeNull()
            ->and($revision['revision'])->toBe(0)
            ->and($revision['ownerId'])->toBe($ownerId);
    } elseif ($operation === 'relation') {
        expect($owner->seoProfiles()->count())->toBe(0);
    } elseif ($operation === 'existence') {
        expect(TestStringSeoOwner::query()->whereKey($ownerId)->whereHas('seoProfiles')->exists())->toBeFalse();
    } else {
        try {
            $created = app(SeoProfiles::class)->sync(SystemActor::Background, $owner, [
                'sitemapPriority' => '0.2',
            ], 'audit');
            expect($created->seoable_id)->toBe($ownerId);
        } catch (StaleSeoProfileException) {
            // A collating native unique index may reject the second identity, but must never mutate the first.
        }
        expect($profile->fresh()?->revision)->toBe(1)
            ->and($profile->fresh()?->sitemap_priority)->toBe('0.8');
    }
})->with([
    'case-distinct' => ['Owner-A', 'owner-a'],
    'leading-space' => [' Owner-A', 'Owner-A'],
])->with(['profile', 'revision', 'relation', 'existence', 'mutation']);

it('admits current persisted owners before exposing single or batched SEO profiles', function (string $state, string $operation): void {
    $owner = seoOwner('Allowed owner');
    app(SeoProfiles::class)->sync(SystemActor::Background, $owner, seoPayload(), 'audit');
    $originalScopes = TestSeoOwner::getAllGlobalScopes();

    try {
        if ($state === 'relation') {
            $owner->setRelation('policyGrant', $owner->replicate());
        } elseif ($state === 'deleted') {
            TestSeoOwner::query()->whereKey($owner->getKey())->delete();
        } else {
            TestSeoOwner::query()->whereKey($owner->getKey())->update(['name' => 'Revoked owner']);
            if ($state === 'hidden') {
                TestSeoOwner::addGlobalScope('visible-owner', static function (Builder $query): void {
                    $query->where('name', 'Allowed owner');
                });
            }
        }
        app()->instance(SeoAuthorization::class, new class($state === 'relation') implements SeoAuthorization
        {
            public function __construct(private bool $requiresRelation) {}

            public function authorize(SeoAuthorizationContext $context): void
            {
                if ($context->owner?->getAttribute('name') !== 'Allowed owner'
                    || ($this->requiresRelation && ! $context->owner->relationLoaded('policyGrant'))) {
                    throw new AuthorizationException('The current owner cannot be viewed.');
                }
            }
        });
        $read = match ($operation) {
            'profile' => fn () => app(SeoReader::class)->forOwner(SystemActor::Background, $owner, 'audit'),
            'revision' => fn () => app(SeoReader::class)->revisions(SystemActor::Background, $owner, 'audit'),
            'batch' => fn () => app(SeoReader::class)->forOwners(SystemActor::Background, [$owner], 'audit'),
        };
        DB::flushQueryLog();
        DB::enableQueryLog();

        expect($read)->toThrow(in_array($state, ['changed', 'relation'], true) ? AuthorizationException::class : ModelNotFoundException::class)
            ->and(collect(DB::getQueryLog())->contains(
                static fn (array $query): bool => str_contains($query['query'], SeoTables::get(SeoTables::Profiles)),
            ))->toBeFalse();
    } finally {
        DB::disableQueryLog();
        TestSeoOwner::setAllGlobalScopes($originalScopes);
    }
})->with(['changed', 'hidden', 'deleted', 'relation'])->with(['profile', 'revision', 'batch']);

it('reads exact management redirects with their revisions without recording hits', function (): void {
    app()->instance(SeoAuthorization::class, new class implements SeoAuthorization
    {
        public function authorize(SeoAuthorizationContext $context): void
        {
            expect($context->ability)->toBe(SeoAbility::ManageRedirects)
                ->and($context->scope)->toBe('catalogue');
        }
    });
    $writer = app(SeoRedirects::class);
    $neutral = $writer->sync(SystemActor::Background, null, [
        'sourcePath' => '/old', 'target' => '/neutral',
    ], 'catalogue');
    $localized = $writer->sync(SystemActor::Background, null, [
        'sourcePath' => '/old', 'target' => '/localized', 'locale' => 'en',
        'isActive' => false, 'expiresAt' => now()->subDay()->toIso8601String(),
    ], 'catalogue');
    $reader = app(SeoRedirects::class);
    $snapshot = $reader->find(SystemActor::Background, '/old', 'catalogue', 'en');

    expect($snapshot?->id)->toBe($localized->id)
        ->and($snapshot?->revision)->toBe(1)
        ->and($snapshot?->target)->toBe('/localized')
        ->and($snapshot?->is_active)->toBeFalse()
        ->and($reader->find(SystemActor::Background, '/old', 'catalogue')?->id)->toBe($neutral->id)
        ->and($reader->find(SystemActor::Background, '/old', 'catalogue', 'bg'))->toBeNull()
        ->and($localized->fresh()?->hit_count)->toBe(0)
        ->and($localized->fresh()?->last_hit_at)->toBeNull();

    $writer->sync(SystemActor::Background, $localized, [
        'sourcePath' => '/old', 'target' => '/edited', 'locale' => 'en', 'expected_revision' => 1,
    ], 'catalogue');
    expect($reader->find(SystemActor::Background, '/old', 'catalogue', 'en')?->revision)->toBe(2)
        ->and(fn () => $writer->sync(SystemActor::Background, $localized, [
            'sourcePath' => '/old', 'target' => '/stale', 'locale' => 'en',
            'expected_revision' => $snapshot?->revision,
        ], 'catalogue'))->toThrow(StaleSeoRedirectException::class);
});

it('authorizes redirect management reads before exposing a stored or absent identity', function (): void {
    app()->instance(SeoAuthorization::class, new class implements SeoAuthorization
    {
        public function authorize(SeoAuthorizationContext $context): void
        {
            throw new AuthorizationException;
        }
    });

    expect(fn () => app(SeoRedirects::class)->find(SystemActor::Background, '/absent'))
        ->toThrow(AuthorizationException::class);
});

it('generates bounded sitemap indexes and reports package health', function (): void {
    config()->set('nvl-seo.sitemap.max_urls', 1);
    app(SeoProfiles::class)->sync(SystemActor::Background, seoOwner(), seoPayload());
    $generator = app(SitemapGenerator::class);

    expect($generator->generate())->toContain('<sitemapindex')
        ->and($generator->generate())->toContain('sitemap-1.xml', 'sitemap-2.xml')
        ->and($generator->generateChunk(1))->toContain('<urlset')
        ->and(fn () => $generator->generateChunk(3))->toThrow(OutOfBoundsException::class)
        ->and(collect(app(SeoDoctor::class)->inspect())->every(
            static fn ($check): bool => $check['passed'],
        ))->toBeTrue();

    config()->set('nvl-seo.sitemap.cache_seconds', 0);

    expect($generator->generate())->toContain('<sitemapindex')
        ->and($generator->generateChunk(2))->toContain('<urlset')
        ->and($generator->chunkCount())->toBe(2);
});
