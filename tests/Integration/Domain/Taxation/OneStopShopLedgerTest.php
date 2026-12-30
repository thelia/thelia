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

namespace Thelia\Tests\Integration\Domain\Taxation;

use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Thelia\Domain\Accounting\AccountingChart;
use Thelia\Domain\Accounting\SalesJournal;
use Thelia\Domain\Taxation\OneStopShop\CountryRateTotal;
use Thelia\Domain\Taxation\OneStopShop\OneStopShopLedger;
use Thelia\Domain\Taxation\OneStopShop\OneStopShopReport;
use Thelia\Domain\Taxation\OneStopShop\OneStopShopThreshold;
use Thelia\Domain\Taxation\OneStopShop\ThresholdState;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Country;
use Thelia\Model\CountryQuery;
use Thelia\Model\CurrencyQuery;
use Thelia\Model\Order;
use Thelia\Model\OrderAddressQuery;
use Thelia\Model\OrderPostageTax;
use Thelia\Model\OrderProduct;
use Thelia\Model\OrderProductTax;
use Thelia\Model\OrderStatus;
use Thelia\Model\OrderStatusQuery;
use Thelia\Test\ActionIntegrationTestCase;

/**
 * The sales of a period by country of taxation and rate, read from the sales journal, and
 * the sales of a year to consumers of other member states against the threshold.
 */
final class OneStopShopLedgerTest extends ActionIntegrationTestCase
{
    private const YEAR = 2031;

    protected function setUp(): void
    {
        parent::setUp();
        ConfigQuery::write('store_country', (string) $this->countryOf('FR')->getId());
        ConfigQuery::write(OneStopShopThreshold::CONFIG_KEY, '10000');
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        ConfigQuery::resetCache();
    }

    public function testASaleTaxedInTheCountryOfTheConsumerIsDeclaredThereWithItsShipping(): void
    {
        $order = $this->invoicedOrder('DE', postage: 11.90, postageTax: 1.90);
        $this->line($order, 100.0, 1, '19', 'DE');
        $this->postageShare($order, 10.0, 1.90, '19', 'DE');

        $report = $this->read();

        self::assertSame(['other_member_state DE 19.00 taxable 11000 tax 2090 invoices 1 credit notes 0 reconstituted 0'], $this->described($report));
        self::assertSame(11000, $report->crossBorderCents);
    }

    public function testADomesticSaleIsNotSoldAcrossTheBorder(): void
    {
        $order = $this->invoicedOrder('FR');
        $this->line($order, 50.0, 1, '20', 'FR');

        $report = $this->read();

        self::assertSame(['domestic FR 20.00 taxable 5000 tax 1000 invoices 1 credit notes 0 reconstituted 0'], $this->described($report));
        self::assertSame(0, $report->crossBorderCents);
    }

    public function testASaleTaxedInTheShopCountryStillCountsTowardsTheThresholdByItsDestination(): void
    {
        $order = $this->invoicedOrder('DE', taxCountry: 'FR');
        $this->line($order, 100.0, 1, '20', 'FR');

        $report = $this->read();

        self::assertSame(['domestic FR 20.00 taxable 10000 tax 2000 invoices 1 credit notes 0 reconstituted 0'], $this->described($report));
        self::assertSame(10000, $report->crossBorderCents);
    }

    public function testEachLineOfAMixedCartIsDeclaredWhereItWasTaxed(): void
    {
        $order = $this->invoicedOrder('DE', invoice: 'BE');
        $this->line($order, 100.0, 1, '19', 'DE');
        $this->line($order, 10.0, 1, '21', 'BE', virtual: true);

        $report = $this->read();

        self::assertSame([
            'other_member_state BE 21.00 taxable 1000 tax 210 invoices 1 credit notes 0 reconstituted 0',
            'other_member_state DE 19.00 taxable 10000 tax 1900 invoices 1 credit notes 0 reconstituted 0',
        ], $this->described($report));
        self::assertSame(11000, $report->crossBorderCents);
    }

    public function testTheTaxOfTheShippingStaysWithTheCountryTheShippingWasTaxedIn(): void
    {
        $order = $this->invoicedOrder('DE', invoice: 'AT', postage: 36.0, postageTax: 6.0);
        $this->line($order, 10.0, 1, '20', 'DE');
        $this->line($order, 10.0, 1, '20', 'AT', virtual: true);
        $this->postageShare($order, 30.0, 6.0, '20', 'DE');

        self::assertSame([
            'other_member_state AT 20.00 taxable 1000 tax 200 invoices 1 credit notes 0 reconstituted 0',
            'other_member_state DE 20.00 taxable 4000 tax 800 invoices 1 credit notes 0 reconstituted 0',
        ], $this->described($this->read()));
    }

    public function testAnExemptSaleToABusinessIsKeptApartAndIsNoSaleToAConsumer(): void
    {
        $order = $this->invoicedOrder('ES', exempted: true);
        $this->line($order, 200.0, 1, null, null);

        $report = $this->read();

        self::assertSame(['intra_community_exempt ES 0.00 taxable 20000 tax 0 invoices 1 credit notes 0 reconstituted 0'], $this->described($report));
        self::assertSame(0, $report->crossBorderCents);
    }

    public function testACheapSaleWithoutTaxIsNotDeclaredAtTheRateOfAnotherOne(): void
    {
        $taxed = $this->invoicedOrder('FR');
        $this->line($taxed, 100.0, 1, '2.1', 'FR');
        $exempted = $this->invoicedOrder('ES', exempted: true);
        $this->line($exempted, 0.12, 1000, null, null);

        self::assertContains('intra_community_exempt ES 0.00 taxable 12000 tax 0 invoices 1 credit notes 0 reconstituted 0', $this->described($this->read()));
    }

    public function testAnExemptSaleIsDeclaredInTheCountryOfTheBusinessThatBought(): void
    {
        $order = $this->invoicedOrder('DE', invoice: 'BE', taxCountry: 'FR', exempted: true, postage: 5.0);
        $this->line($order, 200.0, 1, null, null);
        $this->line($order, 10.0, 1, null, null, virtual: true);

        self::assertSame([
            'intra_community_exempt BE 0.00 taxable 1000 tax 0 invoices 1 credit notes 0 reconstituted 0',
            'intra_community_exempt DE 0.00 taxable 20500 tax 0 invoices 1 credit notes 0 reconstituted 0',
        ], $this->described($this->read()));
    }

    public function testASaleOutOfTheUnionStaysOutOfTheUnion(): void
    {
        $order = $this->invoicedOrder('CH');
        $this->line($order, 80.0, 1, null, null);

        $report = $this->read();

        self::assertSame(['outside_union CH 0.00 taxable 8000 tax 0 invoices 1 credit notes 0 reconstituted 0'], $this->described($report));
        self::assertSame(0, $report->crossBorderCents);
    }

    public function testAnOrderPlacedBeforeTheCountryWasKeptFallsBackOnItsDeliveryCountryAndSaysSo(): void
    {
        $order = $this->invoicedOrder('IT', taxCountry: null);
        $this->line($order, 100.0, 1, null, null, unitTax: 22.0);

        $report = $this->read();

        self::assertSame(['other_member_state IT 22.00 taxable 10000 tax 2200 invoices 1 credit notes 0 reconstituted 1'], $this->described($report));
        self::assertSame(1, $report->reconstitutedCount);
        self::assertSame(10000, $report->crossBorderCents);
    }

    public function testAnEcoContributionIsDeclaredInTheBaseOfTheTaxAndNotAsVat(): void
    {
        $order = $this->invoicedOrder('FR');
        $this->line($order, 10.0, 1, '20', 'FR', unitTax: 2.40, fixedTax: 2.0);

        self::assertSame(['domestic FR 20.00 taxable 1200 tax 240 invoices 1 credit notes 0 reconstituted 0'], $this->described($this->read()));
    }

    public function testACheapShippingIsDeclaredAtTheRateOfItsOrderAndNotAtOneItsRoundedTaxAlsoFits(): void
    {
        $order = $this->invoicedOrder('BE', postage: 1.0, postageTax: 0.17);
        $this->line($order, 100.0, 1, '21', 'BE');
        $split = $this->invoicedOrder('BE', postage: 1.0, postageTax: 0.17);
        $this->line($split, 100.0, 1, '6', 'BE');
        $this->postageShare($split, 0.83, 0.17, '21', 'BE');
        // A rate the shop knows, so that the rounded tax fits two of them.
        $this->line($this->invoicedOrder('FR'), 10.0, 1, '20', 'FR');

        self::assertSame([
            'domestic FR 20.00 taxable 1000 tax 200 invoices 1 credit notes 0 reconstituted 0',
            'other_member_state BE 21.00 taxable 10166 tax 2134 invoices 2 credit notes 0 reconstituted 0',
            'other_member_state BE 6.00 taxable 10000 tax 600 invoices 1 credit notes 0 reconstituted 0',
        ], $this->described($this->read()));
    }

    public function testTheCountriesOfAPeriodAddUpToTheSalesJournalToTheCent(): void
    {
        $discounted = $this->invoicedOrder('DE', invoice: 'AT', discount: 15.0, postage: 7.0, postageTax: 1.12);
        $this->line($discounted, 33.33, 3, '19', 'DE');
        $this->line($discounted, 9.99, 1, '20', 'AT', virtual: true);
        $this->postageShare($discounted, 5.88, 1.12, '19', 'DE');
        $domestic = $this->invoicedOrder('FR', discount: 3.0);
        $this->line($domestic, 19.99, 2, '20', 'FR');
        $this->line($domestic, 4.17, 1, '5.5', 'FR');

        $report = $this->read();
        $journal = (new SalesJournal())->totals(AccountingChart::forTaxReturn(['19', '20', '5.5']), ...$this->period(), locale: 'en_US');

        self::assertSame($journal->taxableCents, $report->taxableCents());
        self::assertSame($journal->taxCents, $report->taxCents());
        self::assertSame(['AT 20.00', 'DE 19.00', 'FR 20.00', 'FR 5.50'], $this->countriesAndRates($report));
    }

    public function testTheExportGivesTheRowsOfThePeriodAndSaysWhatIsReconstituted(): void
    {
        $order = $this->invoicedOrder('DE');
        $this->line($order, 100.0, 1, '19', 'DE');
        $old = $this->invoicedOrder('IT', taxCountry: null);
        $this->line($old, 50.0, 1, null, null, unitTax: 11.0);

        $tester = new CommandTester((new Application(self::$kernel))->find('export'));
        $tester->execute(['ref' => 'thelia.export.vat_by_country', 'serializer' => 'thelia.csv', '--start' => self::YEAR.'-03-01', '--end' => self::YEAR.'-03-31']);

        $tester->assertCommandIsSuccessful();
        self::assertSame(1, preg_match('/(\\S+\\.csv)/', $tester->getDisplay(), $file));
        $rows = array_map(str_getcsv(...), array_values(array_filter(explode("\n", (string) file_get_contents($file[1])))));
        self::assertSame(['scope', 'country', 'rate', 'taxable_amount', 'tax_amount', 'invoices', 'credit_notes', 'reconstituted'], $rows[0]);
        self::assertSame([
            ['other_member_state', 'DE', '19.00', '100.00', '19.00', '1', '0', '0'],
            ['other_member_state', 'IT', '22.00', '50.00', '11.00', '1', '0', '1'],
        ], \array_slice($rows, 1));
        self::assertStringContainsString('before the country of taxation was kept', $tester->getDisplay());
    }

    public function testTheThresholdSaysBelowThenApproachingThenCrossedOverTheCalendarYear(): void
    {
        ConfigQuery::write(OneStopShopThreshold::CONFIG_KEY, '100');
        $lastYear = $this->invoicedOrder('DE', invoicedOn: (self::YEAR - 1).'-12-31 23:00:00');
        $this->line($lastYear, 90.0, 1, '19', 'DE');
        $this->line($this->invoicedOrder('DE'), 10.0, 1, '19', 'DE');

        $ledger = new OneStopShopLedger();
        $below = $ledger->threshold(self::YEAR, 'en_US');
        self::assertSame(ThresholdState::BELOW, $below->state());
        self::assertSame(1000, $below->salesCents);
        self::assertSame(9000, $below->remainingCents());

        $this->line($this->invoicedOrder('BE'), 70.0, 1, '21', 'BE');
        self::assertSame(ThresholdState::APPROACHING, $ledger->threshold(self::YEAR, 'en_US')->state());

        $this->line($this->invoicedOrder('DE'), 20.01, 1, '19', 'DE');
        $crossed = $ledger->threshold(self::YEAR, 'en_US');
        self::assertSame(ThresholdState::CROSSED, $crossed->state());
        self::assertSame(0, $crossed->remainingCents());
    }

    public function testAThresholdCrossedLastYearStaysCrossedThisYear(): void
    {
        ConfigQuery::write(OneStopShopThreshold::CONFIG_KEY, '100');
        $this->line($this->invoicedOrder('DE', invoicedOn: (self::YEAR - 1).'-11-15 10:00:00'), 500.0, 1, '19', 'DE');
        $this->line($this->invoicedOrder('DE'), 10.0, 1, '19', 'DE');

        $threshold = (new OneStopShopLedger())->threshold(self::YEAR, 'en_US');

        self::assertSame(1000, $threshold->salesCents);
        self::assertSame(ThresholdState::CROSSED, $threshold->state());
        self::assertSame(0, $threshold->remainingCents());
        self::assertTrue($threshold->isCrossedByLastYearOnly());
        self::assertSame(ThresholdState::BELOW, (new OneStopShopLedger())->threshold(self::YEAR + 2, 'en_US')->state(), 'Two years on, nothing is kept.');
    }

    public function testTheThresholdCountsThePaidOrdersThatHaveNoInvoiceNumber(): void
    {
        ConfigQuery::write(OneStopShopThreshold::CONFIG_KEY, '100');

        foreach ([60.0, 70.0] as $amount) {
            $order = $this->invoicedOrder('DE');
            $order->setInvoiceRef(null)->save();
            $this->line($order, $amount, 1, '19', 'DE');
        }

        $canceled = $this->invoicedOrder('DE');
        $canceled->setInvoiceRef(null)->setStatusId(OrderStatusQuery::create()->findOneByCode(OrderStatus::CODE_CANCELED)->getId())->save();
        $this->line($canceled, 500.0, 1, '19', 'DE');

        $threshold = (new OneStopShopLedger())->threshold(self::YEAR, 'en_US');

        self::assertSame(13000, $threshold->salesCents);
        self::assertSame(ThresholdState::CROSSED, $threshold->state());
        self::assertSame([], $this->read()->totals, 'The return is the journal of the numbered invoices.');
    }

    public function testAnInvalidThresholdFallsBackOnTenThousand(): void
    {
        ConfigQuery::write(OneStopShopThreshold::CONFIG_KEY, 'ten');

        self::assertSame(1000000, OneStopShopThreshold::configuredCents());
    }

    private function read(): OneStopShopReport
    {
        return (new OneStopShopLedger())->read(...$this->period(), locale: 'en_US');
    }

    /**
     * @return array{\DateTimeImmutable, \DateTimeImmutable}
     */
    private function period(): array
    {
        return [new \DateTimeImmutable(self::YEAR.'-03-01 00:00:00'), new \DateTimeImmutable(self::YEAR.'-03-31 23:59:59')];
    }

    /**
     * An invoiced order delivered to a country, invoiced to another when given, that kept the
     * country it was taxed in (the delivery country unless said otherwise; null as before
     * the country was kept).
     */
    private function invoicedOrder(
        string $delivery,
        ?string $invoice = null,
        ?string $taxCountry = 'delivery',
        bool $exempted = false,
        float $discount = 0.0,
        float $postage = 0.0,
        float $postageTax = 0.0,
        string $invoicedOn = self::YEAR.'-03-15 10:00:00',
    ): Order {
        $order = $this->factory->order(null, ['postage' => $postage, 'postageTax' => $postageTax, 'statusCode' => OrderStatus::CODE_PAID]);
        $order
            ->setCurrencyId((int) CurrencyQuery::create()->findOneByByDefault(1)->getId())
            ->setInvoiceRef('OSS-'.$order->getId())
            ->setInvoiceDate(new \DateTime($invoicedOn))
            ->setDiscount((string) $discount)
            ->setTaxCountry('delivery' === $taxCountry ? $delivery : $taxCountry)
            ->save();

        OrderAddressQuery::create()->findPk($order->getDeliveryOrderAddressId())->setCountryId($this->countryOf($delivery)->getId())->save();
        OrderAddressQuery::create()->findPk($order->getInvoiceOrderAddressId())
            ->setCountryId($this->countryOf($invoice ?? $delivery)->getId())
            ->setVatExempted($exempted ? 1 : 0)
            ->save();

        return $order;
    }

    /**
     * A line taxed at a rate for a country, as the order keeps it; without rate, an untaxed
     * line, or a tax kept without rate nor country when its unit tax is given.
     */
    private function line(Order $order, float $unitPrice, int $quantity, ?string $rate, ?string $country, bool $virtual = false, ?float $unitTax = null, ?float $fixedTax = null): void
    {
        $line = (new OrderProduct())
            ->setOrderId($order->getId())
            ->setProductRef('REF-'.uniqid())
            ->setProductSaleElementsRef('PSE-'.uniqid())
            ->setProductSaleElementsId(0)
            ->setTitle('Line')
            ->setQuantity($quantity)
            ->setPrice((string) $unitPrice)
            ->setPromoPrice((string) $unitPrice)
            ->setWasNew(0)
            ->setWasInPromo(0)
            ->setVirtual($virtual ? 1 : 0);
        $line->save();

        $unitTax ??= null !== $rate ? round($unitPrice * (float) $rate / 100, 2) : null;

        if (null === $unitTax) {
            return;
        }

        (new OrderProductTax())
            ->setOrderProductId($line->getId())
            ->setTitle('VAT')
            ->setAmount((string) $unitTax)
            ->setPromoAmount((string) $unitTax)
            ->setTaxRate($rate)
            ->setTaxCountry($country)
            ->save();

        if (null !== $fixedTax) {
            (new OrderProductTax())
                ->setOrderProductId($line->getId())
                ->setTitle('Eco-contribution')
                ->setAmount((string) $fixedTax)
                ->setPromoAmount((string) $fixedTax)
                ->setTaxCountry($country)
                ->save();
        }
    }

    private function postageShare(Order $order, float $untaxed, float $tax, string $rate, string $country): void
    {
        (new OrderPostageTax())
            ->setOrderId($order->getId())
            ->setTitle('Shipping')
            ->setUntaxedAmount((string) $untaxed)
            ->setAmount((string) $tax)
            ->setTaxRate($rate)
            ->setTaxCountry($country)
            ->save();
    }

    private function countryOf(string $isoAlpha2): Country
    {
        return CountryQuery::create()->findOneByIsoalpha2($isoAlpha2)
            ?? throw new \RuntimeException(\sprintf('The country %s is not seeded.', $isoAlpha2));
    }

    /**
     * @return list<string>
     */
    private function described(OneStopShopReport $report): array
    {
        return array_map(static fn (CountryRateTotal $total): string => \sprintf(
            '%s %s %s taxable %d tax %d invoices %d credit notes %d reconstituted %d',
            $total->scope->value,
            $total->country,
            $total->rate,
            $total->taxableCents,
            $total->taxCents,
            $total->invoices,
            $total->creditNotes,
            $total->reconstituted,
        ), $report->totals);
    }

    /**
     * @return list<string>
     */
    private function countriesAndRates(OneStopShopReport $report): array
    {
        $keys = array_map(static fn (CountryRateTotal $total): string => $total->country.' '.$total->rate, $report->totals);
        sort($keys);

        return $keys;
    }
}
