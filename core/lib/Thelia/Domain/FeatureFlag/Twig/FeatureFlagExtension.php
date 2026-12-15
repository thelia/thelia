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

namespace Thelia\Domain\FeatureFlag\Twig;

use Thelia\Domain\FeatureFlag\FeatureFlags;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * `{% if feature_flag('new_checkout') %}…{% endif %}` in any template, front office,
 * back office, e-mail or PDF. Read the flag once and keep the result rather than
 * calling the function inside a loop.
 */
final class FeatureFlagExtension extends AbstractExtension
{
    public function __construct(
        private readonly FeatureFlags $featureFlags,
    ) {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('feature_flag', $this->featureFlags->isEnabled(...)),
        ];
    }
}
