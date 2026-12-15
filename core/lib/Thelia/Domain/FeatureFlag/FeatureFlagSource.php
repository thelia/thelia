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
 * Where the value of a feature flag comes from, highest priority first.
 */
enum FeatureFlagSource: string
{
    case ENVIRONMENT = 'environment';
    case STORE_SETTING = 'store_setting';
    case DEFAULT = 'default';
}
