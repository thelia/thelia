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

namespace Thelia\Domain\FeatureFlag\Exception;

use Thelia\Domain\FeatureFlag\FeatureFlagProviderInterface;

final class UnknownFeatureFlagException extends \InvalidArgumentException
{
    public function __construct(public readonly string $key)
    {
        parent::__construct(\sprintf('The feature flag "%s" is not declared. Declare it in a %s before reading it.', $key, FeatureFlagProviderInterface::class));
    }
}
