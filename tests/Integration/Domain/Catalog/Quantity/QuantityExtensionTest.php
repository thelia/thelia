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

namespace Thelia\Tests\Integration\Domain\Catalog\Quantity;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Request;
use Thelia\Domain\Catalog\Quantity\Twig\QuantityExtension;
use Thelia\Test\IntegrationTestCase;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

/**
 * The e-mail and PDF templates depend on the core only: the core declares `format_quantity` itself,
 * and writes it without a request.
 */
final class QuantityExtensionTest extends IntegrationTestCase
{
    public function testTheCoreRegistersTheExtension(): void
    {
        self::assertInstanceOf(QuantityExtension::class, $this->coreExtension());
    }

    public function testAMeasureIsWrittenWithItsUnitInTheLanguageGiven(): void
    {
        self::assertSame('4,25 kg', $this->render("{{ 4.25|format_quantity(2, 'kg', 'fr_FR') }}"));
        self::assertSame('4.25 kg', $this->render("{{ 4.25|format_quantity(2, 'kg', 'en_US') }}"));
    }

    public function testAQuantitySoldByThePieceIsWrittenAlone(): void
    {
        self::assertSame('6', $this->render('{{ 6|format_quantity(0) }}'));
        self::assertSame('6', $this->render("{{ '6'|format_quantity('0', 'pc', 'fr_FR') }}"));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function quantities(): iterable
    {
        yield 'the decimals of the line, not of the number' => ["{{ 2|format_quantity(2, 'kg', 'fr_FR') }}", '2,00 kg'];
        yield 'a quantity given as a string' => ["{{ '3.5'|format_quantity(1, 'm2', 'fr_FR') }}", '3,5 m²'];
        yield 'a bottle of 0.75 l sold by the piece' => ["{{ 1|format_quantity(0, 'l', 'fr_FR') }}", '1'];
        yield 'a unit the core does not know' => ["{{ 6|format_quantity(0, 'furlong', 'fr_FR') }}", '6'];
    }

    #[DataProvider('quantities')]
    public function testAQuantityIsWrittenWithTheDecimalsOfItsLineAndAUnitItKnows(string $template, string $expected): void
    {
        self::assertSame($expected, $this->render($template));
    }

    /**
     * The pages of a theme give no language: the filter takes the one of the request, which the
     * kernel sets to the language of the session.
     */
    public function testWithoutALanguageTheFilterWritesInTheOneOfTheRequest(): void
    {
        $requestStack = static::getContainer()->get('request_stack');
        $request = Request::create('/');
        $request->setLocale('fr_FR');
        $requestStack->push($request);

        try {
            self::assertSame('1,25 kg', $this->render("{{ 1.25|format_quantity(2, 'kg') }}"));
        } finally {
            $requestStack->pop();
        }
    }

    private function render(string $template): string
    {
        // A theme may declare the same filter, and Twig keeps the last one: render with the core's alone.
        $twig = new Environment(new ArrayLoader());
        $twig->addExtension($this->coreExtension());

        return $twig->createTemplate($template)->render();
    }

    private function coreExtension(): QuantityExtension
    {
        /** @var Environment $twig */
        $twig = static::getContainer()->get('twig');

        return $twig->getExtension(QuantityExtension::class);
    }
}
