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

namespace Thelia\Domain\FeatureFlag;

use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Thelia\Domain\FeatureFlag\Exception\UnknownFeatureFlagException;

/**
 * Every feature flag declared by the core and the active modules. A flag nobody declared
 * cannot be read: a key made up on the spot, or mistyped, fails loudly instead of reading
 * as switched off.
 */
final class FeatureFlagRegistry
{
    /** @var array<string, FeatureFlag>|null */
    private ?array $flags = null;

    /**
     * @param iterable<FeatureFlagProviderInterface> $providers
     */
    public function __construct(
        #[AutowireIterator(FeatureFlagProviderInterface::TAG)]
        private readonly iterable $providers,
    ) {
    }

    /**
     * @throws UnknownFeatureFlagException
     */
    public function get(string $key): FeatureFlag
    {
        return $this->all()[$key] ?? throw new UnknownFeatureFlagException($key);
    }

    public function has(string $key): bool
    {
        return isset($this->all()[$key]);
    }

    /**
     * @return array<string, FeatureFlag> by key, in key order
     */
    public function all(): array
    {
        if (null !== $this->flags) {
            return $this->flags;
        }

        $flags = [];

        foreach ($this->providers as $provider) {
            foreach ($provider->featureFlags() as $flag) {
                if (isset($flags[$flag->key])) {
                    throw new \LogicException(\sprintf('The feature flag "%s" is declared twice, the second time by %s.', $flag->key, $provider::class));
                }

                $flags[$flag->key] = $flag;
            }
        }

        ksort($flags);

        return $this->flags = $flags;
    }
}
