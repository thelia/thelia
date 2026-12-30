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

namespace Thelia\Tests\Unit\Core\Hook;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Thelia\Core\Hook\BaseHook;
use Thelia\Core\Template\Assets\AssetResolverInterface;
use Thelia\Core\Template\Parser\ParserResolver;
use Thelia\Core\Template\ParserInterface;
use Thelia\Module\BaseModule;
use Thelia\Tests\Support\Log\SilencedTlog;

/**
 * What a hook prints lands in a page, an e-mail or an invoice. A file that cannot be found is told
 * to the log, and shown in debug mode only.
 */
final class BaseHookMissingTemplateTest extends TestCase
{
    use SilencedTlog;

    protected function setUp(): void
    {
        $this->silenceTlog();
    }

    protected function tearDown(): void
    {
        $this->restoreTlog();
    }

    /**
     * @return iterable<string, array{string, bool, string}>
     */
    public static function reads(): iterable
    {
        yield 'template of a live shop' => ['render', false, ''];
        yield 'template in debug mode' => ['render', true, 'ERR: Unknown template missing.html for module Probe'];
        yield 'file of a live shop' => ['dump', false, ''];
        yield 'file in debug mode' => ['dump', true, 'ERR: Unknown file missing.html for module Probe'];
    }

    #[DataProvider('reads')]
    public function testAMissingFileIsShownInDebugModeOnly(string $method, bool $debug, string $expected): void
    {
        $assetResolver = $this->createMock(AssetResolverInterface::class);
        $assetResolver->method('resolveAssetSourcePath')->willReturn(null);
        $parserResolver = $this->createMock(ParserResolver::class);
        $parserResolver->method('getParsers')->willReturn([]);
        $parserResolver->method('getAssetResolver')->willReturn($assetResolver);
        $module = $this->createMock(BaseModule::class);
        $module->method('getCode')->willReturn('Probe');

        $hook = new class($parserResolver, $assetResolver, $this->createMock(ParserInterface::class)) extends BaseHook {
            public function __construct(ParserResolver $parserResolver, AssetResolverInterface $assetsResolver, ParserInterface $parser)
            {
                $this->parserResolver = $parserResolver;
                $this->assetsResolver = $assetsResolver;
                $this->parser = $parser;
            }

            public function getParser(): ParserInterface
            {
                return $this->parser;
            }
        };
        $hook->setModule($module);
        $hook->container = new Container(new ParameterBag(['kernel.debug' => $debug]));

        self::assertSame($expected, $hook->{$method}('missing.html'));
    }
}
