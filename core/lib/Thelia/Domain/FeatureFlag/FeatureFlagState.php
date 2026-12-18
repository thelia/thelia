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

final readonly class FeatureFlagState
{
    public function __construct(
        public FeatureFlag $flag,
        public bool $enabled,
        public FeatureFlagSource $source,
    ) {
    }

    /**
     * Whether a store setting written now would change the value: never for a technical
     * flag, and not while an environment variable decides.
     */
    public function isSwitchableFromTheStore(): bool
    {
        return $this->flag->editableByMerchant && FeatureFlagSource::ENVIRONMENT !== $this->source;
    }
}
