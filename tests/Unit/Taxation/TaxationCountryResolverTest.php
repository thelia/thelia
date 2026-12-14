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

namespace Thelia\Tests\Unit\Taxation;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Thelia\Domain\Taxation\Enum\VatRegime;
use Thelia\Domain\Taxation\Service\TaxationCountryResolver;
use Thelia\Model\Country;
use Thelia\Model\State;

/**
 * A French shop sells to France, to Germany and to Switzerland, under each regime.
 * Only a sale to a consumer of another member state ever changes country, and only
 * under the national regime.
 */
final class TaxationCountryResolverTest extends TestCase
{
    /**
     * @return iterable<string, array{VatRegime, string, string}>
     */
    public static function sales(): iterable
    {
        yield 'per country rules, home' => [VatRegime::PER_COUNTRY_RULES, 'FR', 'FR'];
        yield 'per country rules, member state' => [VatRegime::PER_COUNTRY_RULES, 'DE', 'DE'];
        yield 'per country rules, out of the Union' => [VatRegime::PER_COUNTRY_RULES, 'CH', 'CH'];
        yield 'national, home' => [VatRegime::NATIONAL, 'FR', 'FR'];
        yield 'national, member state' => [VatRegime::NATIONAL, 'DE', 'FR'];
        yield 'national, out of the Union' => [VatRegime::NATIONAL, 'CH', 'CH'];
        yield 'one-stop shop, home' => [VatRegime::ONE_STOP_SHOP, 'FR', 'FR'];
        yield 'one-stop shop, member state' => [VatRegime::ONE_STOP_SHOP, 'DE', 'DE'];
        yield 'one-stop shop, out of the Union' => [VatRegime::ONE_STOP_SHOP, 'CH', 'CH'];
    }

    #[DataProvider('sales')]
    public function testASaleIsTaxedWhereItsRegimeSays(VatRegime $regime, string $destination, string $expected): void
    {
        $resolver = new TaxationCountryResolver($regime, $this->country('FR'));

        self::assertSame($expected, $resolver->placeFor($this->country($destination))->country->getIsoalpha2());
    }

    public function testTheStateOfTheDestinationIsDroppedWhenTheShopCountryTaxes(): void
    {
        $resolver = new TaxationCountryResolver(VatRegime::NATIONAL, $this->country('FR'));

        self::assertNull($resolver->placeFor($this->country('DE'), (new State())->setId(7))->state);
    }

    public function testAShopOutOfTheUnionKeepsTheRulesOfTheDestination(): void
    {
        $resolver = new TaxationCountryResolver(VatRegime::NATIONAL, $this->country('CH'));

        self::assertSame('DE', $resolver->placeFor($this->country('DE'))->country->getIsoalpha2());
    }

    public function testALineThatIsNotShippedIsTaxedWhereItIsInvoicedUnderTheUnionRules(): void
    {
        $resolver = new TaxationCountryResolver(VatRegime::ONE_STOP_SHOP, $this->country('FR'));

        $place = $resolver->placeForLine(false, $this->country('DE'), null, $this->country('ES'), null);

        self::assertSame('ES', $place->country->getIsoalpha2());
    }

    public function testAShippedLineFollowsItsDeliveryAddress(): void
    {
        $resolver = new TaxationCountryResolver(VatRegime::ONE_STOP_SHOP, $this->country('FR'));

        $place = $resolver->placeForLine(true, $this->country('DE'), null, $this->country('ES'), null);

        self::assertSame('DE', $place->country->getIsoalpha2());
    }

    public function testEveryLineFollowsItsDeliveryAddressUnderThePerCountryRules(): void
    {
        $resolver = new TaxationCountryResolver(VatRegime::PER_COUNTRY_RULES);

        $place = $resolver->placeForLine(false, $this->country('DE'), null, $this->country('ES'), null);

        self::assertSame('DE', $place->country->getIsoalpha2());
    }

    private function country(string $isoAlpha2): Country
    {
        return (new Country())->setId(crc32($isoAlpha2))->setIsoalpha2($isoAlpha2);
    }
}
