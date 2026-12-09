<?php

declare(strict_types=1);

namespace Nvl\Seo\Support;

use Nvl\Seo\Exceptions\InvalidSeoMutationException;

/**
 * Normalizes a stable site/storefront SEO identity.
 */
final class SeoScope
{
    public static function normalize(?string $scope = null): string
    {
        $configuredScope = config('nvl-seo.site.scope');
        $scope ??= is_string($configuredScope)
            ? $configuredScope
            : 'default';
        $scope = mb_strtolower(trim($scope));

        if (
            $scope === ''
            || mb_strlen($scope) > 100
            || preg_match('/^[a-z0-9][a-z0-9._-]*$/D', $scope) !== 1
        ) {
            throw InvalidSeoMutationException::forField(
                'scope',
                'An SEO scope must contain 1–100 lowercase letters, numbers, dots, underscores, or hyphens.',
            );
        }

        return $scope;
    }
}
