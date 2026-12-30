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

namespace Thelia\Tests\Integration\Domain\Cart;

use Thelia\Domain\Cart\Exception\CartPricesChangedException;
use Thelia\Domain\Cart\Service\CartDiscountReconciler;
use Thelia\Domain\Cart\Service\CartLinePricer;
use Thelia\Domain\Cart\Service\CartLineSupplementProviderInterface;
use Thelia\Domain\Cart\Service\CartPriceGuard;
use Thelia\Domain\Pricing\CatalogActivityProbe;
use Thelia\Domain\Pricing\CustomerPrice\CustomerPriceContextInterface;
use Thelia\Model\Cart;
use Thelia\Model\CartItem;
use Thelia\Model\CartItemQuery;
use Thelia\Model\Currency;
use Thelia\Model\Customer;
use Thelia\Test\ActionIntegrationTestCase;

/**
 * What a module adds to a line is part of its price wherever the core works that price out.
 */
final class CartLineSupplementTest extends ActionIntegrationTestCase
{
    private Customer $customer;

    private Currency $currency;

    protected function setUp(): void
    {
        parent::setUp();

        $this->currency = $this->factory->currency();
        $this->customer = $this->factory->customer($this->factory->customerTitle());
        $this->factory->assignCustomerGroup($this->customer, $this->factory->customerGroup('supplement', 20.0));
    }

    public function testALineSoldAtItsPriceAndItsSupplementIsUpToDate(): void
    {
        [$cart, $line] = $this->cartWithALineAt(85.0);

        $pricer = $this->pricer($this->adding(static fn (): float => 5.0));

        self::assertSame([], $pricer->staleLinesOf($cart, $this->currency, $this->customer));
        self::assertSame([], $pricer->reprice($cart, $this->currency, $this->customer));
        self::assertSame(85.0, $this->priceOf($line));
    }

    public function testAPriceThatMovesKeepsTheSupplement(): void
    {
        [$cart, $line] = $this->cartWithALineAt(105.0);

        $moved = $this->pricer($this->adding(static fn (): float => 5.0))->reprice($cart, $this->currency, $this->customer);

        self::assertCount(1, $moved);
        self::assertSame(85.0, $this->priceOf($line));
    }

    public function testThePaymentRefusesOnceThenAcceptsTheLineWithItsSupplement(): void
    {
        [$cart, $line] = $this->cartWithALineAt(105.0);
        $guard = new CartPriceGuard(
            $this->pricer($this->adding(static fn (): float => 5.0)),
            new CatalogActivityProbe(),
            $this->getService(CartDiscountReconciler::class),
        );

        try {
            $guard->settleOrRefuse($cart, $this->currency, $this->customer);
            self::fail('The line was still at the price of another group.');
        } catch (CartPricesChangedException $refusal) {
            self::assertSame([(int) $line->getId()], $refusal->cartItemIds);
        }

        $guard->settleOrRefuse($cart, $this->currency, $this->customer);
        self::assertSame(85.0, $this->priceOf($line));
    }

    public function testASupplementCanBeAShareOfThePriceSettled(): void
    {
        [$cart, $line] = $this->cartWithALineAt(1.0);

        $this->pricer($this->adding(static fn (float $chargedPrice): float => $chargedPrice * 0.1))->reprice($cart, $this->currency, $this->customer);

        self::assertSame(88.0, $this->priceOf($line));
    }

    public function testTheSupplementsOfSeveralModulesAddUp(): void
    {
        [$cart, $line] = $this->cartWithALineAt(1.0);

        $this->pricer($this->adding(static fn (): float => 5.0), $this->adding(static fn (): float => 2.0))->reprice($cart, $this->currency, $this->customer);

        self::assertSame(87.0, $this->priceOf($line));
    }

    public function testWithoutProviderThePriceIsTheOneOfTheProduct(): void
    {
        [$cart, $line] = $this->cartWithALineAt(85.0);

        $this->pricer()->reprice($cart, $this->currency, $this->customer);

        self::assertSame(80.0, $this->priceOf($line));
    }

    private function pricer(CartLineSupplementProviderInterface ...$providers): CartLinePricer
    {
        return new CartLinePricer($this->getService(CustomerPriceContextInterface::class), supplementProviders: $providers);
    }

    /**
     * @param \Closure(float): float $supplement what is added to a line, from the price charged for its product
     */
    private function adding(\Closure $supplement): CartLineSupplementProviderInterface
    {
        return new class($supplement) implements CartLineSupplementProviderInterface {
            public function __construct(private readonly \Closure $supplement)
            {
            }

            public function supplementsOf(array $lines, Currency $currency, ?Customer $customer): array
            {
                return array_map(fn ($line): float => ($this->supplement)($line->chargedPrice()), $lines);
            }
        };
    }

    /**
     * A product at 100, which the group of the customer pays 80.
     *
     * @return array{Cart, CartItem}
     */
    private function cartWithALineAt(float $price): array
    {
        $product = $this->factory->product($this->factory->category(), $this->factory->taxRule(), $this->currency, ['basePrice' => 100.0, 'baseQuantity' => 10]);
        $cart = $this->factory->cart($this->customer, ['currency' => $this->currency]);
        $line = $this->factory->cartItem($cart, $product, $product->getProductSaleElementss()->getFirst(), [
            'price' => (string) $price,
            'promoPrice' => (string) $price,
        ]);
        $cart->clearCartItems();

        return [$cart, $line];
    }

    private function priceOf(CartItem $line): float
    {
        $line->reload();

        return round((float) CartItemQuery::create()->findPk($line->getId())?->getPrice(), 6);
    }
}
