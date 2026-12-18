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

final class FeatureFlagNotEditableException extends \DomainException
{
    public function __construct(public readonly string $key, public readonly string $environmentVariable)
    {
        parent::__construct(\sprintf('The feature flag "%s" is technical: only the environment variable %s switches it.', $key, $environmentVariable));
    }
}
