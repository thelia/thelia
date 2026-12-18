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

namespace Thelia\Tests\Unit\Domain\FeatureFlag;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Propel\Runtime\Propel;
use Propel\Runtime\ServiceContainer\StandardServiceContainer;
use Thelia\Domain\FeatureFlag\Exception\FeatureFlagNotEditableException;
use Thelia\Domain\FeatureFlag\Exception\UnknownFeatureFlagException;
use Thelia\Domain\FeatureFlag\FeatureFlag;
use Thelia\Domain\FeatureFlag\FeatureFlagProviderInterface;
use Thelia\Domain\FeatureFlag\FeatureFlagRegistry;
use Thelia\Domain\FeatureFlag\FeatureFlags;
use Thelia\Domain\FeatureFlag\FeatureFlagSource;
use Thelia\Model\ConfigQuery;

/**
 * The value of a flag: environment variable, then store setting for a flag the merchant
 * may switch, then default. The store settings are handed over as the snapshot ConfigQuery
 * reads, the way the configuration cache hands them over on each request.
 */
final class FeatureFlagsTest extends TestCase
{
    private const string MERCHANT_FLAG = 'unit_merchant_flag';
    private const string MERCHANT_FLAG_ON_BY_DEFAULT = 'unit_merchant_flag_on';
    private const string TECHNICAL_FLAG = 'unit_technical_flag';

    private const array ENVIRONMENT_VARIABLES = [
        'FEATURE_FLAG_UNIT_MERCHANT_FLAG',
        'FEATURE_FLAG_UNIT_MERCHANT_FLAG_ON',
        'FEATURE_FLAG_UNIT_TECHNICAL_FLAG',
    ];

    private FeatureFlags $featureFlags;

    protected function setUp(): void
    {
        $this->clearEnvironment();
        ConfigQuery::initCache([]);

        $this->featureFlags = new FeatureFlags(new FeatureFlagRegistry([self::provider(
            new FeatureFlag(self::MERCHANT_FLAG, 'A flag the merchant switches.', '3.5', '3.7', editableByMerchant: true),
            new FeatureFlag(self::MERCHANT_FLAG_ON_BY_DEFAULT, 'A flag on by default.', '3.5', '3.7', defaultValue: true, editableByMerchant: true),
            new FeatureFlag(self::TECHNICAL_FLAG, 'A flag only the environment switches.', '3.5', '3.7'),
        )]));
    }

    protected function tearDown(): void
    {
        $this->clearEnvironment();
        ConfigQuery::resetCache();
    }

    public function testWithNoSourceTheFlagReadsAsItsDefault(): void
    {
        self::assertFalse($this->featureFlags->isEnabled(self::MERCHANT_FLAG));
        self::assertTrue($this->featureFlags->isEnabled(self::MERCHANT_FLAG_ON_BY_DEFAULT));
        self::assertSame(FeatureFlagSource::DEFAULT, $this->featureFlags->stateOf(self::MERCHANT_FLAG)->source);
    }

    public function testTheStoreSettingAloneDecides(): void
    {
        ConfigQuery::initCache(['feature_flag.'.self::MERCHANT_FLAG => '1']);

        $state = $this->featureFlags->stateOf(self::MERCHANT_FLAG);

        self::assertTrue($state->enabled);
        self::assertSame(FeatureFlagSource::STORE_SETTING, $state->source);
    }

    public function testTheEnvironmentVariableAloneDecides(): void
    {
        $_ENV['FEATURE_FLAG_UNIT_MERCHANT_FLAG'] = '1';

        $state = $this->featureFlags->stateOf(self::MERCHANT_FLAG);

        self::assertTrue($state->enabled);
        self::assertSame(FeatureFlagSource::ENVIRONMENT, $state->source);
    }

    public function testTheEnvironmentVariableWinsOverTheStoreSetting(): void
    {
        ConfigQuery::initCache(['feature_flag.'.self::MERCHANT_FLAG => '1']);
        $_ENV['FEATURE_FLAG_UNIT_MERCHANT_FLAG'] = '0';

        $state = $this->featureFlags->stateOf(self::MERCHANT_FLAG);

        self::assertFalse($state->enabled);
        self::assertSame(FeatureFlagSource::ENVIRONMENT, $state->source);
    }

    public function testAVariableSetOnTheServerIsReadToo(): void
    {
        // A variable set by the host, not by a .env file, never reaches $_ENV.
        $_SERVER['FEATURE_FLAG_UNIT_TECHNICAL_FLAG'] = 'true';

        self::assertTrue($this->featureFlags->isEnabled(self::TECHNICAL_FLAG));
    }

    public function testAFlagSwitchedOffStaysOffWhateverItsDefault(): void
    {
        ConfigQuery::initCache(['feature_flag.'.self::MERCHANT_FLAG_ON_BY_DEFAULT => '0']);

        $state = $this->featureFlags->stateOf(self::MERCHANT_FLAG_ON_BY_DEFAULT);

        self::assertFalse($state->enabled, 'A stored "0" is a value, not a missing setting.');
        self::assertSame(FeatureFlagSource::STORE_SETTING, $state->source);
    }

    public function testAVariableSwitchedOffStaysOffWhateverTheStoreSetting(): void
    {
        ConfigQuery::initCache(['feature_flag.'.self::MERCHANT_FLAG_ON_BY_DEFAULT => '1']);
        $_ENV['FEATURE_FLAG_UNIT_MERCHANT_FLAG_ON'] = '0';

        self::assertFalse($this->featureFlags->isEnabled(self::MERCHANT_FLAG_ON_BY_DEFAULT));
    }

    #[DataProvider('unreadableValues')]
    public function testAnEmptyOrUnreadableValueLeavesTheDecisionToTheNextSource(string $value): void
    {
        ConfigQuery::initCache(['feature_flag.'.self::MERCHANT_FLAG_ON_BY_DEFAULT => $value]);

        $state = $this->featureFlags->stateOf(self::MERCHANT_FLAG_ON_BY_DEFAULT);

        self::assertTrue($state->enabled);
        self::assertSame(FeatureFlagSource::DEFAULT, $state->source);
    }

    #[DataProvider('unreadableValues')]
    public function testAnEmptyOrUnreadableVariableLeavesTheDecisionToTheStoreSetting(string $value): void
    {
        ConfigQuery::initCache(['feature_flag.'.self::MERCHANT_FLAG => '1']);
        $_ENV['FEATURE_FLAG_UNIT_MERCHANT_FLAG'] = $value;

        $state = $this->featureFlags->stateOf(self::MERCHANT_FLAG);

        self::assertTrue($state->enabled);
        self::assertSame(FeatureFlagSource::STORE_SETTING, $state->source);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unreadableValues(): iterable
    {
        yield 'empty' => [''];
        yield 'blank' => ['  '];
        yield 'neither yes nor no' => ['maybe'];
        yield 'a number other than 0 and 1' => ['2'];
    }

    #[DataProvider('readableValues')]
    public function testYesAndNoAreReadInTheirUsualSpellings(string $value, bool $expected): void
    {
        $_ENV['FEATURE_FLAG_UNIT_TECHNICAL_FLAG'] = $value;

        self::assertSame($expected, $this->featureFlags->isEnabled(self::TECHNICAL_FLAG));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function readableValues(): iterable
    {
        foreach (['1', 'true', 'TRUE', 'on', 'yes', ' 1 '] as $value) {
            yield "\"$value\"" => [$value, true];
        }

        foreach (['0', 'false', 'False', 'off', 'no'] as $value) {
            yield "\"$value\"" => [$value, false];
        }
    }

    public function testATechnicalFlagIgnoresTheStoreSetting(): void
    {
        // Written by hand, through the system variables or the admin API: it must not open
        // a feature whose security is not finished.
        ConfigQuery::initCache(['feature_flag.'.self::TECHNICAL_FLAG => '1']);

        $state = $this->featureFlags->stateOf(self::TECHNICAL_FLAG);

        self::assertFalse($state->enabled);
        self::assertSame(FeatureFlagSource::DEFAULT, $state->source);
        self::assertFalse($state->isSwitchableFromTheStore());
    }

    public function testATechnicalFlagCannotBeSwitchedFromTheStore(): void
    {
        $this->expectException(FeatureFlagNotEditableException::class);
        $this->expectExceptionMessage('FEATURE_FLAG_UNIT_TECHNICAL_FLAG');

        $this->featureFlags->set(self::TECHNICAL_FLAG, true);
    }

    public function testAFlagDecidedByTheEnvironmentIsNotSwitchableFromTheStore(): void
    {
        self::assertTrue($this->featureFlags->stateOf(self::MERCHANT_FLAG)->isSwitchableFromTheStore());

        $_ENV['FEATURE_FLAG_UNIT_MERCHANT_FLAG'] = '1';

        self::assertFalse($this->featureFlags->stateOf(self::MERCHANT_FLAG)->isSwitchableFromTheStore());
    }

    public function testAnUndeclaredFlagFailsLoudly(): void
    {
        $this->expectException(UnknownFeatureFlagException::class);
        $this->expectExceptionMessage('"unit_mistyped_flag" is not declared');

        $this->featureFlags->isEnabled('unit_mistyped_flag');
    }

    public function testAnUndeclaredFlagCannotBeSwitched(): void
    {
        $this->expectException(UnknownFeatureFlagException::class);

        $this->featureFlags->set('unit_mistyped_flag', true);
    }

    public function testWithoutADatabaseTheFlagReadsAsItsDefault(): void
    {
        // Nothing warmed the configuration, and no connection can be opened: the kernel
        // is booting, or the shop is being installed.
        ConfigQuery::resetCache();
        $serviceContainer = Propel::getServiceContainer();
        Propel::setServiceContainer(new StandardServiceContainer());

        try {
            self::assertTrue($this->featureFlags->isEnabled(self::MERCHANT_FLAG_ON_BY_DEFAULT));
            self::assertFalse($this->featureFlags->isEnabled(self::MERCHANT_FLAG));
        } finally {
            Propel::setServiceContainer($serviceContainer);
        }
    }

    public function testEveryDeclaredFlagIsListedInKeyOrder(): void
    {
        self::assertSame(
            [self::MERCHANT_FLAG, self::MERCHANT_FLAG_ON_BY_DEFAULT, self::TECHNICAL_FLAG],
            array_map(static fn ($state): string => $state->flag->key, $this->featureFlags->states()),
        );
    }

    private static function provider(FeatureFlag ...$flags): FeatureFlagProviderInterface
    {
        return new readonly class(array_values($flags)) implements FeatureFlagProviderInterface {
            /**
             * @param list<FeatureFlag> $flags
             */
            public function __construct(private array $flags)
            {
            }

            public function featureFlags(): iterable
            {
                return $this->flags;
            }
        };
    }

    private function clearEnvironment(): void
    {
        foreach (self::ENVIRONMENT_VARIABLES as $name) {
            unset($_ENV[$name], $_SERVER[$name]);
            putenv($name);
        }
    }
}
