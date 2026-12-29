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

namespace Thelia\Tests\Integration\Domain\Taxation\TaxEngine;

use PHPUnit\Framework\Attributes\DataProvider;
use Thelia\Domain\Taxation\TaxEngine\Calculator;
use Thelia\Domain\Taxation\TaxEngine\Exception\TaxEngineException;
use Thelia\Domain\Taxation\TaxEngine\OrderProductTaxCollection;
use Thelia\Domain\Taxation\TaxEngine\TaxType\FixAmountTaxType;
use Thelia\Model\Cart;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Country;
use Thelia\Model\Lang;
use Thelia\Model\Order;
use Thelia\Model\OrderProduct;
use Thelia\Model\OrderProductTax;
use Thelia\Model\Product;
use Thelia\Model\Tax;
use Thelia\Model\TaxI18n;
use Thelia\Model\TaxI18nQuery;
use Thelia\Model\TaxRule;
use Thelia\Model\TaxRuleCountry;
use Thelia\Test\IntegrationTestCase;
use Thelia\Test\Trait\ForgetsPooledModels;
use Thelia\Test\Trait\RecordsSqlQueries;

final class CalculatorTest extends IntegrationTestCase
{
    use ForgetsPooledModels;
    use RecordsSqlQueries;

    public function testTaxesOfTheSamePositionAreAllComputedOnTheUntaxedPrice(): void
    {
        $country = $this->country();
        $calculator = (new Calculator())->load(
            $this->productTaxedBy($country, [1 => [$this->percentTax('10'), $this->percentTax('5')]]),
            $country,
        );
        self::assertEqualsWithDelta(115.0, $calculator->getTaxedPrice(100.0), 0.0001);
        self::assertEqualsWithDelta(100.0, $calculator->getUntaxedPrice(115.0), 0.0001);
    }

    public function testEachTaxAppliedIsListedWithItsTitleAndItsAmountInAFreshCollection(): void
    {
        $country = $this->country();
        $calculator = (new Calculator())->load(
            $this->productTaxedBy($country, [1 => [$this->percentTax('10'), $this->percentTax('5')]]),
            $country,
        );

        $taxes = new OrderProductTaxCollection();
        $taxes->addTax((new OrderProductTax())->setTitle('Left over from another line')->setAmount('99'));

        self::assertEqualsWithDelta(115.0, $calculator->getTaxedPrice(100.0, $taxes, 'en_US'), 0.0001);

        $listed = [];
        foreach ($taxes as $tax) {
            $listed[] = [$tax->getTitle(), round((float) $tax->getAmount(), 4)];
        }
        sort($listed);
        self::assertSame([['VAT 10', 10.0], ['VAT 5', 5.0]], $listed);
    }

    public function testATaxTranslatedWithoutATitleIsListedUnderItsTitleInTheDefaultLanguage(): void
    {
        $country = $this->country();
        $defaultLocale = (string) Lang::getDefaultLanguage()->getLocale();
        $tax = $this->percentTax('10');
        $tax->setLocale($defaultLocale)->setTitle('Default VAT')->save($this->getPropelConnection());
        $this->untitledTranslation($tax, 'it_IT');

        self::assertSame(['Default VAT'], $this->titlesListedIn('it_IT', $country, $tax));
    }

    public function testATaxWithoutATitleInTheDefaultLanguageEitherIsListedUnderATitleItHas(): void
    {
        $country = $this->country();
        $tax = $this->percentTax('10');
        TaxI18nQuery::create()->filterById($tax->getId())->delete($this->getPropelConnection());
        $this->untitledTranslation($tax, 'it_IT');
        $this->untitledTranslation($tax, (string) Lang::getDefaultLanguage()->getLocale());
        self::assertSame(['DEFAULT TITLE'], $this->titlesListedIn('it_IT', $country, $tax));

        (new TaxI18n())->setId($tax->getId())->setLocale('es_ES')->setTitle('IVA')->save($this->getPropelConnection());
        self::assertSame(['IVA'], $this->titlesListedIn('it_IT', $country, $tax));
    }

    public function testTheTitlesOfTheTaxesAreReadOnceHoweverManyLinesAreListed(): void
    {
        $country = $this->country();
        $calculator = (new Calculator())->load(
            $this->productTaxedBy($country, [1 => [$this->percentTax('10'), $this->percentTax('5')]]),
            $country,
        );

        $statements = $this->recordSqlQueriesWithoutPooledModels(static function () use ($calculator): void {
            for ($line = 0; $line < 10; ++$line) {
                $taxes = new OrderProductTaxCollection();
                $calculator->getTaxedPrice(100.0, $taxes, 'en_US');
            }
        });

        $titleReads = array_filter($statements, static fn (string $sql): bool => str_contains($sql, 'tax_i18n'));

        self::assertCount(2, $titleReads, 'One read per tax, not one per tax and per line.');
    }

    public function testNoTaxCollectionIsBuiltForACallerThatAskedForNone(): void
    {
        $country = $this->country();
        $calculator = (new Calculator())->load($this->productTaxedBy($country, [1 => [$this->percentTax('10')]]), $country);

        $noCollectionAsked = null;
        $calculator->getTaxedPrice(100.0, $noCollectionAsked);

        self::assertNull($noCollectionAsked);
    }

    public function testATaxOfALaterPositionIsComputedOnThePriceTheEarlierOnesAlreadyTaxed(): void
    {
        $country = $this->country();
        $calculator = (new Calculator())->load(
            $this->productTaxedBy($country, [1 => [$this->percentTax('10')], 2 => [$this->percentTax('10')]]),
            $country,
        );

        self::assertEqualsWithDelta(121.0, $calculator->getTaxedPrice(100.0), 0.0001);
        self::assertEqualsWithDelta(100.0, $calculator->getUntaxedPrice(121.0), 0.0001);
    }

    public function testABatchIsTaxedAsEachAmountWouldBeOnItsOwn(): void
    {
        $country = $this->country();
        // Two rates of one type: the type service is shared, each tax keeps its own rate.
        $calculator = (new Calculator())->load(
            $this->productTaxedBy($country, [
                1 => [$this->percentTax('10'), $this->percentTax('5')],
                2 => [$this->percentTax('20'), $this->constantTax('3')],
            ]),
            $country,
        );
        $untaxed = ['first' => 100.0, 7 => 19.99, 'third' => 0.0];

        $oneByOne = array_map(static fn (float $amount): float => (float) $calculator->getTaxedPrice($amount), $untaxed);
        $batch = array_map(floatval(...), $calculator->getTaxedPrices($untaxed));

        self::assertSame($oneByOne, $batch);
        self::assertEqualsWithDelta(141.0, $batch['first'], 0.0001);
    }

    public function testAConstantAmountIsAddedToThePriceAndTakenOffItAgain(): void
    {
        $country = $this->country();
        $calculator = (new Calculator())->load(
            $this->productTaxedBy($country, [1 => [$this->constantTax('5')]]),
            $country,
        );

        self::assertEqualsWithDelta(105.0, $calculator->getTaxedPrice(100.0), 0.0001);
        self::assertEqualsWithDelta(100.0, $calculator->getUntaxedPrice(105.0), 0.0001);
    }

    public function testAConstantAmountOfALaterPositionIsTakenOffBeforeTheEarlierRates(): void
    {
        $country = $this->country();
        $calculator = (new Calculator())->load(
            $this->productTaxedBy($country, [1 => [$this->percentTax('10')], 2 => [$this->constantTax('5')]]),
            $country,
        );

        self::assertEqualsWithDelta(115.0, $calculator->getTaxedPrice(100.0), 0.0001);
        self::assertEqualsWithDelta(100.0, $calculator->getUntaxedPrice(115.0), 0.0001);
    }

    public function testTheTaxAmountIsFoundFromEitherSideOfThePrice(): void
    {
        $country = $this->country();
        $calculator = (new Calculator())->load($this->productTaxedBy($country, [1 => [$this->percentTax('10')]]), $country);

        self::assertEqualsWithDelta(10.0, $calculator->getTaxAmountFromUntaxedPrice(100.0), 0.0001);
        self::assertEqualsWithDelta(10.0, $calculator->getTaxAmountFromTaxedPrice(110.0), 0.0001);
    }

    public function testConstantAmountsOfTheSamePositionAddUp(): void
    {
        $country = $this->country();
        $calculator = (new Calculator())->load(
            $this->productTaxedBy($country, [1 => [$this->constantTax('5'), $this->constantTax('3')]]),
            $country,
        );

        self::assertEqualsWithDelta(108.0, $calculator->getTaxedPrice(100.0), 0.0001);
        self::assertEqualsWithDelta(100.0, $calculator->getUntaxedPrice(108.0), 0.0001);
    }

    /**
     * @return iterable<string, array{\Closure(Calculator): mixed, int}>
     */
    public static function callsMissingWhatTheyNeed(): iterable
    {
        $product = static fn (): Product => (new Product())->setId(1);
        $country = static fn (): Country => (new Country())->setId(1);
        $taxRule = static fn (): TaxRule => (new TaxRule())->setId(1);

        yield 'load, product never saved' => [
            static fn (Calculator $calculator): Calculator => $calculator->load(new Product(), $country()),
            TaxEngineException::UNDEFINED_PRODUCT,
        ];
        yield 'load, country never saved' => [
            static fn (Calculator $calculator): Calculator => $calculator->load($product(), new Country()),
            TaxEngineException::UNDEFINED_COUNTRY,
        ];
        yield 'loadTaxRule, tax rule never saved' => [
            static fn (Calculator $calculator): Calculator => $calculator->loadTaxRule(new TaxRule(), $country(), $product()),
            TaxEngineException::UNDEFINED_TAX_RULE,
        ];
        yield 'loadTaxRule, country never saved' => [
            static fn (Calculator $calculator): Calculator => $calculator->loadTaxRule($taxRule(), new Country(), $product()),
            TaxEngineException::UNDEFINED_COUNTRY,
        ];
        yield 'loadTaxRule, product never saved' => [
            static fn (Calculator $calculator): Calculator => $calculator->loadTaxRule($taxRule(), $country(), new Product()),
            TaxEngineException::UNDEFINED_PRODUCT,
        ];
        yield 'loadTaxRuleWithoutCountry, tax rule never saved' => [
            static fn (Calculator $calculator): Calculator => $calculator->loadTaxRuleWithoutCountry(new TaxRule(), $product()),
            TaxEngineException::UNDEFINED_TAX_RULE,
        ];
        yield 'loadTaxRuleWithoutCountry, product never saved' => [
            static fn (Calculator $calculator): Calculator => $calculator->loadTaxRuleWithoutCountry($taxRule(), new Product()),
            TaxEngineException::UNDEFINED_PRODUCT,
        ];
        yield 'loadTaxRuleWithoutProduct, tax rule never saved' => [
            static fn (Calculator $calculator): Calculator => $calculator->loadTaxRuleWithoutProduct(new TaxRule(), $country()),
            TaxEngineException::UNDEFINED_TAX_RULE,
        ];
        yield 'loadTaxRuleWithoutProduct, country never saved' => [
            static fn (Calculator $calculator): Calculator => $calculator->loadTaxRuleWithoutProduct($taxRule(), new Country()),
            TaxEngineException::UNDEFINED_COUNTRY,
        ];
        yield 'getTaxedPrice, nothing loaded' => [
            static fn (Calculator $calculator) => $calculator->getTaxedPrice(100.0),
            TaxEngineException::UNDEFINED_TAX_RULES_COLLECTION,
        ];
        yield 'getUntaxedPrice, nothing loaded' => [
            static fn (Calculator $calculator) => $calculator->getUntaxedPrice(100.0),
            TaxEngineException::UNDEFINED_TAX_RULES_COLLECTION,
        ];
    }

    /**
     * @param \Closure(Calculator): mixed $call
     */
    #[DataProvider('callsMissingWhatTheyNeed')]
    public function testACallMissingWhatItNeedsIsRefused(\Closure $call, int $expectedCode): void
    {
        $this->expectException(TaxEngineException::class);
        $this->expectExceptionCode($expectedCode);

        $call(new Calculator());
    }

    public function testALoadingWithoutCountryThatFailsForgetsTheRulesLoadedBefore(): void
    {
        $country = $this->country();
        $calculator = (new Calculator())->load($this->productTaxedBy($country, [1 => [$this->percentTax('10')]]), $country);
        self::assertEqualsWithDelta(110.0, $calculator->getTaxedPrice(100.0), 0.0001);

        try {
            $calculator->loadTaxRuleWithoutCountry(new TaxRule(), (new Product())->setId(1));
            self::fail('A tax rule never saved must be refused.');
        } catch (TaxEngineException) {
        }

        $this->expectException(TaxEngineException::class);
        $this->expectExceptionCode(TaxEngineException::UNDEFINED_TAX_RULES_COLLECTION);

        $calculator->getTaxedPrice(100.0);
    }

    public function testAnUntaxedPriceAskedForSomethingThatIsNotANumberIsRefused(): void
    {
        $country = $this->country();
        $calculator = (new Calculator())->load($this->productTaxedBy($country, [1 => [$this->percentTax('10')]]), $country);

        $this->expectException(TaxEngineException::class);
        $this->expectExceptionCode(TaxEngineException::BAD_AMOUNT_FORMAT);

        $calculator->getUntaxedPrice('ten');
    }

    public function testAnUntaxedPriceCannotBeFoundWhenNoTaxAppliesInTheCountry(): void
    {
        $country = $this->country();
        $calculator = (new Calculator())->load($this->productTaxedBy($country, []), $country);

        $this->expectException(TaxEngineException::class);
        $this->expectExceptionCode(TaxEngineException::NO_TAX_IN_TAX_RULES_COLLECTION);

        $calculator->getUntaxedPrice(100.0);
    }

    public function testAnOrderWithoutDiscountHasANeutralTaxFactor(): void
    {
        $order = $this->orderWithLines('0.000000', [['100.000000', '20.000000']]);

        self::assertSame(1.0, (new Calculator())->computeOrderTaxFactor($order));
    }

    public function testADiscountOfOneUnitIsSpreadOverTheTaxRateOfTheOrder(): void
    {
        // 1.00 is a discount like any other: only 0.00 means the order has none.
        $order = $this->orderWithLines('1.000000', [['100.000000', '20.000000']]);

        self::assertEqualsWithDelta(1.2, (new Calculator())->computeOrderTaxFactor($order), 0.0001);
        self::assertEqualsWithDelta(1 / 1.2, (new Calculator())->computeUntaxedOrderDiscount($order), 0.0001);
    }

    public function testTheOrderTaxFactorCountsEveryPricedLine(): void
    {
        // A line sold 1.00 counts like any other: only a line sold 0.00 is left out.
        $order = $this->orderWithLines('10.000000', [['1.000000', '0.200000'], ['1.000000', '0.060000']]);

        self::assertEqualsWithDelta((1.2 + 1.06) / 2, (new Calculator())->computeOrderTaxFactor($order), 0.0001);
    }

    public function testADiscountCoveringLinesOfUnequalRatesTakesOffAllOfTheirTax(): void
    {
        $order = $this->orderWithLines('130.550000', [['100.000000', '20.000000'], ['10.000000', '0.550000']]);

        self::assertEqualsWithDelta(110.0, (new Calculator())->computeUntaxedOrderDiscount($order), 0.0001);

        $tax = 0;
        self::assertEqualsWithDelta(0.0, $order->getTotalAmount($tax, false), 0.0001);
        self::assertEqualsWithDelta(0.0, $tax, 0.0001);
    }

    public function testTheDiscountIsUntaxedOnTheLinesTheOrderHasNow(): void
    {
        $order = $this->orderWithLines('55.000000', [['100.000000', '20.000000']]);
        self::assertEqualsWithDelta(55 / 1.2, $order->getUntaxedDiscount(), 0.0001);

        $line = $order->getOrderProducts()->getFirst();
        $line->setPrice('50')->save($this->getPropelConnection());
        $line->getOrderProductTaxes()->getFirst()->setAmount('5')->save($this->getPropelConnection());
        $order->clearOrderProducts();

        self::assertEqualsWithDelta(50.0, $order->getUntaxedDiscount(), 0.0001);
    }

    public function testTheDiscountOfALineTaxedTwiceIsUntaxedAtTheSumOfItsTaxes(): void
    {
        $order = $this->orderWithLines('57.490000', [['100.000000', '5.000000']]);
        (new OrderProductTax())
            ->setOrderProductId($order->getOrderProducts()->getFirst()->getId())
            ->setTitle('Second tax')
            ->setAmount('9.980000')
            ->save($this->getPropelConnection());
        $order->clearOrderProducts();

        self::assertEqualsWithDelta(50.0, (new Calculator())->computeUntaxedOrderDiscount($order), 0.0001);
    }

    public function testAnOrderPlacedBeforeTheWeightedDiscountKeepsTheTaxItWasInvoicedWith(): void
    {
        $order = $this->orderWithLines('130.550000', [['100.000000', '20.000000'], ['10.000000', '0.550000']]);
        ConfigQuery::write('last_unweighted_discount_tax_order_id', (string) $order->getId());

        try {
            self::assertEqualsWithDelta((1.2 + 1.055) / 2, (new Calculator())->computeOrderTaxFactor($order), 0.0001);
        } finally {
            ConfigQuery::resetCache();
        }
    }

    public function testTheCartUntaxesItsDiscountAsTheOrderItBecomes(): void
    {
        $country = $this->country();
        $cart = $this->cartOf($country, '130.550000', ['20', '5.5']);
        $cart->getCartItems()->getLast()->setPrice('10')->setPromoPrice('10')->save($this->getPropelConnection());

        self::assertEqualsWithDelta(110.0, (new Calculator())->computeUntaxedCartDiscount($cart, $country), 0.0001);
        self::assertEqualsWithDelta(0.0, (float) $cart->getTotalVAT($country), 0.0001);
    }

    public function testTheDiscountOfACartItemTaxedTwiceIsUntaxedAtTheSumOfItsTaxes(): void
    {
        $country = $this->country();
        $cart = $this->cartOf($country, '57.500000', []);
        $this->createFixtureFactory()->cartItem(
            $cart,
            $this->productTaxedBy($country, [1 => [$this->percentTax('5'), $this->percentTax('10')]]),
            null,
            ['price' => '100.000000', 'promoPrice' => '100.000000'],
        );

        self::assertEqualsWithDelta(50.0, (new Calculator())->computeUntaxedCartDiscount($cart, $country), 0.0001);
    }

    public function testALineChargedNothingIsLeftOutOfTheOrderTaxFactor(): void
    {
        $order = $this->orderWithLines('10.000000', [['0.000000', '0.000000'], ['100.000000', '20.000000']]);

        self::assertEqualsWithDelta(1.2, (new Calculator())->computeOrderTaxFactor($order), 0.0001);
    }

    public function testADiscountedOrderWithNoTaxLineKeepsItsDiscount(): void
    {
        $order = $this->orderWithLines('10.000000', [['100.000000', null]]);

        self::assertSame(1.0, (new Calculator())->computeOrderTaxFactor($order));
        self::assertEqualsWithDelta(10.0, (new Calculator())->computeUntaxedOrderDiscount($order), 0.0001);
    }

    public function testACartWithoutDiscountHasANeutralTaxFactor(): void
    {
        $country = $this->country();
        $cart = $this->cartOf($country, '0.000000', ['20']);

        self::assertSame(1.0, (new Calculator())->computeCartTaxFactor($cart, $country));
    }

    public function testADiscountOfOneUnitIsSpreadOverTheTaxRateOfTheCart(): void
    {
        $country = $this->country();
        // 1.00 is a discount like any other: only 0.00 means the cart has none.
        $cart = $this->cartOf($country, '1.000000', ['20']);

        self::assertEqualsWithDelta(1.2, (new Calculator())->computeCartTaxFactor($cart, $country), 0.0001);
        self::assertEqualsWithDelta(1 / 1.2, (new Calculator())->computeUntaxedCartDiscount($cart, $country), 0.0001);
    }

    public function testTheCartTaxFactorAveragesTheRatesOfItsItems(): void
    {
        $country = $this->country();
        $cart = $this->cartOf($country, '10.000000', ['20', '5.5']);

        self::assertEqualsWithDelta((1.2 + 1.055) / 2, (new Calculator())->computeCartTaxFactor($cart, $country), 0.0001);
    }

    public function testTheStaticShortcutsWarnTheyAreDeprecated(): void
    {
        $country = $this->country();
        $cart = $this->cartOf($country, '0.000000', ['20']);
        $order = $this->orderWithLines('0.000000', [['100.000000', '20.000000']]);

        $deprecations = [];
        set_error_handler(static function (int $level, string $message) use (&$deprecations): bool {
            $deprecations[] = $message;

            return true;
        }, \E_USER_DEPRECATED);

        try {
            Calculator::getUntaxedCartDiscount($cart, $country);
            Calculator::getUntaxedOrderDiscount($order);
            Calculator::getOrderTaxFactor($order);
            Calculator::getCartTaxFactor($cart, $country);
        } finally {
            restore_error_handler();
        }

        foreach (['getUntaxedCartDiscount', 'getUntaxedOrderDiscount', 'getOrderTaxFactor', 'getCartTaxFactor'] as $method) {
            self::assertCount(
                1,
                array_filter($deprecations, static fn (string $message): bool => str_contains($message, 'Calculator::'.$method.'() is deprecated')),
                $method.'() must say it is deprecated.',
            );
        }
    }

    private function untitledTranslation(Tax $tax, string $locale): void
    {
        (new TaxI18n())->setId($tax->getId())->setLocale($locale)->save($this->getPropelConnection());
    }

    /**
     * @return list<?string>
     */
    private function titlesListedIn(string $locale, Country $country, Tax $tax): array
    {
        $taxes = new OrderProductTaxCollection();
        (new Calculator())
            ->load($this->productTaxedBy($country, [1 => [$tax]]), $country)
            ->getTaxedPrice(100.0, $taxes, $locale);

        $titles = [];
        foreach ($taxes as $listed) {
            $titles[] = $listed->getTitle();
        }

        return $titles;
    }

    private function country(): Country
    {
        return $this->createFixtureFactory()->country(['isocode' => '999', 'isoalpha2' => 'XT', 'isoalpha3' => 'XTX']);
    }

    private function percentTax(string $percent): Tax
    {
        return $this->createFixtureFactory()->tax(['requirements' => ['percent' => $percent], 'title' => 'VAT '.$percent]);
    }

    private function constantTax(string $amount): Tax
    {
        return $this->createFixtureFactory()->tax([
            'type' => FixAmountTaxType::class,
            'requirements' => ['amount' => $amount],
            'title' => 'Eco-tax '.$amount,
        ]);
    }

    /**
     * @param array<int, list<Tax>> $taxesByPosition
     */
    private function productTaxedBy(Country $country, array $taxesByPosition): Product
    {
        $factory = $this->createFixtureFactory();
        $taxRule = $factory->taxRule(['isDefault' => false]);

        foreach ($taxesByPosition as $position => $taxes) {
            foreach ($taxes as $tax) {
                (new TaxRuleCountry())
                    ->setTaxRuleId($taxRule->getId())
                    ->setCountryId($country->getId())
                    ->setTaxId($tax->getId())
                    ->setPosition($position)
                    ->save($this->getPropelConnection());
            }
        }

        return $factory->product($factory->category(), $taxRule, $factory->currency());
    }

    /**
     * @param list<string> $percents one item per rate, each priced 100
     */
    private function cartOf(Country $country, string $discount, array $percents): Cart
    {
        $factory = $this->createFixtureFactory();
        $cart = $factory->cart();
        $cart->setDiscount($discount)->save($this->getPropelConnection());

        foreach ($percents as $percent) {
            $factory->cartItem(
                $cart,
                $this->productTaxedBy($country, [1 => [$this->percentTax($percent)]]),
                null,
                ['price' => '100.000000', 'promoPrice' => '100.000000'],
            );
        }

        return $cart;
    }

    /**
     * @param list<array{string, ?string}> $lines price and tax amount of each line, no tax line when null
     */
    private function orderWithLines(string $discount, array $lines): Order
    {
        $order = $this->createFixtureFactory()->order();
        $order->setDiscount($discount)->save($this->getPropelConnection());

        foreach ($lines as $index => [$price, $taxAmount]) {
            $orderProduct = new OrderProduct();
            $orderProduct
                ->setOrderId($order->getId())
                ->setProductRef('ref-'.$index)
                ->setProductSaleElementsRef('pse-ref-'.$index)
                ->setTitle('Line '.$index)
                ->setQuantity(1.0)
                ->setPrice($price)
                ->setWasNew(0)
                ->setWasInPromo(0)
                ->save($this->getPropelConnection());

            if (null === $taxAmount) {
                continue;
            }

            (new OrderProductTax())
                ->setOrderProductId($orderProduct->getId())
                ->setTitle('VAT')
                ->setDescription('')
                ->setAmount($taxAmount)
                ->save($this->getPropelConnection());
        }

        return $order;
    }
}
