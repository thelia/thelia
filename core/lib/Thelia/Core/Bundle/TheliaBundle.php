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

namespace Thelia\Core\Bundle;

use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpKernel\Bundle\Bundle;
use Symfony\Component\HttpKernel\DependencyInjection\ControllerArgumentValueResolverPass;
use Symfony\Component\HttpKernel\DependencyInjection\RegisterControllerArgumentLocatorsPass;
use Thelia\Core\Cache\ConfigCacheService;
use Thelia\Core\DependencyInjection\Compiler\CurrencyConverterProviderPass;
use Thelia\Core\DependencyInjection\Compiler\FallbackParserPass;
use Thelia\Core\DependencyInjection\Compiler\HandledMessageClassesPass;
use Thelia\Core\DependencyInjection\Compiler\LoopCompilerPass;
use Thelia\Core\DependencyInjection\Compiler\McpServerPass;
use Thelia\Core\DependencyInjection\Compiler\RegisterAiToolPass;
use Thelia\Core\DependencyInjection\Compiler\RegisterAiUsagePass;
use Thelia\Core\DependencyInjection\Compiler\RegisterApiResourceAddonPass;
use Thelia\Core\DependencyInjection\Compiler\RegisterArchiverPass;
use Thelia\Core\DependencyInjection\Compiler\RegisterCommandPass;
use Thelia\Core\DependencyInjection\Compiler\RegisterCouponConditionPass;
use Thelia\Core\DependencyInjection\Compiler\RegisterCouponPass;
use Thelia\Core\DependencyInjection\Compiler\RegisterFormExtensionPass;
use Thelia\Core\DependencyInjection\Compiler\RegisterFormPass;
use Thelia\Core\DependencyInjection\Compiler\RegisterHookListenersPass;
use Thelia\Core\DependencyInjection\Compiler\RegisterOrderApprovalRulePass;
use Thelia\Core\DependencyInjection\Compiler\RegisterRouterPass;
use Thelia\Core\DependencyInjection\Compiler\RegisterSerializerPass;
use Thelia\Core\DependencyInjection\Compiler\RegisterTemplateTranslationsPass;
use Thelia\Core\DependencyInjection\Compiler\RegisterTranslationOverlayPass;
use Thelia\Core\DependencyInjection\Compiler\TestOfflineCurrencyProviderPass;
use Thelia\Core\DependencyInjection\Compiler\TestPublicServicesPass;
use Thelia\Core\DependencyInjection\Compiler\TranslatorPass;
use Thelia\Core\DependencyInjection\Extension\AiRecipeConfigurationExtension;
use Thelia\Domain\OrderReturn\Service\OrderReturnRefGeneratorInterface;
use Thelia\Model\OrderReturn;

/**
 * First Bundle use in Thelia
 * It initialize dependency injection container.
 *
 * @TODO load configuration from thelia plugin
 * @TODO register database configuration.
 *
 * @author Manuel Raynaud <manu@raynaud.io>
 */
class TheliaBundle extends Bundle
{
    /**
     * Construct the depency injection builder.
     */
    public function build(ContainerBuilder $container): void
    {
        parent::build($container);

        // The kernel has registered the extension of every bundle before it calls build(): this one gives way
        // to symfony/ai-bundle when a project installs it.
        if (!$container->hasExtension(AiRecipeConfigurationExtension::ALIAS)) {
            $container->registerExtension(new AiRecipeConfigurationExtension());
        }

        $container
            ->addCompilerPass(new FallbackParserPass())
            ->addCompilerPass(new TranslatorPass())
            ->addCompilerPass(new RegisterTemplateTranslationsPass())
            ->addCompilerPass(new LoopCompilerPass())
            ->addCompilerPass(new ControllerArgumentValueResolverPass())
            ->addCompilerPass(new RegisterControllerArgumentLocatorsPass())
            ->addCompilerPass(new RegisterHookListenersPass(), PassConfig::TYPE_AFTER_REMOVING)
            ->addCompilerPass(new RegisterRouterPass())
            ->addCompilerPass(new RegisterCouponPass())
            ->addCompilerPass(new RegisterCouponConditionPass())
            ->addCompilerPass(new RegisterOrderApprovalRulePass())
            ->addCompilerPass(new RegisterArchiverPass())
            ->addCompilerPass(new RegisterSerializerPass())
            ->addCompilerPass(new RegisterFormExtensionPass())
            ->addCompilerPass(new CurrencyConverterProviderPass())
            ->addCompilerPass(new RegisterCommandPass())
            ->addCompilerPass(new RegisterFormPass())
            ->addCompilerPass(new RegisterApiResourceAddonPass())
            ->addCompilerPass(new RegisterAiUsagePass())
            ->addCompilerPass(new McpServerPass())
            ->addCompilerPass(new RegisterAiToolPass())
            // After MessengerPass, which registers the handlers it reads.
            ->addCompilerPass(new HandledMessageClassesPass(), PassConfig::TYPE_BEFORE_OPTIMIZATION, -100)
            // Last of its type: the shop's own translations come after every catalogue the other passes add.
            ->addCompilerPass(new RegisterTranslationOverlayPass(), PassConfig::TYPE_BEFORE_OPTIMIZATION, -1000);

        if ('test' === $container->getParameter('kernel.environment')) {
            $container->addCompilerPass(new TestPublicServicesPass(), PassConfig::TYPE_BEFORE_REMOVING);
            $container->addCompilerPass(new TestOfflineCurrencyProviderPass(), PassConfig::TYPE_BEFORE_REMOVING);
        }
    }

    public function boot(): void
    {
        /** @var ConfigCacheService $configCacheService */
        $configCacheService = $this->container->get(ConfigCacheService::class);

        $configCacheService->initCacheConfigs();

        // A Propel model cannot be injected into, and the return reference is
        // allocated where the row is written. The shop's generator is handed
        // over here so a project aliasing the interface takes the numbering
        // over wherever a return is saved from.
        OrderReturn::setRefGenerator($this->container->get(OrderReturnRefGeneratorInterface::class));
    }
}
