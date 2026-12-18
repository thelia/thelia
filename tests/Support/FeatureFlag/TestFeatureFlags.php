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

namespace Thelia\Tests\Support\FeatureFlag;

use Thelia\Domain\FeatureFlag\FeatureFlag;
use Thelia\Domain\FeatureFlag\FeatureFlagProviderInterface;

/**
 * Two flags of the test environment only (tests/Support/config/services.php), one of each
 * kind, for the suites that need a flag the core does not declare: the core may declare none.
 */
final readonly class TestFeatureFlags implements FeatureFlagProviderInterface
{
    public const string MERCHANT_FLAG = 'test_merchant_flag';

    public const string TECHNICAL_FLAG = 'test_technical_flag';

    public function featureFlags(): iterable
    {
        yield new FeatureFlag(
            key: self::MERCHANT_FLAG,
            description: 'A flag of the test suites the merchant may switch.',
            introducedIn: '3.5',
            removedIn: '99.0',
            editableByMerchant: true,
        );

        yield new FeatureFlag(
            key: self::TECHNICAL_FLAG,
            description: 'A flag of the test suites only an environment variable switches.',
            introducedIn: '3.5',
            removedIn: '99.0',
        );
    }
}
