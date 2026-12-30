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

namespace Thelia\Tests\Integration\Core\DependencyInjection;

use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\Filesystem\Filesystem;
use Thelia\Core\DependencyInjection\Compiler\RegisterHookListenersPass;
use Thelia\Core\Hook\DefaultHook;
use Thelia\Core\Hook\ModuleHookConfigurationStore;
use Thelia\Core\Template\TemplateDefinition;
use Thelia\Model\Hook;
use Thelia\Model\Module;
use Thelia\Model\ModuleHook;
use Thelia\Model\ModuleHookQuery;
use Thelia\Model\ModuleQuery;
use Thelia\Test\IntegrationTestCase;
use Thelia\Test\TestToken;

/**
 * The order in which the listeners of a hook are rendered is frozen at container build time, from the
 * module_hook.position column. These tests cover the position a module declares in its hook declaration,
 * which is the only order a module can express before an administrator reorders the hooks.
 */
final class RegisterHookListenersPassTest extends IntegrationTestCase
{
    private const HOOK_METHOD = 'insertTemplate';

    private const FIRST_SERVICE_ID = 'test.hook.position.first';

    private const SECOND_SERVICE_ID = 'test.hook.position.second';

    protected function setUp(): void
    {
        parent::setUp();

        ModuleHookConfigurationStore::discard();
    }

    public function testDeclaredPositionIsUsedWhenTheHookIsRegistered(): void
    {
        $hook = $this->createHook('test.hook.position.declared');

        $this->registerHook($this->getModule('Cheque'), self::FIRST_SERVICE_ID, $hook, position: 3);

        $moduleHook = ModuleHookQuery::create()->filterByHookId($hook->getId())->findOne();
        self::assertNotNull($moduleHook);
        self::assertSame(3, $moduleHook->getPosition());
    }

    public function testATagWithoutTypeListensToTheFrontOfficeHook(): void
    {
        $hook = $this->createHook('test.hook.type.omitted');

        $this->registerHook($this->getModule('Cheque'), self::FIRST_SERVICE_ID, $hook, type: null);

        self::assertSame(1, ModuleHookQuery::create()->filterByHookId($hook->getId())->count());
    }

    public function testHookWithoutDeclaredPositionIsAppendedAtTheEndOfTheQueue(): void
    {
        $hook = $this->createHook('test.hook.position.undeclared');

        $this->registerHook($this->getModule('Cheque'), self::FIRST_SERVICE_ID, $hook);

        $moduleHook = ModuleHookQuery::create()->filterByHookId($hook->getId())->findOne();
        self::assertNotNull($moduleHook);
        self::assertSame(ModuleHook::MAX_POSITION, $moduleHook->getPosition());
    }

    public function testOutOfRangeDeclaredPositionIsIgnored(): void
    {
        $hook = $this->createHook('test.hook.position.out-of-range');

        $this->registerHook($this->getModule('Cheque'), self::FIRST_SERVICE_ID, $hook, position: 0);

        $moduleHook = ModuleHookQuery::create()->filterByHookId($hook->getId())->findOne();
        self::assertNotNull($moduleHook);
        self::assertSame(ModuleHook::MAX_POSITION, $moduleHook->getPosition());
    }

    public function testPositionSetInTheBackOfficeWinsOverTheDeclaredOne(): void
    {
        $module = $this->getModule('Cheque');
        $hook = $this->createHook('test.hook.position.back-office');

        $this->registerHook($module, self::FIRST_SERVICE_ID, $hook, position: 3);

        $moduleHook = ModuleHookQuery::create()->filterByHookId($hook->getId())->findOne();
        self::assertNotNull($moduleHook);
        $moduleHook->setPosition(9)->save();

        $this->registerHook($module, self::FIRST_SERVICE_ID, $hook, position: 3);

        self::assertSame(9, ModuleHookQuery::create()->filterByHookId($hook->getId())->findOne()?->getPosition());
    }

    /**
     * A module loaded after another one can no longer be forced to render after it: the declared
     * position, not the module load order, decides.
     */
    public function testDeclaredPositionOrdersTheListenersOfAHook(): void
    {
        $hook = $this->createHook('test.hook.position.ordering');

        $this->registerHook($this->getModule('Cheque'), self::FIRST_SERVICE_ID, $hook, position: 20);
        $this->registerHook($this->getModule('FreeOrder'), self::SECOND_SERVICE_ID, $hook, position: 10);

        $listeners = $this->compileListenersOf($hook);

        self::assertSame([self::SECOND_SERVICE_ID, self::FIRST_SERVICE_ID], array_keys($listeners));
        self::assertGreaterThan($listeners[self::FIRST_SERVICE_ID], $listeners[self::SECOND_SERVICE_ID]);
    }

    /**
     * A module that renames its template declares the new name: the row written before still asks
     * for a file that is gone. Only the template follows the module, the rest belongs to the shop.
     */
    public function testARowWhoseTemplateIsGoneTakesTheDeclaredOne(): void
    {
        $hook = $this->createHook('test.hook.templates.renamed', TemplateDefinition::PDF);
        $module = $this->getModule('VirtualProductDelivery');
        $this->rowOf($module, $hook, 'render:gone.html')->setPosition(9)->setActive(false)->save();

        $this->registerHook($module, self::FIRST_SERVICE_ID, $hook, position: 3, type: 'pdf', templates: 'render:delivery-address.html.twig');

        $moduleHook = ModuleHookQuery::create()->filterByHookId($hook->getId())->findOne();
        self::assertSame('render:delivery-address.html.twig', $moduleHook?->getTemplates());
        self::assertSame(9, $moduleHook->getPosition());
        self::assertFalse((bool) $moduleHook->getActive());
        self::assertSame(self::FIRST_SERVICE_ID, $moduleHook->getClassname());
    }

    /**
     * The back office lets a merchant write the templates of a row: what can be rendered stays.
     */
    #[TestWith(['render:delivery-address.html.twig'])]
    #[TestWith(['delivery-address.html.twig'])]
    #[TestWith(['someMethod:gone.html'])]
    #[TestWith([''])]
    public function testARowThatAsksForNoMissingFileKeepsItsTemplates(string $stored): void
    {
        $hook = $this->createHook('test.hook.templates.kept', TemplateDefinition::PDF);
        $module = $this->getModule('VirtualProductDelivery');
        $this->rowOf($module, $hook, $stored);

        $this->registerHook($module, self::FIRST_SERVICE_ID, $hook, type: 'pdf', templates: 'render:declared.html.twig');

        self::assertSame($stored, (string) ModuleHookQuery::create()->filterByHookId($hook->getId())->findOne()?->getTemplates());
    }

    /**
     * A file the active theme or another one provides for the module is a file of the row too.
     */
    public function testATemplateAThemeProvidesForTheModuleIsKept(): void
    {
        $directory = THELIA_TEMPLATE_DIR.'pdf/hook-probe'.TestToken::suffix().'/modules/VirtualProductDelivery';
        (new Filesystem())->dumpFile($directory.'/of-the-theme.html.twig', '');

        try {
            $hook = $this->createHook('test.hook.templates.theme', TemplateDefinition::PDF);
            $module = $this->getModule('VirtualProductDelivery');
            $this->rowOf($module, $hook, 'render:of-the-theme.html.twig');

            $this->registerHook($module, self::FIRST_SERVICE_ID, $hook, type: 'pdf', templates: 'render:delivery-address.html.twig');

            self::assertSame('render:of-the-theme.html.twig', ModuleHookQuery::create()->filterByHookId($hook->getId())->findOne()?->getTemplates());
        } finally {
            (new Filesystem())->remove(\dirname($directory, 2));
        }
    }

    private function rowOf(Module $module, Hook $hook, string $templates): ModuleHook
    {
        $moduleHook = (new ModuleHook())
            ->setHookId($hook->getId())
            ->setModuleId($module->getId())
            ->setClassname(self::SECOND_SERVICE_ID)
            ->setMethod(self::HOOK_METHOD)
            ->setActive(true)
            ->setHookActive(true)
            ->setModuleActive(true)
            ->setPosition(1)
            ->setTemplates($templates);
        $moduleHook->save();

        return $moduleHook;
    }

    private function getModule(string $code): Module
    {
        $module = ModuleQuery::create()->findOneByCode($code);
        self::assertNotNull($module, \sprintf('%s module must be registered by bin/test-prepare', $code));

        return $module;
    }

    private function createHook(string $code, int $type = TemplateDefinition::FRONT_OFFICE): Hook
    {
        $hook = new Hook();
        $hook
            ->setCode($code)
            ->setType($type)
            ->setNative(false)
            ->setActivate(true)
            ->setBlock(false)
            ->setByModule(false);
        $hook
            ->setLocale('en_US')
            ->setTitle('Hook '.$code);
        $hook->save();

        return $hook;
    }

    private function registerHook(Module $module, string $serviceId, Hook $hook, ?int $position = null, ?string $type = 'front', ?string $templates = null): void
    {
        $attributes = ['event' => $hook->getCode(), 'method' => self::HOOK_METHOD];

        if (null !== $type) {
            $attributes['type'] = $type;
        }

        if (null !== $position) {
            $attributes['position'] = $position;
        }

        if (null !== $templates) {
            $attributes['templates'] = $templates;
        }

        (new \ReflectionMethod(RegisterHookListenersPass::class, 'registerHook'))->invoke(
            new RegisterHookListenersPass(),
            DefaultHook::class,
            $module,
            $serviceId,
            $attributes,
        );
    }

    /**
     * Runs the part of the compiler pass that turns module_hook rows into event dispatcher listeners,
     * and returns the priority given to each of the hook's listeners, in registration order.
     *
     * @return array<string, int>
     */
    private function compileListenersOf(Hook $hook): array
    {
        $container = new ContainerBuilder();
        $container->register(self::FIRST_SERVICE_ID, DefaultHook::class);
        $container->register(self::SECOND_SERVICE_ID, DefaultHook::class);

        $dispatcher = new Definition();

        (new \ReflectionMethod(RegisterHookListenersPass::class, 'addHooksMethodCall'))->invoke(
            new RegisterHookListenersPass(),
            $container,
            $dispatcher,
        );

        $eventName = \sprintf('hook.%s.%s', $hook->getType(), $hook->getCode());
        $priorities = [];

        foreach ($dispatcher->getMethodCalls() as [$method, $arguments]) {
            if ('addListener' !== $method || $eventName !== $arguments[0]) {
                continue;
            }

            $priorities[(string) $arguments[1][0]->getValues()[0]] = $arguments[2];
        }

        return $priorities;
    }
}
