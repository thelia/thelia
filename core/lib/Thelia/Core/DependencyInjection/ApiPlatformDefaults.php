<?php

declare(strict_types=1);

/*
 * This file is part of the Thelia package.
 * http://www.thelia.net
 *
 * (c) OpenStudio <info@thelia.net>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Thelia\Core\DependencyInjection;

use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Keeps the API Platform defaults of the core when a project changes one key of them.
 *
 * The core prepends its API Platform settings (Config/Resources/packages/api_platform.php),
 * so the project's config/packages/api_platform.yaml has the last word. Under `defaults`,
 * API Platform reads `extra_properties` and `cache_headers` as free-form values: the last
 * file that sets one replaces it whole, and a project turning one extra property off would
 * drop the others the core needs. For these two, the keys of each file are laid over the
 * keys of the files before it, one level deep, and the result is appended after them all.
 */
final class ApiPlatformDefaults
{
    /** The free-form defaults merged key by key, under each name API Platform reads them by. */
    private const array MERGED_DEFAULTS = [
        'extra_properties' => ['extra_properties', 'extraProperties'],
        'cache_headers' => ['cache_headers', 'cacheHeaders'],
    ];

    public static function mergeFreeFormDefaults(ContainerBuilder $container): void
    {
        $merged = [];
        $setBy = [];

        foreach ($container->getExtensionConfig('api_platform') as $configuration) {
            $defaults = $configuration['defaults'] ?? null;

            if (!\is_array($defaults)) {
                continue;
            }

            foreach (self::MERGED_DEFAULTS as $key => $spellings) {
                foreach ($spellings as $spelling) {
                    if (!\array_key_exists($spelling, $defaults)) {
                        continue;
                    }

                    $value = $defaults[$spelling];
                    $current = $merged[$key] ?? null;

                    // A file that sets the whole value to something else than a map, null
                    // included, takes it over: nothing of the files before it is kept.
                    $merged[$key] = \is_array($current) && \is_array($value) ? array_replace($current, $value) : $value;
                    $setBy[$key] = ($setBy[$key] ?? 0) + 1;
                }
            }
        }

        // Set once, the value is already whole: only a value set twice or more lost something.
        $merged = array_intersect_key($merged, array_filter($setBy, static fn (int $count): bool => $count > 1));

        if ([] !== $merged) {
            $container->loadFromExtension('api_platform', ['defaults' => $merged]);
        }
    }
}
