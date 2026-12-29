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

namespace Thelia\Domain\Taxation\Service;

use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Thelia\Domain\Localization\Service\EuropeanUnionCountries;
use Thelia\Domain\Taxation\Enum\VatRegime;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Country;
use Thelia\Model\CountryQuery;
use Thelia\Model\State;

/**
 * Tells whose tax rules price a line, from the VAT regime the shop declared.
 *
 * Built with `new` because the tax calculator, which every price goes through, is
 * itself built with `new` by Propel models and module base classes. It reads only
 * objects already in memory: the shop configuration and Propel's instance pool.
 */
#[Exclude]
final readonly class TaxationCountryResolver
{
    public function __construct(
        private VatRegime $regime,
        private ?Country $shopCountry = null,
        private EuropeanUnionCountries $europeanUnion = new EuropeanUnionCountries(),
    ) {
    }

    public static function fromShopConfiguration(): self
    {
        return self::ofTheShopUnder(VatRegimeScope::current() ?? VatRegime::fromShopConfiguration());
    }

    /**
     * The regime an order was placed under, told by the country it froze: the one of the shop
     * today unless that one would tax the order in another country.
     */
    public static function regimeOfPlacedOrder(?string $taxCountry, Country $deliveryCountry): VatRegime
    {
        $regime = VatRegime::fromShopConfiguration();

        if (null === $taxCountry || '' === $taxCountry) {
            return $regime;
        }

        foreach ([$regime, VatRegime::NATIONAL, VatRegime::ONE_STOP_SHOP] as $candidate) {
            if ($taxCountry === self::ofTheShopUnder($candidate)->placeFor($deliveryCountry)->country->getIsoalpha2()) {
                return $candidate;
            }
        }

        return $regime;
    }

    private static function ofTheShopUnder(VatRegime $regime): self
    {
        if (!$regime->followsTheUnionRules()) {
            return new self($regime);
        }

        $shopCountryId = ConfigQuery::getStoreCountry();
        $shopCountry = null === $shopCountryId ? null : CountryQuery::create()->findPk($shopCountryId);

        return new self($regime, $shopCountry ?? Country::getDefaultCountry());
    }

    public function regime(): VatRegime
    {
        return $this->regime;
    }

    /**
     * Where a line delivered to this destination is taxed.
     *
     * Under the national regime, a consumer of another member state pays the VAT of
     * the shop's country. Every other sale keeps the rules of its destination: a
     * sale in the shop's own country, a sale out of the Union, and every sale of the
     * one-stop shop regime, whose whole point is to tax where the consumer lives.
     */
    public function placeFor(Country $destination, ?State $state = null): TaxationPlace
    {
        if (VatRegime::NATIONAL !== $this->regime || !$this->sellsToAnotherMemberState($destination)) {
            return new TaxationPlace($destination, $state);
        }

        /** @var Country $shopCountry checked by sellsToAnotherMemberState() */
        $shopCountry = $this->shopCountry;

        return new TaxationPlace($shopCountry);
    }

    /**
     * Where a line of an order is taxed: the delivery address for goods that are
     * shipped, the invoice address for a line that is not (a download, a service),
     * as the rules of the Union locate the supply.
     *
     * Under the per country rules every line follows the delivery address, as it
     * always did.
     */
    public function placeForLine(
        bool $isShipped,
        Country $deliveryCountry,
        ?State $deliveryState,
        ?Country $invoiceCountry,
        ?State $invoiceState,
    ): TaxationPlace {
        if ($isShipped || !$this->regime->followsTheUnionRules() || !$invoiceCountry instanceof Country) {
            return $this->placeFor($deliveryCountry, $deliveryState);
        }

        return $this->placeFor($invoiceCountry, $invoiceState);
    }

    private function sellsToAnotherMemberState(Country $destination): bool
    {
        if (!$this->shopCountry instanceof Country || $this->shopCountry->getId() === $destination->getId()) {
            return false;
        }

        return $this->europeanUnion->isMember((string) $this->shopCountry->getIsoalpha2())
            && $this->europeanUnion->isMember((string) $destination->getIsoalpha2());
    }
}
