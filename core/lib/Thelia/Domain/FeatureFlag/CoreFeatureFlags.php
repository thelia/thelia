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

/**
 * The one place the core lists its feature flags. A flag is added here with the feature
 * it guards, and removed, with the branch of code it guarded, in the version it announces:
 * FeatureFlagRegistryTest::testNoFlagOfTheCoreIsKeptPastItsRemovalVersion fails once the
 * core reaches that version.
 *
 * Example:
 *
 *     yield new FeatureFlag(
 *         key: 'new_checkout',
 *         description: 'Serve the new checkout.',
 *         introducedIn: '3.6',
 *         removedIn: '3.8',
 *         editableByMerchant: true,
 *     );
 */
final readonly class CoreFeatureFlags implements FeatureFlagProviderInterface
{
    public function featureFlags(): iterable
    {
        return [];
    }
}
