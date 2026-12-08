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

namespace Thelia\Tests\Unit\Core\DependencyInjection;

use ApiPlatform\Symfony\Bundle\DependencyInjection\ApiPlatformExtension;
use ApiPlatform\Symfony\Bundle\DependencyInjection\Configuration;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\PhpFileLoader;
use Thelia\Core\DependencyInjection\ApiPlatformDefaults;

/**
 * A shop gets the API Platform settings the core needs without writing them,
 * and what it writes still has the last word, one key at a time.
 */
final class ApiPlatformDefaultsTest extends TestCase
{
    #[Test]
    public function aShopThatWritesNothingGetsTheSettingsOfTheCore(): void
    {
        $configuration = $this->apiPlatformConfigurationOf();

        self::assertSame(['json', 'jsonld', 'html'], array_keys($configuration['formats']));
        self::assertTrue($configuration['use_symfony_listeners']);
        self::assertSame(['Content-Type', 'Authorization', 'Origin'], $configuration['defaults']['cache_headers']['vary']);
        self::assertSame([
            'standard_put' => true,
            'rfc_7807_compliant_errors' => true,
            'deduplicate_resource_short_names' => true,
        ], $configuration['defaults']['extra_properties']);
    }

    #[Test]
    public function aShopTurningOneExtraPropertyOffKeepsTheOthers(): void
    {
        $configuration = $this->apiPlatformConfigurationOf([
            'defaults' => ['extra_properties' => ['standard_put' => false]],
        ]);

        self::assertSame([
            'standard_put' => false,
            'rfc_7807_compliant_errors' => true,
            'deduplicate_resource_short_names' => true,
        ], $configuration['defaults']['extra_properties']);
    }

    #[Test]
    public function aShopWritingTheCamelCaseNameIsReadToo(): void
    {
        $configuration = $this->apiPlatformConfigurationOf([
            'defaults' => ['extraProperties' => ['rfc_7807_compliant_errors' => false]],
        ]);

        self::assertFalse($configuration['defaults']['extra_properties']['rfc_7807_compliant_errors']);
        self::assertTrue($configuration['defaults']['extra_properties']['deduplicate_resource_short_names']);
    }

    #[Test]
    public function theLaterFileOfTheShopWinsOverTheEarlierOne(): void
    {
        $configuration = $this->apiPlatformConfigurationOf(
            ['defaults' => ['extra_properties' => ['standard_put' => false]]],
            ['defaults' => ['extra_properties' => ['standard_put' => true, 'custom' => 'kept']]],
        );

        self::assertTrue($configuration['defaults']['extra_properties']['standard_put']);
        self::assertSame('kept', $configuration['defaults']['extra_properties']['custom']);
        self::assertTrue($configuration['defaults']['extra_properties']['deduplicate_resource_short_names']);
    }

    #[Test]
    public function aShopReplacingTheVaryHeadersGetsItsOwnList(): void
    {
        $configuration = $this->apiPlatformConfigurationOf([
            'defaults' => ['cache_headers' => ['vary' => ['Accept']]],
        ]);

        self::assertSame(['Accept'], $configuration['defaults']['cache_headers']['vary']);
    }

    #[Test]
    public function aShopAddingAFormatKeepsTheFormatsOfTheCore(): void
    {
        $configuration = $this->apiPlatformConfigurationOf([
            'formats' => ['csv' => ['text/csv']],
            'use_symfony_listeners' => false,
        ]);

        self::assertSame(['json', 'jsonld', 'html', 'csv'], array_keys($configuration['formats']));
        self::assertFalse($configuration['use_symfony_listeners']);
    }

    #[Test]
    public function aShopListingItsDocumentationFormatsGetsOnlyThose(): void
    {
        $configuration = $this->apiPlatformConfigurationOf([
            'docs_formats' => ['jsonld' => ['application/ld+json']],
        ]);

        self::assertSame(['jsonld'], array_keys($configuration['docs_formats']));
    }

    /**
     * @param array<string, mixed> ...$applicationConfigurations what the files of config/packages hold, in order
     *
     * @return array<string, mixed>
     */
    private function apiPlatformConfigurationOf(array ...$applicationConfigurations): array
    {
        $container = new ContainerBuilder();
        $container->registerExtension(new ApiPlatformExtension());

        foreach ($applicationConfigurations as $applicationConfiguration) {
            $container->loadFromExtension('api_platform', $applicationConfiguration);
        }

        // The settings of the core, prepended as the kernel does after the project's files.
        (new PhpFileLoader($container, new FileLocator(\dirname(__DIR__, 4).'/core/lib/Thelia/Config/Resources/packages')))
            ->load('api_platform.php');

        ApiPlatformDefaults::mergeFreeFormDefaults($container);

        return (new Processor())->processConfiguration(
            new Configuration(),
            $container->getExtensionConfig('api_platform'),
        );
    }
}
