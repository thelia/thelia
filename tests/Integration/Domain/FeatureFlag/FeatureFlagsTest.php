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

namespace Thelia\Tests\Integration\Domain\FeatureFlag;

use Symfony\Component\HttpFoundation\RequestStack;
use Thelia\Core\Cache\ConfigCacheService;
use Thelia\Domain\FeatureFlag\Exception\UnknownFeatureFlagException;
use Thelia\Domain\FeatureFlag\FeatureFlagRegistry;
use Thelia\Domain\FeatureFlag\FeatureFlags;
use Thelia\Domain\FeatureFlag\FeatureFlagSource;
use Thelia\Model\ConfigQuery;
use Thelia\Test\IntegrationTestCase;
use Thelia\Test\Trait\RecordsSqlQueries;
use Thelia\Tests\Support\FeatureFlag\TestFeatureFlags;
use Twig\Environment;
use Twig\Error\RuntimeError;

/**
 * The flags as the shop reads them: declared through the container, stored with the other
 * store settings, read from the configuration snapshot, and switched without a restart.
 */
final class FeatureFlagsTest extends IntegrationTestCase
{
    use RecordsSqlQueries;

    private const string MERCHANT_FLAG_VARIABLE = 'FEATURE_FLAG_TEST_MERCHANT_FLAG';

    private const string TEMPLATE = '{% if feature_flag("test_merchant_flag") %}new feature{% else %}as before{% endif %}';

    protected function tearDown(): void
    {
        ConfigQuery::resetCache();

        parent::tearDown();
    }

    public function testAFlagDeclaredByAProviderOfTheContainerIsReadable(): void
    {
        $registry = $this->getService(FeatureFlagRegistry::class);

        self::assertTrue($registry->has(TestFeatureFlags::MERCHANT_FLAG));
        self::assertTrue($registry->has(TestFeatureFlags::TECHNICAL_FLAG));
        self::assertFalse($this->featureFlags()->isEnabled(TestFeatureFlags::MERCHANT_FLAG));
    }

    public function testTheSharedEntryOfTheShopIsDroppedWhenAFlagIsSwitched(): void
    {
        $shopCache = $this->getService(ConfigCacheService::class);
        $shopCache->initCacheConfigs();

        $this->featureFlags()->set(TestFeatureFlags::MERCHANT_FLAG, true);

        // A process that starts now builds its snapshot again rather than reading the old one.
        ConfigQuery::resetCache();
        $shopCache->initCacheConfigs();

        self::assertTrue($this->featureFlags()->isEnabled(TestFeatureFlags::MERCHANT_FLAG));
    }

    public function testAFlagSwitchedOffIsStoredAsOffAndKeptOutOfTheSystemVariables(): void
    {
        $this->featureFlags()->set(TestFeatureFlags::MERCHANT_FLAG, true);
        $this->featureFlags()->set(TestFeatureFlags::MERCHANT_FLAG, false);

        $config = ConfigQuery::create()->findOneByName('feature_flag.'.TestFeatureFlags::MERCHANT_FLAG);

        self::assertNotNull($config);
        self::assertSame('0', $config->getStoredValue());
        self::assertSame(1, (int) $config->getHidden(), 'A flag is switched from its own screen, not among the system variables.');
        self::assertSame(0, (int) $config->getSecured());

        $state = $this->featureFlags()->stateOf(TestFeatureFlags::MERCHANT_FLAG);
        self::assertFalse($state->enabled);
        self::assertSame(FeatureFlagSource::STORE_SETTING, $state->source);
    }

    public function testAnEmptyVariableLeavesTheDecisionToTheStoreSetting(): void
    {
        // A .env that lists the variable without a value, as a reminder that it exists.
        $_ENV[self::MERCHANT_FLAG_VARIABLE] = '';

        try {
            $this->featureFlags()->set(TestFeatureFlags::MERCHANT_FLAG, true);

            $state = $this->featureFlags()->stateOf(TestFeatureFlags::MERCHANT_FLAG);

            self::assertTrue($state->enabled);
            self::assertSame(FeatureFlagSource::STORE_SETTING, $state->source);
        } finally {
            unset($_ENV[self::MERCHANT_FLAG_VARIABLE]);
        }
    }

    public function testATechnicalFlagWrittenAmongTheStoreSettingsStaysOff(): void
    {
        // What a system variable created by hand, or the admin API, would write.
        ConfigQuery::write('feature_flag.'.TestFeatureFlags::TECHNICAL_FLAG, '1');

        self::assertFalse($this->featureFlags()->isEnabled(TestFeatureFlags::TECHNICAL_FLAG));
    }

    public function testReadingAFlagAgainCostsNoQuery(): void
    {
        $this->featureFlags()->set(TestFeatureFlags::MERCHANT_FLAG, true);
        ConfigQuery::resetCache();
        $featureFlags = $this->featureFlags();

        $statements = $this->recordSqlQueries(static function () use ($featureFlags): void {
            for ($read = 0; $read < 10; ++$read) {
                self::assertTrue($featureFlags->isEnabled(TestFeatureFlags::MERCHANT_FLAG));
                self::assertFalse($featureFlags->isEnabled(TestFeatureFlags::TECHNICAL_FLAG));
            }
        });

        self::assertSame(1, self::countSqlQueriesSelectingFrom($statements, 'config'), 'Only the first read loads the configuration.');

        $statements = $this->recordSqlQueries(static function () use ($featureFlags): void {
            $featureFlags->isEnabled(TestFeatureFlags::MERCHANT_FLAG);
        });

        self::assertSame([], $statements, 'Once loaded, a flag is read without a query.');
    }

    public function testAFlagIsReadTheSameWithoutARequest(): void
    {
        $this->featureFlags()->set(TestFeatureFlags::MERCHANT_FLAG, true);

        // A command or a worker: no request at all.
        $requestStack = $this->getService(RequestStack::class);
        $requests = [];

        while (null !== $request = $requestStack->pop()) {
            $requests[] = $request;
        }

        try {
            self::assertNull($requestStack->getCurrentRequest());
            self::assertTrue($this->featureFlags()->isEnabled(TestFeatureFlags::MERCHANT_FLAG));
        } finally {
            foreach (array_reverse($requests) as $request) {
                $requestStack->push($request);
            }
        }
    }

    public function testATemplateShowsAFeatureOnlyOnceItsFlagIsOn(): void
    {
        $twig = $this->getService(Environment::class);

        self::assertSame('as before', $twig->createTemplate(self::TEMPLATE)->render());

        $this->featureFlags()->set(TestFeatureFlags::MERCHANT_FLAG, true);

        self::assertSame('new feature', $twig->createTemplate(self::TEMPLATE)->render());
    }

    public function testATemplateReadingAnUndeclaredFlagFailsLoudly(): void
    {
        $twig = $this->getService(Environment::class);

        try {
            $twig->createTemplate('{% if feature_flag("test_mistyped_flag") %}on{% endif %}')->render();
            self::fail('An undeclared flag must not read as off.');
        } catch (RuntimeError $error) {
            self::assertInstanceOf(UnknownFeatureFlagException::class, $error->getPrevious());
        }
    }

    public function testAnUndeclaredFlagCannotBeReadFromTheContainer(): void
    {
        $this->expectException(UnknownFeatureFlagException::class);

        $this->featureFlags()->isEnabled('test_mistyped_flag');
    }

    private function featureFlags(): FeatureFlags
    {
        return $this->getService(FeatureFlags::class);
    }
}
