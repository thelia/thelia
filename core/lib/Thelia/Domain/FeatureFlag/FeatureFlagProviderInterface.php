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

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Declares feature flags. The core declares its own in {@see CoreFeatureFlags}; a module
 * implements this interface in one class of its own, autoconfigured like any of its services.
 *
 * A module keeps switching its features on and off by being activated: a flag is for a
 * feature delivered over several versions before it becomes the normal behaviour.
 */
#[AutoconfigureTag(self::TAG)]
interface FeatureFlagProviderInterface
{
    public const string TAG = 'thelia.feature_flag_provider';

    /**
     * @return iterable<FeatureFlag>
     */
    public function featureFlags(): iterable;
}
