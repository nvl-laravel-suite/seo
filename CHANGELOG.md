# Changelog


All notable changes to `nvl/seo` are documented here.

## [Unreleased]

## [8.0.1] - 2026-12-10

<!-- NVL GENERATED CHANGES START -->
### Changed

- harden all 26 packages, sync v8 docs and Boost skills for production
<!-- NVL GENERATED CHANGES END -->

## [8.0.0] - 2026-12-09

### Breaking Changes

- Advance to NVL Light family 8.0.0 and remove multi-tenant `nvl/ownership` isolation, adoption adapters, and `HasOwnership` model coupling.

## [7.4.1] - 2026-12-07

### Fixed

- `nvl-seo.routes.sitemap_path` and `sitemap_chunk_path` default to the site root (`sitemap.xml`, `sitemap-{chunk}.xml`). The previous `nvl/seo/...` defaults with `sitemap.enforce_path_scope` dropped every ordinary page from the built-in sitemap and made registered sources such as Pages fail generation. See UPGRADING.
- The built-in sitemap source omits a locale whose translation `robots` override contains `noindex` or `none`, matching the robots value `SeoReader::resolve()` renders.
- The built-in sitemap source omits profiles whose owner model was deleted or soft deleted, which `SeoReader::resolve()` already refused.
- SEO profile sitemap entries, including SEO-backed Pages entries, carry `<lastmod>` from the later of the profile and translation update times.

### Removed

- The `nvl-seo.routes.robots_path` and `nvl-seo.routes.sitemap_scopes` keys, left over from the retired package routes; generation never read them. Sitemap index generation and the doctor no longer read the retired `routes.enabled` and `management.enabled` flags, so an unregistered stored owner type is always a doctor warning.

<!-- NVL GENERATED CHANGES START -->
### Changed

- Waves 1-3 correctness, security, curl reuse, and skill fixes across 15 packages
<!-- NVL GENERATED CHANGES END -->

## [7.4.0] - 2026-11-17

### Fixed

- Integer owner lookups by alias validate the original identifier as a signed integer, so a value such as `0-1` is not found before querying instead of passing as `-1` and raising a PostgreSQL invalid-text error. Leading zeros after a minus sign are now accepted as PostgreSQL reads them, so `-05` resolves the owner with key -5.
- Integer owner lookups by alias also respect the owner key column's width on PostgreSQL, so a key such as `2147483648` for an `increments()` owner is not found instead of raising a numeric-range error.
- Redirect `expiresAt` values with a UTC offset keep their instant, so `2026-12-01T00:00:00-05:00` no longer expires five hours early.
- Redirects expire at their instant inside a daylight-saving overlap: `expires_at` is stored and compared as UTC with an explicit offset instead of an ambiguous application-timezone wall clock, which let an expired redirect resolve again during the repeated hour and, on PostgreSQL, depended on the session timezone. See UPGRADING.
- `SeoRedirects::resolve()`, `SeoReader::resolve()` for an owner, and `SeoProfiles::status()` authorize the normalized scope and redirect path they then read, so an equivalent spelling such as `' PRIVATE '` or `/secret/` can no longer pass a policy that denies `private` or `/secret` and still read the protected record. The `SeoProfiles::duplicate()` authorization context also carries the normalized target scope.
- Profile titles, descriptions, robots, keywords, authors, image references and alt text, Open Graph and Twitter copy reject NUL bytes and invalid UTF-8 with a validation error. PostgreSQL silently truncated such text at the NUL byte or failed with a raw SQLSTATE 22021 error.
- Redirect source paths, redirect targets and profile paths reject invalid UTF-8 instead of failing in PostgreSQL with SQLSTATE 22021; public resolution of such a path finds no redirect.
- Profile `maxSnippet` and `maxVideoPreview` reject values above 2147483647, which their integer columns cannot store.

<!-- NVL GENERATED CHANGES START -->
### Changed

- consumer-audit fixes across the suite, UTC timestamps, core/forms release ordering
<!-- NVL GENERATED CHANGES END -->

## [7.3.0] - 2026-11-17

### Fixed

- `SeoReader::resolve()` given a profile now rejects a `$scope` that differs from the profile's stored scope, resolves the profile's canonical owner, authorizes the `Resolve` decision with that owner and the profile, and returns defaults for an archived profile. Hidden, deleted or unregistered owners no longer resolve through their profile.
- `SeoProfiles::sync()` and `SeoRedirects::sync()` compare an accepted string `expected_revision` such as `'1'` as an integer, so stale writes no longer overwrite newer revisions.
- Owner lookups by alias reject an identifier the owner key cannot hold (a malformed UUID or ULID, or a non-integer value or one beyond the 64-bit integer range for an integer key) as not found before querying, so PostgreSQL no longer raises an invalid-text error.
- A resumed `nvl:adopt seo apply` re-reads the committed legacy prefix and refuses the stored checkpoint, completed ones included, when a staged profile or translation behind it is missing or differs, or when legacy profiles behind it were deleted at the source, instead of continuing on top of it.

### Added

- PostgreSQL process-level race tests for initial profile creation, identical localized paths and opposing redirect edges.

<!-- NVL GENERATED CHANGES START -->
### Changed

- implement the Final spec audit for one release
<!-- NVL GENERATED CHANGES END -->

## [7.2.0] - 2026-11-16

### Added

- Adoption runs through nvl:adopt with reviewed, checkpointed batches and an explicit activate step. Committed batches survive a failure. Keep writers stopped until verify and activate pass. The `seo` adapter commits legacy profiles together with their translations and keeps the owner-alias, scope and route-collision checks; `SeoSchemaAdopter` keeps its existing behaviour.

<!-- NVL GENERATED CHANGES START -->
### Changed

- adoption flow, PostgreSQL proof, release health and 7.2 floors
<!-- NVL GENERATED CHANGES END -->

## [7.1.0] - 2026-11-16

### Highlights

- Adopt legacy SEO records and configure robots directives, title placement, keywords, and author per locale.

<!-- NVL GENERATED CHANGES START -->
### Changed

- close NVL consumer adoption and portability gaps
- Merge pull request #21 from nicolasvlachos/codex/consumer-postgresql-validation
<!-- NVL GENERATED CHANGES END -->

## [7.0.5] - 2026-11-13

### Fixed

- Generate sitemaps without shared cache or artifact publication while a resolved database connection has an active transaction, keeping rolled-back profile and registered-source URLs out of later public responses.

<!-- NVL GENERATED CHANGES START -->
### Changed

- close package transaction, event and query parity gaps
<!-- NVL GENERATED CHANGES END -->

## [7.0.4] - 2026-11-13

### Fixed

- Isolate concurrent SEO profile and redirect writes in PostgreSQL-safe savepoints and harden `SeoDoctor` schema and index inspection.

<!-- NVL GENERATED CHANGES START -->
### Changed

- harden package runtime safety, PostgreSQL portability and test performance
<!-- NVL GENERATED CHANGES END -->

## [7.0.3] - 2026-11-11

### Fixed

- `nvl:seo:sitemap:warm --origin=…` reports a clear error when SEO declares no owned resources (including when `nvl/ownership` is not installed) instead of failing while resolving the public owner site runner.
- `SeoRedirects::resolve` and `SeoRouteResolver::resolve` return no match for an incoming path that can never be stored (encoded space or separator, dot segment, malformed escape, query string) instead of throwing.
- Unowned installations verify registered SEO hosts once per owner set and resource graph instead of re-normalising every host on each ownership check.
- Configured profile and redirect model capabilities are validated on first use of the model registry instead of on every boot.
- A malformed profile or redirect identifier is treated as not found on every database driver.
- Scopes, structured-data types and identifiers, sitemap priorities and hreflang codes ending in a line break are rejected.

<!-- NVL GENERATED CHANGES START -->
### Changed

- harden owner reads and review handling
<!-- NVL GENERATED CHANGES END -->

## [7.0.2] - 2026-11-10

### Changed

- Remove the obsolete Spatie Laravel Data development dependency. SEO test adapters now use native validation and sparse mutation arrays with explicit null and revision handling.

<!-- NVL GENERATED CHANGES START -->
### Changed

- retire Spatie Data test dependency
<!-- NVL GENERATED CHANGES END -->

## [7.0.1] - 2026-11-09

### Changed

- Refresh the inherited Ownership deletion API reference for ordinary models and native pivots.

<!-- NVL GENERATED CHANGES START -->
### Changed

- refresh inherited ownership deletion contracts
<!-- NVL GENERATED CHANGES END -->

## [7.0.0] - 2026-11-03

- Adopt the reviewed NVL 7 family for PHP 8.4+ and Laravel 13, with compatible required and optional NVL peers. Review the package upgrade guide before deployment.

### Changed

- Align NVL peers and consumer contracts on the coordinated 7.x line. Review [UPGRADING.md](UPGRADING.md) for adoption and application-owned integration requirements.

## [6.1.0] - 2026-10-23

<!-- NVL GENERATED CHANGES START -->
### Changed

- expose safe host APIs and harden package boundaries
<!-- NVL GENERATED CHANGES END -->

## [6.0.1] - 2026-10-21

### Changed

- Share queue capture and native backfill. Delegate legacy model stamping through the compatibility boundary while preserving canonical redirect hashing and subject ownership.
- Require optional Ownership >=6.0.1 when installed so new shared backfill callers cannot resolve an older runtime. Require Core >=6.0.1 for the shared model, queue or compatibility implementation.

## [6.0.0] - 2026-10-20

### Changed

- Use verified public owner-site admission for owned profiles, redirects, sitemap and social-image work. Preserve canonical origin, scope, locale, cache and artifact identity.
- Align required/development NVL peers on `^6.0`, optional peer conflicts on major 6, and `dev-main` on `6.x-dev`. Review [UPGRADING.md](UPGRADING.md) before rollout.

## [5.0.1] - 2026-10-08

### Changed

- Correct published-family verification and adoption guidance for local Dagger CI; runtime contracts are unchanged.


## [5.0.0] - 2026-10-08

### Changed

- Image and sitemap artifact defaults now use bindIf. Public source/authorization APIs and native transient extension lifetimes are retained; redirect pruning remains internal. Document contract substitution and truthful host fixtures in Testing your app.
- Classify the supported consumer PHP surface with explicit source annotations and restrict package model handles to declared identity and in-memory read fields; preserve existing workflow behavior and concrete signatures.
- Isolate owned cache and lock keys under `nvl:seo:`; preserve generic host entries and explicit store choices.

- Adopt lockstep major 5 with required and development NVL peer floors of `^5.0`.
- Use Laravel owner identity and the nvlSeo Blade directive without claiming host global names.
- Review [UPGRADING.md](UPGRADING.md) before adopting the new names and infrastructure boundaries.

## [2.2.1] - 2026-09-26

### Documentation

- Clarify public support, contribution, and private security reporting paths.

## [2.2.0] - 2026-09-25

### Changed

- Prepare `nvl/seo` for independent Composer and Git publication; require `nvl/core` for shared Support and Data services.

## [2.1.1] - 2026-09-23

### Changed

- Replace management and sitemap Form Requests with Data contracts while
  retaining strict unknown-field rejection, owner identifiers, optimistic
  revision validation, public sitemap scope allowlisting, and response shapes.

## [2.0.1] - 2026-09-22

### Changed

- Added opt-in tenant ownership for profiles, translations, redirects, graph
  locks, sitemap artifacts, and cache versions with bounded adoption.
- Bound SEO scope and absolute URL identity to the verified public site and
  captured connection/tenant/site/origin/version facts before invalidation.
- Required fresh tenant-safe sitemap source classes and canonical owner reloads
  before metadata, image, or provider work.

### Fixed

- Support exclusive owner-package sitemap eligibility while retaining shared
  canonical and hreflang projection.
- Reject redirect cycles across localized and neutral fallback, including
  fallback exposed by updates, under a transaction-held database graph mutex.
  The new redirect-lock migration is required before redirect writes.

## [2.0.0] - 2026-08-29

### Changed

- Changed SEO profile detail and management-list reads from Eloquent models to
  presenter-backed `SeoProfileData` while preserving paginator metadata,
  translations, owner aliases, and mutation identity contracts.
- Established SEO Actions and owner projections as the 2.0 consumer boundary;
  direct consumer SEO-model queries now fail Suite audit.

## [1.0.7] - 2026-08-22

### Changed

- Aligned the documented runtime requirement with the PHP 8.4+ package
  baseline.

## [1.0.5] - 2026-08-12

### Changed

- Released unchanged under the suite's shared version.

## [1.0.2] - 2026-08-12

- Exclude test and static-analysis infrastructure from production release archives.
- Expand consumer, management API, diagnostics, structured-data, and failure-boundary coverage to enforce the package CI thresholds.

- Preserved non-default scopes across sitemap index/chunk routes behind an
  explicit public scope allowlist.
- Added one-shot sitemap artifact self-healing and non-throwing, reported
  after-commit cache invalidation so durable profile writes and events remain
  truthful during cache outages.
- Excluded valid external canonicals from the built-in site sitemap while
  retaining strict custom-source location enforcement.
- Hardened redirect loop detection across queries, fragments, and same-site
  absolute hops, and preserved omitted redirect metadata on updates.
- Accepted integer management owner identifiers, tightened sitemap priority
  lexical validation, and made runtime-only owner aliases advisory in doctor
  output until management is enabled.
- Canonicalized unreserved path percent encoding, rejected malformed or nested
  encoded separators, required non-empty sitemap registry keys, and enforced
  importer-requested page bounds.
- Rejected enabled management routes without middleware and invalid doctor
  output formats instead of silently accepting unsafe configuration.
- Rejected unknown management and localized mutation fields instead of
  silently discarding misspelled input.

## [1.0.0] - 2026-08-08

- Added localized SEO profiles, owner and route resolution, canonical and hreflang output.
- Added Open Graph, Twitter cards, bounded JSON-LD, robots, sitemap indexes, and cache invalidation.
- Added authorized management Actions, revisions, conflict detection, redirects, and neutral paginated import.
- Added central `seo.profiles` Translatable registration.
- Added resource-aware structured-data providers, stable graph identities,
  deterministic composition, persisted-node precedence, and bounded validation.
- Added stable owner aliases, complete authorization context, independent
  public/management routes, mandatory API revisions, stable domain-error
  envelopes, and bounded pagination.
- Added transport-independent mutation validation, strict canonical/path/redirect
  URL semantics, database constraint mapping, and fail-loud migrations.
- Added localized-first redirect fallback, retention pruning, expiry-aware chain
  handling, and portable query indexes.
- Added byte-bounded filesystem sitemap artifacts, atomic cache locks,
  manifest-last publication, versioned invalidation, origin/path-scope checks,
  site-isolated namespaces, ETags, and warm/clear commands.
- Added strict bounded robots generation, configurable social defaults,
  repeated typed Open Graph alternate locales, and expanded doctor checks for
  schema, indexes, bindings, routes, authorization, artifact storage, and cache
  capabilities.
- Marked centralized SEO translation mutation as `DomainActionOnly` so package
  lifecycle invariants cannot be bypassed.
