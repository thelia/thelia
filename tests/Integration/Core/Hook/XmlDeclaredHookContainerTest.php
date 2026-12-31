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

namespace Thelia\Tests\Integration\Core\Hook;

use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\Filesystem\Filesystem;
use Thelia\Core\DependencyInjection\Loader\XmlFileLoader;
use Thelia\Core\Hook\BaseHook;
use Thelia\Core\Hook\DefaultHook;
use Thelia\Model\ModuleQuery;
use Thelia\Test\IntegrationTestCase;

/**
 * A hook a module declares in its config.xml is given the container, as an autowired one is:
 * a hook reads there whether a missing file is shown or only logged.
 */
final class XmlDeclaredHookContainerTest extends IntegrationTestCase
{
    public function testTheHookOfAModuleReadsWhetherTheShopIsInDebugMode(): void
    {
        $hook = $this->getService('virtualproductdelivery.hook');

        self::assertInstanceOf(BaseHook::class, $hook);
        self::assertTrue((new \ReflectionProperty(BaseHook::class, 'container'))->isInitialized($hook));
        self::assertFalse($hook->container->getParameter('kernel.debug'));
        self::assertSame('', $hook->render('no-such-template.html'));
    }

    public function testADebugContainerShowsTheMissingTemplateOfAnXmlHook(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.debug', true);
        $module = ModuleQuery::create()->findOneByCode('VirtualProductDelivery');
        self::assertNotNull($module);
        (new XmlFileLoader($container, new FileLocator($module->getAbsoluteConfigPath())))->load('config.xml');

        // Only the container comes from the definition: the other services are not in this one.
        $definition = $container->getDefinition('virtualproductdelivery.hook');
        $properties = $definition->getProperties();
        self::assertEquals(new Reference('service_container'), $properties['container'] ?? null);

        $hook = clone $this->getService('virtualproductdelivery.hook');
        $hook->container = $container;
        self::assertSame('ERR: Unknown template no-such-template.html for module VirtualProductDelivery', $hook->render('no-such-template.html'));
    }

    public function testAContainerTheModuleGivesItsHookIsKept(): void
    {
        self::assertEquals(new Reference('acme.container'), $this->hookDeclaredWith('<property name="container" type="service" id="acme.container"/>')->getProperties()['container']);
    }

    private function hookDeclaredWith(string $content): Definition
    {
        $directory = sys_get_temp_dir().'/thelia-xml-hook-'.bin2hex(random_bytes(6));
        $class = DefaultHook::class;
        (new Filesystem())->dumpFile($directory.'/config.xml', <<<XML
            <?xml version="1.0" encoding="UTF-8" ?>
            <config xmlns="http://thelia.net/schema/dic/config"
                    xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
                    xsi:schemaLocation="http://thelia.net/schema/dic/config http://thelia.net/schema/dic/config/thelia-1.0.xsd">
                <hooks>
                    <hook id="acme.hook" class="$class">$content</hook>
                </hooks>
            </config>
            XML);

        try {
            $container = new ContainerBuilder();
            (new XmlFileLoader($container, new FileLocator($directory)))->load('config.xml');

            return $container->getDefinition('acme.hook');
        } finally {
            (new Filesystem())->remove($directory);
        }
    }
}
