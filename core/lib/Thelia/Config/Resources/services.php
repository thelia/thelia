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

namespace Symfony\Component\DependencyInjection\Loader\Configurator;

use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpFoundation\Session\Storage\SessionStorageFactoryInterface;
use Symfony\Component\VarExporter\Exception\ClassNotFoundException;
use Thelia\Core\Cache\ConfigCacheService;
use Thelia\Core\HttpFoundation\Request;
use Thelia\Core\HttpFoundation\Session\SessionFactory;
use Thelia\Core\HttpFoundation\Session\SessionStorageFactory;
use Thelia\Domain\Catalog\Stock\CallerTransaction;
use Thelia\Domain\Catalog\Stock\CallerTransactionInterface;
use Thelia\Domain\Catalog\Stock\DatabaseReservedQuantity;
use Thelia\Domain\Catalog\Stock\ReservedQuantityProvider;
use Thelia\Domain\OrderReturn\Service\OrderReturnRefGeneratorInterface;
use Thelia\Domain\OrderReturn\Service\SequenceOrderReturnRefGenerator;
use Thelia\Domain\Purchasing\Forecast\ConfiguredSalesForecast;
use Thelia\Domain\Purchasing\Forecast\SalesForecastInterface;
use Thelia\Log\Tlog;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Module;
use Thelia\Model\ModuleQuery;

return static function (ContainerConfigurator $configurator, ContainerBuilder $container): void {
    // Import service configurations. Everything the core declares for another
    // bundle is prepended, here and in packages/*.php: the kernel loads this file
    // a second time from buildContainer(), after the shop's own config/packages,
    // and a default must never win over the file the shop wrote.
    $configurator->import('packages/*');
    $configurator->import('parameters/*');
    $configurator->import('services/*');

    $serviceConfigurator = $configurator->services();

    $serviceConfigurator->defaults()
        ->autowire(false)
        ->autoconfigure(false)
        ->bind('$kernelCacheDir', '%kernel.cache_dir%')
        ->bind('$cacheDir', '%kernel.cache_dir%')
        ->bind('$kernelDebug', '%kernel.debug%')
        ->bind('$debugMode', '%kernel.debug%')
        ->bind('$debug', '%kernel.debug%')
        ->bind('$kernelEnvironment', '%kernel.environment%')
        ->bind('$environment', '%kernel.environment%')
        ->bind('$env', '%kernel.environment%')
        ->bind('$sessionSavePath', '%kernel.project_dir%/var/sessions/%kernel.environment%')
        ->bind('$theliaParserLoops', '%Thelia.parser.loops%')
        ->bind('$formDefinition', '%Thelia.parser.forms%')
        ->bind('$propelCollectionExtensions', tagged_iterator('thelia.api.propel.query_extension.collection', defaultPriorityMethod: 'getDefaultPriority'))
        ->bind('$propelItemExtensions', tagged_iterator('thelia.api.propel.query_extension.item'))
        ->bind('$apiResourceAddons', '%Thelia.api.resource.addons%')
        ->bind(Request::class, expr('service("request_stack").getMainRequest()'));

    // TheliaKernel loads this file twice: once from configureContainer(), then again from
    // buildContainer() through loadService(). The PSR-4 registration below redefines every
    // Thelia\ class, so the second pass overwrites the definitions the services/*.php files
    // declared in between and drops the public flag they set. The container then rejects
    // $container->get() on those services (see https://github.com/thelia/thelia/issues/3675).
    // Note which services are public before the registration and mark them public again after,
    // so a declared visibility survives whatever the load redefines.
    $publicServiceIds = [];

    foreach ($container->getDefinitions() as $serviceId => $definition) {
        if ($definition->isPublic()) {
            $publicServiceIds[] = $serviceId;
        }
    }

    $serviceConfigurator->load('Thelia\\', THELIA_LIB)
        ->exclude(
            [
                THELIA_LIB.'/Command/Skeleton/Module/I18n/*.php',
                THELIA_LIB.'/Config/**/*.php',
                // Implements an interface of an optional package: reflecting it without the package fails the
                // scan. security.php declares it, when the package is there.
                THELIA_LIB.'/Core/Security/Showcase/*.php',
            ],
        )
        ->autowire()
        ->autoconfigure();

    foreach ($publicServiceIds as $serviceId) {
        if ($container->hasDefinition($serviceId)) {
            $container->getDefinition($serviceId)->setPublic(true);
        }
    }

    $serviceConfigurator->set(SessionStorageFactory::class)
        ->args(['%kernel.project_dir%/var/sessions/%kernel.environment%', '%session.storage.options%'])
        ->autowire()
        ->autoconfigure();

    $serviceConfigurator->alias(SessionStorageFactoryInterface::class, SessionStorageFactory::class);
    $serviceConfigurator->alias('session.storage.factory', SessionStorageFactory::class);
    $serviceConfigurator->set(SessionFactory::class)
        ->autowire()
        ->autoconfigure();

    $serviceConfigurator->alias('session.factory', SessionFactory::class);

    // SMTP and module configuration require Propel (ConfigQuery / ModuleQuery).
    // During install or when the database is unavailable (test cold start, CI),
    // skip these sections gracefully and use defaults.
    $propelAvailable = false === \defined('THELIA_INSTALL_MODE')
        && '' !== \Propel\Runtime\Propel::getServiceContainer()->getDefaultDatasource();

    if (!isset($_SERVER['MAILER_DSN'])) {
        $dsn = 'smtp://localhost:25';

        if ($propelAvailable && ConfigQuery::isSmtpEnable()) {
            $dsn = 'smtp://';

            if (ConfigQuery::getSmtpUsername()) {
                $dsn .= urlencode((string) ConfigQuery::getSmtpUsername()).':'.urlencode((string) ConfigQuery::getSmtpPassword()).'@';
            }

            // Escape "%" added by urlencode
            $dsn = str_replace('%', '%%', $dsn);

            $dsn .= ConfigQuery::getSmtpHost().':'.ConfigQuery::getSmtpPort();
        }

        $configurator->extension('framework', [
            'mailer' => [
                'dsn' => addslashes($dsn),
            ],
        ], prepend: true);
    }

    if ($propelAvailable) {
        $apiResourcePaths = [
            THELIA_LIB.'/Api/Resource',
        ];
        $modules = ModuleQuery::getActivated();

        /** @var Module $module */
        foreach ($modules as $module) {
            try {
                if (!class_exists($module->getFullNamespace())) {
                    throw new ClassNotFoundException($module->getFullNamespace());
                }

                \call_user_func([$module->getFullNamespace(), 'configureContainer'], $configurator);
                \call_user_func([$module->getFullNamespace(), 'configureServices'], $serviceConfigurator);
                $apiModulePath = $module->getAbsoluteBaseDir().'/Api/Resource';

                if (is_dir($apiModulePath)) {
                    $apiResourcePaths[] = $apiModulePath;
                }
            } catch (\Throwable $e) {
                if ($_SERVER['APP_DEBUG']) {
                    throw $e;
                }

                Tlog::getInstance()->addError(
                    \sprintf('Failed to load module %s: %s', $module->getCode(), $e->getMessage()),
                    $e,
                );
            }
        }

        $configurator->extension('api_platform', ['mapping' => ['paths' => $apiResourcePaths]], prepend: true);
    }

    $serviceConfigurator->get(ConfigCacheService::class)
        ->public()
        ->arg('$cache', service('thelia.cache.config.adapter'));

    // What other carts keep reserved, as SellableStock subtracts it from what a cart may buy:
    // the lines they hold, read only when the shop reserves its stock. The alias is the one
    // place to point at another implementation (NoReservedQuantity holds nothing).
    $serviceConfigurator->alias(ReservedQuantityProvider::class, DatabaseReservedQuantity::class);

    $serviceConfigurator->alias(CallerTransactionInterface::class, CallerTransaction::class);

    // How the replenishment forecasts the sales of an item: the average of a recent period, or the
    // same period a year earlier, as the setting sales_forecast_mode says. Point the alias at
    // another implementation to forecast otherwise.
    $serviceConfigurator->alias(SalesForecastInterface::class, ConfiguredSalesForecast::class);

    // TheliaBundle::boot() reads this one out of the container to hand it to the
    // OrderReturn model, which nothing can inject into.
    $serviceConfigurator->alias(OrderReturnRefGeneratorInterface::class, SequenceOrderReturnRefGenerator::class)
        ->public();
};
