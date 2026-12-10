<?php

declare(strict_types=1);
use Nvl\Seo\Models\SeoProfile;
use Nvl\Seo\Models\SeoRedirect;

return [
    'models' => ['profile' => SeoProfile::class, 'redirect' => SeoRedirect::class],
    'connection' => null,
    'tables' => [],
    /*
    | Public paths where the host serves the generated sitemap artifacts. The
    | package registers no routes; these paths build sitemap index links, the
    | robots.txt Sitemap line and the sitemap path scope.
    */
    'routes' => ['sitemap_path' => 'sitemap.xml', 'sitemap_chunk_path' => 'sitemap-{chunk}.xml'],
    'authorization' => ['ability' => null],
    /*
    | Stable aliases used by management/import boundaries and owner-centric
    | native profile reads and mutations.
    */
    'owners' => [],
    'migrations' => ['enabled' => true],
    'redirects' => ['enabled' => true],
];
