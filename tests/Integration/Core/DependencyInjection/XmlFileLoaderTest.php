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

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Thelia\Core\DependencyInjection\Loader\XmlFileLoader;
use Thelia\Test\IntegrationTestCase;

/**
 * The services a module declares in its config.xml are built as written.
 */
final class XmlFileLoaderTest extends IntegrationTestCase
{
    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->directory = sys_get_temp_dir().'/thelia-xml-loader-'.bin2hex(random_bytes(6));
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->directory.'/*') ?: []);
        rmdir($this->directory);

        parent::tearDown();
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function invalidBehaviours(): iterable
    {
        yield 'ignore' => [' on-invalid="ignore"', ContainerInterface::IGNORE_ON_INVALID_REFERENCE];
        yield 'null' => [' on-invalid="null"', ContainerInterface::NULL_ON_INVALID_REFERENCE];
        yield 'exception' => [' on-invalid="exception"', ContainerInterface::EXCEPTION_ON_INVALID_REFERENCE];
        yield 'left out' => ['', ContainerInterface::EXCEPTION_ON_INVALID_REFERENCE];
    }

    #[DataProvider('invalidBehaviours')]
    public function testAServiceArgumentIsReferencedAsItsOnInvalidSays(string $attribute, int $behaviour): void
    {
        $definition = $this->load('<argument type="service" id="some.service"'.$attribute.'/>');

        $reference = $definition->getArgument(0);
        self::assertInstanceOf(Reference::class, $reference);
        self::assertSame($behaviour, $reference->getInvalidBehavior());
    }

    public function testAFactoryMayBeAStaticMethodOfAClass(): void
    {
        self::assertSame(['Acme\\Factory', 'create'], $this->load('<factory class="Acme\\Factory" method="create"/>')->getFactory());
    }

    public function testAFactoryWithoutAMethodIsInvoked(): void
    {
        $factory = $this->load('<factory service="acme.factory"/>')->getFactory();

        self::assertIsArray($factory);
        self::assertSame('acme.factory', (string) $factory[0]);
        self::assertSame('__invoke', $factory[1]);
    }

    public function testADecoratorIsAppliedAtThePriorityItDeclares(): void
    {
        self::assertSame(['acme.decorated', null, 5], $this->load('', ' decorates="acme.decorated" decoration-priority="5"')->getDecoratedService());
        self::assertSame(['acme.decorated', null, 0], $this->load('', ' decorates="acme.decorated"')->getDecoratedService());
    }

    private function load(string $content, string $attributes = ''): Definition
    {
        file_put_contents($this->directory.'/config.xml', <<<XML
            <?xml version="1.0" encoding="UTF-8" ?>
            <config xmlns="http://thelia.net/schema/dic/config"
                    xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
                    xsi:schemaLocation="http://thelia.net/schema/dic/config http://thelia.net/schema/dic/config/thelia-1.0.xsd">
                <services>
                    <service id="acme.service" class="Acme\\Service"$attributes>$content</service>
                </services>
            </config>
            XML);
        $container = new ContainerBuilder();
        (new XmlFileLoader($container, new FileLocator($this->directory)))->load('config.xml');

        return $container->getDefinition('acme.service');
    }
}
