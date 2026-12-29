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

namespace Thelia\Tests\Integration\Domain\Purchasing;

use PHPUnit\Framework\Attributes\DataProvider;
use Propel\Runtime\Propel;
use Thelia\Domain\Order\Service\GiftWrappingLineFactory;
use Thelia\Domain\Order\Service\OrderProductFactory;
use Thelia\Domain\Order\Service\TranslationProvider;
use Thelia\Domain\Order\Service\VirtualProductContext;
use Thelia\Domain\Payment\Enum\PaymentTransactionState;
use Thelia\Domain\Payment\Enum\PaymentTransactionType;
use Thelia\Domain\Pricing\CurrencyConverter;
use Thelia\Domain\Purchasing\Cost\ReferenceCostProvider;
use Thelia\Domain\Purchasing\Enum\MarginGrouping;
use Thelia\Domain\Purchasing\Margin\MarginCalculator;
use Thelia\Domain\Purchasing\Margin\MarginReportRow;
use Thelia\Model\Currency;
use Thelia\Model\Map\ProductSaleElementsTableMap;
use Thelia\Model\Order;
use Thelia\Model\OrderPaymentTransaction;
use Thelia\Model\OrderProduct;
use Thelia\Model\OrderProductTax;
use Thelia\Model\OrderReturn;
use Thelia\Model\OrderReturnLine;
use Thelia\Model\OrderReturnStatusQuery;
use Thelia\Model\ProductI18n;
use Thelia\Model\ProductSaleElements;
use Thelia\Model\TaxRuleI18n;
use Thelia\Test\FixtureFactory;
use Thelia\Test\IntegrationTestCase;
use Thelia\Tests\Support\Order\RecordsStatements;

/**
 * The cost frozen on the order lines, and the margin of an order and of a period.
 */
final class MarginTest extends IntegrationTestCase
{
    use PurchasingFixtures;
    use RecordsStatements;

    private FixtureFactory $factory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->factory = $this->createFixtureFactory();
    }

    public function testTheLineKeepsTheCostOfTheSaleWhenThePurchasePriceChangesAfter(): void
    {
        [$saleElements] = $this->saleElements($this->factory);
        $link = $this->link($this->supplier(), $saleElements, ['price' => '10.000000', 'isMain' => 1]);
        $order = $this->factory->order();

        $line = $this->placeLine($order, $saleElements, '25.000000');
        self::assertSame('10.000000', $line->getUnitCost(), 'The price of the main supplier is the cost when no purchase price is recorded.');

        $link->setPrice('18.000000')->save($this->getPropelConnection());
        $line->reload();

        self::assertSame('10.000000', $line->getUnitCost(), 'The cost frozen on the line does not follow the new purchase price.');
        $margin = (new MarginCalculator())->forOrder((int) $order->getId());
        self::assertSame('15.000000', $margin->margin?->amount);
        self::assertSame('60.00', $margin->margin->markupRate);
        self::assertSame('2.50', $margin->margin->coefficient);
    }

    public function testALineWithoutCostIsLeftOutOfTheMarginAndCountedApart(): void
    {
        [$saleElements] = $this->saleElements($this->factory);
        $order = $this->factory->order();

        $line = $this->placeLine($order, $saleElements, '25.000000');
        $margin = (new MarginCalculator())->forOrder((int) $order->getId());

        self::assertNull($line->getUnitCost(), 'Without purchase price nor supplier price the cost is unknown, not zero.');
        self::assertNull($margin->margin, 'No line with a cost: no margin, never a margin of zero.');
        self::assertSame('0.000000', $margin->cost);
        self::assertSame('25.000000', $margin->revenueWithoutCost);
        self::assertSame(1, $margin->linesWithoutCost);
    }

    public function testThePackCostIsTheSumOfItsComponentsAndUnknownWithoutOneOfThem(): void
    {
        [$first, $second, $priceless] = $this->saleElements($this->factory, 3);
        $supplier = $this->supplier();
        $this->link($supplier, $first, ['price' => '3.000000', 'isMain' => 1]);
        $this->link($supplier, $second, ['price' => '1.500000', 'isMain' => 1]);
        $order = $this->factory->order();

        // Two packs of (2 × first + 1 × second): 2 × (2 × 3 + 1.5) = 15 for the line, 7.5 a pack.
        $pack = $this->placeBundleLine($order, $first, 2.0, [(int) $first->getId() => 4.0, (int) $second->getId() => 2.0]);
        $unknown = $this->placeBundleLine($order, $first, 1.0, [(int) $first->getId() => 1.0, (int) $priceless->getId() => 1.0]);
        $component = (new OrderProductFactory(new TranslationProvider()))->createBundleComponentLine(
            $order,
            $pack,
            $first->getProduct(),
            $first,
            (new ProductI18n())->setTitle('Component'),
            4.0,
            new VirtualProductContext(false, false, null),
            $this->connection(),
        );

        self::assertSame('7.500000', $pack->getUnitCost());
        self::assertNull($unknown->getUnitCost(), 'A component without cost makes the cost of the pack unknown.');
        self::assertNull($component->getUnitCost(), 'The component line carries no cost: the pack line already counts it.');
        self::assertNull((new ReferenceCostProvider(new CurrencyConverter()))->forComposition([]));

        // The costs read once for the whole order give the same pack cost, without a read per line.
        $knownCosts = (new OrderProductFactory(new TranslationProvider()))->costsOf([(int) $first->getId(), (int) $second->getId(), (int) $priceless->getId()]);
        self::assertSame('7.500000', $this->placeBundleLine($order, $first, 2.0, [(int) $first->getId() => 4.0, (int) $second->getId() => 2.0], $knownCosts)->getUnitCost());
        self::assertNull($this->placeBundleLine($order, $first, 1.0, [(int) $first->getId() => 1.0, (int) $priceless->getId() => 1.0], $knownCosts)->getUnitCost());
    }

    public function testAGiftWrappingLineHasNoCostAndStaysOutOfTheMargin(): void
    {
        $order = $this->factory->order();
        /** @var GiftWrappingLineFactory $wrappings */
        $wrappings = $this->getService(GiftWrappingLineFactory::class);

        $line = $wrappings->createFrozen($order, [
            'code' => 'WRAP',
            'title' => 'Wrapping',
            'description' => null,
            'price' => '4.000000',
            'tax_rule_title' => null,
            'tax_rule_description' => null,
            'taxes' => [],
        ], $this->connection());

        self::assertNull($line->getUnitCost());
        $margin = (new MarginCalculator())->forOrder((int) $order->getId());
        self::assertSame(0, $margin->linesWithoutCost, 'A service is left out like the postage, not counted as a line without cost.');
        self::assertSame('0.000000', $margin->revenueWithoutCost);
    }

    public function testTheOrderDiscountIsSharedOverTheLinesAndThePostageLeftOut(): void
    {
        $order = $this->factory->order(null, ['postage' => 7]);
        $this->line($order, '25.000000', 1.0, '10.000000');
        $this->line($order, '25.000000', 1.0, null);
        // 10 % of 50: each line carries 2.50 of it.
        $order->setDiscount('5.000000')->save($this->getPropelConnection());

        $margin = (new MarginCalculator())->forOrder((int) $order->getId());

        self::assertSame('22.500000', $margin->revenue);
        self::assertSame('10.000000', $margin->cost);
        self::assertSame('12.500000', $margin->margin?->amount);
        self::assertSame('22.500000', $margin->revenueWithoutCost);
        self::assertSame(1, $margin->linesWithoutCost);
    }

    public function testARefundLowersTheRevenueAndASettledResellableReturnTakesItsCostOff(): void
    {
        $order = $this->factory->order(null, ['statusCode' => 'sent']);
        $line = $this->line($order, '25.000000', 2.0, '10.000000');
        $before = (new MarginCalculator())->forOrder((int) $order->getId());

        $this->returnOf($order, $line, 1.0, 'received', resellable: true);
        $received = (new MarginCalculator())->forOrder((int) $order->getId());

        $this->returnOf($order, $line, 1.0, 'settled', resellable: false);
        $settledNotResellable = (new MarginCalculator())->forOrder((int) $order->getId());

        $this->returnOf($order, $line, 1.0, 'settled', resellable: true);
        $settled = (new MarginCalculator())->forOrder((int) $order->getId());

        self::assertSame('30.000000', $before->margin?->amount);
        self::assertSame('50.000000', $received->revenue, 'A return not yet settled refunds nothing.');
        self::assertSame('20.000000', $received->cost, 'A return received but not settled moves nothing: the cost stays.');
        self::assertSame('25.000000', $settledNotResellable->revenue, 'The settled return refunds its line.');
        self::assertSame('20.000000', $settledNotResellable->cost, 'An article not resellable keeps its cost.');
        self::assertSame('0.000000', $settled->revenue, 'Two settled returns refund both articles.');
        self::assertSame('10.000000', $settled->cost, 'The settled resellable article back in stock takes its cost off.');
    }

    public function testAnExchangeKeepsTheCostOfAResellableArticleBack(): void
    {
        $order = $this->factory->order(null, ['statusCode' => 'sent']);
        $line = $this->line($order, '25.000000', 1.0, '10.000000');
        $this->returnOf($order, $line, 1.0, 'settled', resellable: true, resolution: OrderReturn::RESOLUTION_EXCHANGE);

        $margin = (new MarginCalculator())->forOrder((int) $order->getId());

        self::assertSame('25.000000', $margin->revenue, 'An exchange refunds nothing.');
        self::assertSame('10.000000', $margin->cost, 'The exchanged article went out again: its cost stays.');
    }

    public function testAnExchangeRefundsNothingAndARefundedOrderRefundsEverything(): void
    {
        $exchanged = $this->factory->order(null, ['statusCode' => 'sent']);
        $line = $this->line($exchanged, '25.000000', 1.0, '10.000000');
        $this->returnOf($exchanged, $line, 1.0, 'settled', resellable: false, resolution: OrderReturn::RESOLUTION_EXCHANGE);

        $refunded = $this->factory->order(null, ['statusCode' => 'refunded']);
        $this->line($refunded, '25.000000', 1.0, '10.000000');

        self::assertSame('25.000000', (new MarginCalculator())->forOrder((int) $exchanged->getId())->revenue);
        $refundedMargin = (new MarginCalculator())->forOrder((int) $refunded->getId());
        self::assertSame('0.000000', $refundedMargin->revenue);
        self::assertSame('-10.000000', $refundedMargin->margin?->amount);
        self::assertNull($refundedMargin->margin->markupRate, 'No revenue: no markup rate, never a division by zero.');
    }

    public function testAGoodwillRefundOutsideThePaymentProviderLowersTheRevenueExcludingTaxes(): void
    {
        $order = $this->factory->order(null, ['statusCode' => 'sent']);
        $this->taxedLine($order);

        $this->paymentRefund($order, '6.000000');
        $this->paymentRefund($order, '9.000000', PaymentTransactionState::FAILED);
        $this->paymentRefund($order, '7.000000', type: PaymentTransactionType::CAPTURE);
        $margin = (new MarginCalculator())->forOrder((int) $order->getId());

        // 6 taxes included at 20 % is 5 excluding taxes; a failed refund and a capture move no revenue.
        self::assertSame('95.000000', $margin->revenue);
        self::assertSame('55.000000', $margin->margin?->amount);
    }

    public function testARefundOfTheJournalIsSharedBetweenTheGoodsAndThePostageByTheirShareOfTheTotal(): void
    {
        $order = $this->factory->order(null, ['statusCode' => 'sent', 'postage' => '9.900000']);
        $this->line22AndAHalf($order);

        $this->paymentRefund($order, '9.900000');
        $margin = (new MarginCalculator())->forOrder((int) $order->getId());

        // 27 of goods and 9.90 of postage: the goods carry 9.90 * 27 / 36.90 taxes included, 6.036585 excluding taxes.
        self::assertSame('16.463415', $margin->revenue);
    }

    public function testARefundOfTheWholeOrderNeverTakesTheRevenueOfTheGoodsBelowZero(): void
    {
        $order = $this->factory->order(null, ['statusCode' => 'sent', 'postage' => '9.900000']);
        $this->line22AndAHalf($order);
        $this->paymentRefund($order, '36.900000');

        self::assertSame('0.000000', (new MarginCalculator())->forOrder((int) $order->getId())->revenue);

        $this->paymentRefund($order, '20.000000');

        self::assertSame('0.000000', (new MarginCalculator())->forOrder((int) $order->getId())->revenue, 'More refunded than the order total is capped at the goods.');
    }

    public function testASettledReturnAloneLowersTheRevenueOnceAndWritesNoRefundOfTheJournal(): void
    {
        $order = $this->factory->order(null, ['statusCode' => 'sent']);
        $line = $this->taxedLine($order);
        $this->returnOf($order, $line, 1.0, 'settled', resellable: false);

        $margin = (new MarginCalculator())->forOrder((int) $order->getId());

        self::assertSame('50.000000', $margin->revenue);
        self::assertSame('40.000000', $margin->cost);
    }

    public function testAGoodwillRefundAndASettledReturnOnTheSameOrderBothLowerTheRevenue(): void
    {
        $order = $this->factory->order(null, ['statusCode' => 'sent']);
        $line = $this->taxedLine($order);
        $this->returnOf($order, $line, 1.0, 'settled', resellable: false);
        $this->paymentRefund($order, '6.000000');

        $margin = (new MarginCalculator())->forOrder((int) $order->getId());

        self::assertSame('45.000000', $margin->revenue, '50 left after the return, 5 excluding taxes off for the gesture.');
    }

    public function testTheRefundOfASettledReturnRecordedInTheJournalLowersTheRevenueOnce(): void
    {
        $order = $this->factory->order(null, ['statusCode' => 'sent']);
        $line = $this->taxedLine($order);
        $this->returnOf($order, $line, 1.0, 'settled', resellable: true, refundAmount: '60.000000');
        $calculator = new MarginCalculator();

        $this->paymentRefund($order, '60.000000');
        $refunded = $calculator->forOrder((int) $order->getId());
        $this->paymentRefund($order, '6.000000');
        $withAGesture = $calculator->forOrder((int) $order->getId());

        self::assertSame('50.000000', $refunded->revenue, 'One article sold 50 is left.');
        self::assertSame('30.000000', $refunded->margin?->amount);
        self::assertSame('45.000000', $withAGesture->revenue, 'What the journal gives back beyond the return is a gesture: 5 excluding taxes.');
    }

    public function testAReturnNotYetSettledOrExchangedLeavesTheRefundsOfTheJournalAlone(): void
    {
        $order = $this->factory->order(null, ['statusCode' => 'sent']);
        $line = $this->taxedLine($order);
        $this->returnOf($order, $line, 1.0, 'received', resellable: true, refundAmount: '60.000000');
        $this->returnOf($order, $line, 1.0, 'settled', resellable: true, resolution: OrderReturn::RESOLUTION_EXCHANGE, refundAmount: '60.000000');
        $this->paymentRefund($order, '60.000000');

        self::assertSame('50.000000', (new MarginCalculator())->forOrder((int) $order->getId())->revenue);
    }

    public function testAnOrderPaidAgainAfterItsWholeRefundCountsItsRevenueAgain(): void
    {
        $order = $this->factory->order(null, ['statusCode' => 'paid']);
        $this->taxedLine($order);
        $calculator = new MarginCalculator();

        $this->paymentRefund($order, '120.000000', type: PaymentTransactionType::CAPTURE);
        $this->paymentRefund($order, '6.000000');
        self::assertSame('95.000000', $calculator->forOrder((int) $order->getId())->revenue);

        $this->paymentRefund($order, '114.000000');
        self::assertSame('0.000000', $calculator->forOrder((int) $order->getId())->revenue);

        $this->paymentRefund($order, '120.000000', type: PaymentTransactionType::CAPTURE);
        self::assertSame('100.000000', $calculator->forOrder((int) $order->getId())->revenue, 'What was given back was collected again.');

        $this->paymentRefund($order, '12.000000');
        self::assertSame('90.000000', $calculator->forOrder((int) $order->getId())->revenue, 'A refund made since still counts.');
    }

    public function testARefundedOrderIsNotLoweredASecondTimeByItsJournal(): void
    {
        $order = $this->factory->order(null, ['statusCode' => 'refunded']);
        $this->taxedLine($order);
        $this->paymentRefund($order, '120.000000');

        self::assertSame('0.000000', (new MarginCalculator())->forOrder((int) $order->getId())->revenue);
    }

    public function testTheReportKeepsTheGoodwillRefundsAndStaysTheSumOfItsOrders(): void
    {
        $category = $this->factory->category();
        $product = $this->factory->product($category, $this->factory->taxRule(), $this->factory->currency());
        $from = new \DateTimeImmutable('2032-03-01 00:00:00');
        $to = new \DateTimeImmutable('2032-03-31 23:59:59');
        $first = $this->datedOrder('2032-03-05 10:00:00', 'paid');
        $this->taxedLine($first, $product->getRef());
        $this->paymentRefund($first, '6.000000');
        $second = $this->datedOrder('2032-03-06 10:00:00', 'paid');
        $secondLine = $this->taxedLine($second, $product->getRef());
        $this->returnOf($second, $secondLine, 1.0, 'settled', resellable: true);
        $this->paymentRefund($second, '12.000000');

        $row = $this->rowOf((new MarginCalculator())->report($from, $to, MarginGrouping::Category, null), (int) $category->getId());
        $calculator = new MarginCalculator();
        $sumOfOrders = 0;

        foreach ([$first, $second] as $order) {
            $sumOfOrders += (int) round((float) $calculator->forOrder((int) $order->getId())->margin->amount * 1000000);
        }

        // first: 100 − 5 − 40 = 55; second: (50 − 10) revenue, one article back in stock: 40 − 20 = 20.
        self::assertSame('75.000000', $row->margin?->amount);
        self::assertSame('135.000000', $row->revenue);
        self::assertSame($sumOfOrders, (int) round((float) $row->margin->amount * 1000000));
    }

    /**
     * @return iterable<string, array{float, string, string}> the rate, a price, what it is worth
     */
    public static function exchangeRates(): iterable
    {
        yield 'a rate near one' => [1.1, '1100000.000000', '1000000.000000'];
        yield 'a very weak rate' => [0.0000351, '35.100000', '1000000.000000'];
        yield 'a weak rate of five digits' => [0.0061234, '6123.400000', '1000000.000000'];
        yield 'a strong rate, read back as 16543.2' => [16543.21, '16543200.000000', '1000.000000'];
        yield 'a quotient in tens of millions' => [0.0000351, '1000.000000', '28490028.490028'];
    }

    #[DataProvider('exchangeRates')]
    public function testAForeignOrderIsBroughtBackToTheShopCurrencyAtItsRate(float $rate, string $price, string $worth): void
    {
        $foreign = $this->factory->currency(['code' => 'XTS', 'rate' => $rate]);
        $order = $this->factory->order();
        $order->setCurrencyId((int) $foreign->getId())->setCurrencyRate($rate)->save($this->getPropelConnection());
        $this->line($order, $price, 1.0, '10.000000');

        self::assertSame($worth, (new MarginCalculator())->forOrder((int) $order->getId())->revenue);
    }

    public function testTheRateOfAWeakDefaultCurrencyIsReadWhole(): void
    {
        $default = Currency::getDefaultCurrency();
        $default->setRate(0.0000351)->save($this->getPropelConnection());
        $foreign = $this->factory->currency(['code' => 'XTS', 'rate' => 1.0]);
        $order = $this->factory->order();
        $order->setCurrencyId((int) $foreign->getId())->setCurrencyRate(1.0)->save($this->getPropelConnection());
        $this->line($order, '1000000.000000', 1.0, '10.000000');

        self::assertSame('35.100000', (new MarginCalculator())->forOrder((int) $order->getId())->revenue);
    }

    public function testTheReportOfThePeriodIsTheSumOfItsPaidOrdersOnly(): void
    {
        $category = $this->factory->category();
        $product = $this->factory->product($category, $this->factory->taxRule(), $this->factory->currency());
        $from = new \DateTimeImmutable('2031-03-01 00:00:00');
        $to = new \DateTimeImmutable('2031-03-31 23:59:59');

        $first = $this->datedOrder('2031-03-05 10:00:00', 'paid');
        $this->line($first, '25.000000', 1.0, '10.000000', $product->getRef());
        $this->line($first, '20.000000', 1.0, null, $product->getRef());
        $second = $this->datedOrder('2031-03-20 10:00:00', 'processing');
        $this->line($second, '40.000000', 2.0, '12.000000', $product->getRef());
        $second->setDiscount('8.000000')->save($this->getPropelConnection());
        $cancelled = $this->datedOrder('2031-03-21 10:00:00', 'canceled');
        $this->line($cancelled, '99.000000', 1.0, '1.000000', $product->getRef());
        $notPaid = $this->datedOrder('2031-03-22 10:00:00', 'not_paid');
        $this->line($notPaid, '99.000000', 1.0, '1.000000', $product->getRef());
        $refunded = $this->datedOrder('2031-03-23 10:00:00', 'refunded');
        $this->line($refunded, '99.000000', 1.0, '1.000000', $product->getRef());
        $outside = $this->datedOrder('2031-04-01 10:00:00', 'paid');
        $this->line($outside, '99.000000', 1.0, '1.000000', $product->getRef());

        $rows = (new MarginCalculator())->report($from, $to, MarginGrouping::Category, null);
        $row = $this->rowOf($rows, (int) $category->getId());
        $calculator = new MarginCalculator();
        $sumOfOrders = 0.0;

        foreach ([$first, $second] as $order) {
            $sumOfOrders += (float) ($calculator->forOrder((int) $order->getId())->margin->amount ?? 0);
        }

        // first: 25 − 10 = 15 (the 20 without cost apart); second: 80 − 8 of discount − 24 = 48.
        self::assertSame('63.000000', $row->margin?->amount);
        self::assertEqualsWithDelta($sumOfOrders, (float) $row->margin->amount, 0.000001);
        self::assertSame('20.000000', $row->revenueWithoutCost);
        self::assertSame('17.09', $row->shareWithoutCost(), '20 of the 117 sold, discount deducted, had no known cost.');
    }

    /**
     * The amounts of an order and of a line are read several times each: merged into the query
     * that reads them, they would be computed at each reading, ten times slower over a year.
     */
    public function testTheReportComputesTheAmountsOfAnOrderAndOfALineOnce(): void
    {
        $statements = $this->statementsDuring(static fn (): array => (new MarginCalculator())->report(new \DateTimeImmutable('2031-05-01 00:00:00'), new \DateTimeImmutable('2031-05-31 23:59:59'), MarginGrouping::Product));
        $reports = array_values(array_filter($statements, static fn (string $statement): bool => str_contains($statement, 'margin_figure')));
        self::assertCount(1, $reports);

        // MySQL refuses to compare a date with anything but a date.
        $query = preg_replace(['/:(?:from|to)\b/', '/:[a-z]\w*/'], ["'2031-05-01 00:00:00'", "'1'"], $reports[0]);
        $plan = $this->getPropelConnection()->prepare('EXPLAIN '.$query);
        $plan->execute();
        $tables = array_column($plan->fetchAll(\PDO::FETCH_ASSOC), 'table');

        // One for the orders, one for their lines. MySQL lists one more.
        self::assertGreaterThanOrEqual(2, \count(array_filter($tables, static fn (?string $table): bool => str_starts_with((string) $table, '<derived'))), implode(', ', $tables));
    }

    public function testTheReportGroupsByProductAndByMainSupplier(): void
    {
        [$saleElements] = $this->saleElements($this->factory);
        $supplier = $this->supplier(['name' => 'Textiles Martin']);
        $this->link($supplier, $saleElements, ['price' => '10.000000', 'isMain' => 1]);
        $order = $this->datedOrder('2031-05-05 10:00:00', 'paid');
        $this->placeLine($order, $saleElements, '25.000000');
        $from = new \DateTimeImmutable('2031-05-01 00:00:00');
        $to = new \DateTimeImmutable('2031-05-31 23:59:59');

        $bySupplier = $this->rowOf((new MarginCalculator())->report($from, $to, MarginGrouping::Supplier), (int) $supplier->getId());
        $byProduct = (new MarginCalculator())->report($from, $to, MarginGrouping::Product);

        self::assertSame('Textiles Martin', $bySupplier->label);
        self::assertSame('15.000000', $bySupplier->margin?->amount);
        self::assertCount(1, $byProduct);
        self::assertSame($saleElements->getProduct()->getRef(), $byProduct[0]->reference);
        self::assertSame('15.000000', $byProduct[0]->margin?->amount);
    }

    public function testTheReportFollowsTheSaleUnitsOfTheAdministrator(): void
    {
        $saleUnit = $this->factory->saleUnit();
        $order = $this->datedOrder('2031-06-05 10:00:00', 'paid');
        $this->line($order, '25.000000', 1.0, '10.000000');
        $from = new \DateTimeImmutable('2031-06-01 00:00:00');
        $to = new \DateTimeImmutable('2031-06-30 23:59:59');

        self::assertCount(1, (new MarginCalculator())->report($from, $to, MarginGrouping::Product, null));
        self::assertSame([], (new MarginCalculator())->report($from, $to, MarginGrouping::Product, [(int) $saleUnit->getId()]), 'A national order is outside a sale unit.');
    }

    private function connection(): \Propel\Runtime\Connection\ConnectionInterface
    {
        return Propel::getWriteConnection(ProductSaleElementsTableMap::DATABASE_NAME);
    }

    private function placeLine(Order $order, ProductSaleElements $saleElements, string $price): OrderProduct
    {
        $product = $saleElements->getProduct();
        $cartItem = $this->factory->cartItem($this->factory->cart(), $product, $saleElements);
        $cartItem->setPrice($price)->setPromoPrice($price)->setPromo(0)->setQuantity(1)->save($this->getPropelConnection());

        return (new OrderProductFactory(new TranslationProvider()))->createOrderProduct(
            $order,
            $product,
            $saleElements,
            (new ProductI18n())->setTitle('Sold product'),
            $cartItem,
            new VirtualProductContext(false, false, null),
            new TaxRuleI18n(),
            $this->connection(),
        );
    }

    /**
     * @param array<int, float>            $componentQuantities
     * @param array<int, string|null>|null $knownCosts
     */
    private function placeBundleLine(Order $order, ProductSaleElements $saleElements, float $packs, array $componentQuantities, ?array $knownCosts = null): OrderProduct
    {
        $product = $saleElements->getProduct();
        $cartItem = $this->factory->cartItem($this->factory->cart(), $product, $saleElements);
        $cartItem->setQuantity($packs)->save($this->getPropelConnection());

        return (new OrderProductFactory(new TranslationProvider()))->createBundleLine(
            $order,
            $product,
            $saleElements,
            (new ProductI18n())->setTitle('Pack'),
            $cartItem,
            new VirtualProductContext(false, false, null),
            new TaxRuleI18n(),
            $this->connection(),
            componentQuantities: $componentQuantities,
            knownCosts: $knownCosts,
        );
    }

    private function line(Order $order, string $price, float $quantity, ?string $unitCost, ?string $productRef = null): OrderProduct
    {
        $overrides = ['price' => $price, 'promoPrice' => $price, 'quantity' => $quantity];

        if (null !== $productRef) {
            $overrides['productRef'] = $productRef;
        }

        $line = $this->factory->orderProduct($order, $overrides);
        $line->setUnitCost($unitCost)->save($this->getPropelConnection());

        return $line;
    }

    /**
     * Two articles at 50 excluding taxes with 10 of taxes each (20 %), cost 20 each: 100 net, 120 taxes included.
     */
    private function taxedLine(Order $order, ?string $productRef = null): OrderProduct
    {
        $line = $this->line($order, '50.000000', 2.0, '20.000000', $productRef);
        (new OrderProductTax())
            ->setOrderProductId($line->getId())
            ->setTitle('VAT 20 %')
            ->setAmount('10.000000')
            ->setPromoAmount('10.000000')
            ->save($this->getPropelConnection());

        return $line;
    }

    /**
     * One article at 22.50 excluding taxes with 4.50 of taxes (20 %): 27 taxes included, cost 10.
     */
    private function line22AndAHalf(Order $order): OrderProduct
    {
        $line = $this->line($order, '22.500000', 1.0, '10.000000');
        (new OrderProductTax())
            ->setOrderProductId($line->getId())
            ->setTitle('VAT 20 %')
            ->setAmount('4.500000')
            ->setPromoAmount('4.500000')
            ->save($this->getPropelConnection());

        return $line;
    }

    private function paymentRefund(Order $order, string $amount, PaymentTransactionState $state = PaymentTransactionState::SUCCEEDED, PaymentTransactionType $type = PaymentTransactionType::REFUND): void
    {
        (new OrderPaymentTransaction())
            ->setOrderId($order->getId())
            ->setType($type->value)
            ->setState($state->value)
            ->setAmount($amount)
            ->setCurrencyId($order->getCurrencyId())
            ->setPspReference(uniqid('goodwill', false))
            ->setActorType('admin')
            ->save($this->getPropelConnection());
    }

    private function datedOrder(string $createdAt, string $statusCode): Order
    {
        $order = $this->factory->order(null, ['statusCode' => $statusCode]);
        $order->setCreatedAt($createdAt)->save($this->getPropelConnection());

        return $order;
    }

    private function returnOf(Order $order, OrderProduct $line, float $quantity, string $statusCode, bool $resellable, string $resolution = OrderReturn::RESOLUTION_REFUND, string $refundAmount = '0.000000'): void
    {
        $status = OrderReturnStatusQuery::create()->findOneByCode($statusCode) ?? throw new \RuntimeException('Missing return status '.$statusCode);
        $return = new OrderReturn();
        $return
            ->setRef(uniqid('RET', false))
            ->setOrderId($order->getId())
            ->setCustomerId($order->getCustomerId())
            ->setStatusId($status->getId())
            ->setExpectedResolution($resolution)
            ->setRefundAmount($refundAmount)
            ->save($this->getPropelConnection());

        (new OrderReturnLine())
            ->setOrderReturnId($return->getId())
            ->setOrderProductId($line->getId())
            ->setProductSaleElementsId($line->getProductSaleElementsId())
            ->setQuantity($quantity)
            ->setQuantityReceived($quantity)
            ->setResellable($resellable)
            ->save($this->getPropelConnection());
    }

    /**
     * @param list<MarginReportRow> $rows
     */
    private function rowOf(array $rows, int $key): MarginReportRow
    {
        foreach ($rows as $row) {
            if ($row->key === $key) {
                return $row;
            }
        }

        self::fail('No report row for the key '.$key.'.');
    }
}
