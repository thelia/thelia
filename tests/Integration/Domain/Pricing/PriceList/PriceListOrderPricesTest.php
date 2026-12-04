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

namespace Thelia\Tests\Integration\Domain\Pricing\PriceList;

use Thelia\Core\Event\Cart\CartEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Domain\Cart\Exception\CartPricesChangedException;
use Thelia\Domain\Cart\Service\CartPriceGuard;
use Thelia\Domain\Order\OrderFacade;
use Thelia\Domain\Pricing\PriceList\PriceListTierPolicy;
use Thelia\Model\Cart;
use Thelia\Model\CartItem;
use Thelia\Model\CartItemQuery;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Country;
use Thelia\Model\Currency;
use Thelia\Model\Customer;
use Thelia\Model\CustomerGroup;
use Thelia\Model\Lang;
use Thelia\Model\ModuleQuery;
use Thelia\Model\Order;
use Thelia\Model\OrderProductQuery;
use Thelia\Model\OrderProductTaxQuery;
use Thelia\Model\OrderQuery;
use Thelia\Model\OrderStatusQuery;
use Thelia\Model\PriceList;
use Thelia\Model\PriceListItemQuery;
use Thelia\Model\Product;
use Thelia\Model\ProductPriceQuery;
use Thelia\Model\ProductSaleElements;
use Thelia\Model\TaxRule;
use Thelia\Model\TaxRuleCountry;
use Thelia\Test\ActionIntegrationTestCase;

/**
 * What an order keeps of a tier, and what the placement does when the price of a line moved.
 *
 * Group list: 5 units at 90, 10 units at 85; catalog price 100 untaxed, 20 % VAT.
 */
final class PriceListOrderPricesTest extends ActionIntegrationTestCase
{
    use PriceListFixtures;

    private Currency $currency;

    private Country $country;

    private CustomerGroup $group;

    private Customer $member;

    private Product $product;

    private ProductSaleElements $pse;

    private PriceList $list;

    protected function setUp(): void
    {
        parent::setUp();

        $this->currency = Currency::getDefaultCurrency();
        $this->country = Country::getDefaultCountry();
        $this->group = $this->factory->customerGroup('pro');
        $this->member = $this->memberOf($this->group);
        $this->product = $this->factory->product($this->factory->category(), $this->taxRuleTaxingAt('20'), $this->currency, ['baseQuantity' => 100, 'basePrice' => 100.0]);
        $this->pse = $this->product->getDefaultSaleElements();
        $this->list = $this->priceList('ORDER', $this->currency);
        $this->assignToGroup($this->list, $this->group);
        $this->priceListItem($this->list, $this->pse, '90', 5);
        $this->priceListItem($this->list, $this->pse, '85', 10);
        $this->forgetRequestMemos();
    }

    protected function tearDown(): void
    {
        $this->forgetRequestMemos();

        parent::tearDown();
    }

    public function testAnOrderKeepsThePriceOfTheTierItWasPlacedAtWhateverBecomesOfTheList(): void
    {
        $cart = $this->factory->cart($this->member, ['currency' => $this->currency]);
        $this->addToCart($cart, 10);
        $order = $this->placeOrder($cart);
        $totalAtPlacement = $order->getTotalAmount();
        self::assertEqualsWithDelta(1020.0, $totalAtPlacement, 0.000001, '10 x (85 + 20 % VAT)');

        PriceListItemQuery::create()->filterByPriceListId($this->list->getId())->filterByMinQuantity(10)->update(['Price' => '70']);
        $this->list->setActive(0)->save();
        $this->forgetRequestMemos();

        $orderLine = OrderProductQuery::create()->filterByOrderId($order->getId())->findOne() ?? self::fail('No order line.');
        self::assertEqualsWithDelta(85.0, (float) $orderLine->getPrice(), 0.000001);
        self::assertEqualsWithDelta(85.0, (float) $orderLine->getPromoPrice(), 0.000001);
        self::assertEqualsWithDelta(10.0, (float) $orderLine->getQuantity(), 0.000001);
        $tax = OrderProductTaxQuery::create()->filterByOrderProductId($orderLine->getId())->findOne() ?? self::fail('No tax.');
        self::assertEqualsWithDelta(17.0, (float) $tax->getAmount(), 0.000001, '20 % of 85');
        self::assertEqualsWithDelta(102.0, $orderLine->getTaxedUnitPrice(false, (float) $tax->getAmount()), 0.000001, 'the price with taxes of a unit');

        $reloaded = OrderQuery::create()->findPk($order->getId()) ?? self::fail('The order is gone.');
        self::assertEqualsWithDelta($totalAtPlacement, $reloaded->getTotalAmount(), 0.000001, 'the total of the order does not read the list');
        self::assertEqualsWithDelta(850.0, $reloaded->getTotalGoodsWithoutTaxes(), 0.000001);
    }

    /**
     * Under the "lowest" policy the line of a sale element on promotion at 80 is charged 80 (the tier at
     * 10 units says 85). The promotion ends before the order: the line is owed 85, not the 80 it holds,
     * so the placement refuses and writes no order; the settling of the payment then reprices the line at 85 and the order goes through.
     */
    public function testWhenThePromotionOfALineEndsBeforeTheOrderThePlacementRefusesAndWritesNothing(): void
    {
        ConfigQuery::write(PriceListTierPolicy::CONFIG_KEY, PriceListTierPolicy::Lowest->value);
        $this->putOnPromotion('80');
        $cart = $this->factory->cart($this->member, ['currency' => $this->currency]);
        $line = $this->addToCart($cart, 10);
        self::assertSame('80.000000', $line->getPromoPrice(), 'the promotion is cheaper than the tier');
        self::assertSame(1, (int) $line->getPromo());
        $ordersBefore = OrderQuery::create()->count();

        $this->endThePromotion();
        $cart->clearCartItems();

        try {
            $this->placeOrder($cart);
            self::fail('A line charged 80 while 85 is owed must stop the placement.');
        } catch (CartPricesChangedException $refusal) {
            self::assertSame([(int) $line->getId()], $refusal->cartItemIds);
        }

        self::assertSame($ordersBefore, OrderQuery::create()->count(), 'no order was written');
        self::assertSame('80.000000', $this->reloaded($line)->getPromoPrice(), 'the refusal writes nothing on the line');

        try {
            $this->getService(CartPriceGuard::class)->settleOrRefuse($cart, $this->currency, $this->member);
            self::fail('The settling of the payment stops on the line that moved.');
        } catch (CartPricesChangedException) {
        }

        $settled = $this->reloaded($line);
        self::assertSame('85.000000', $settled->getPromoPrice(), 'the next attempt reads the tier, 85');
        self::assertSame(0, (int) $settled->getPromo());
        $this->placeOrder($cart);
        self::assertSame($ordersBefore + 1, OrderQuery::create()->count(), 'the order goes through once the cart shows 85');
    }

    private function putOnPromotion(string $promoPrice): void
    {
        $this->pse->setPromo(1)->save($this->getPropelConnection());
        ProductPriceQuery::create()->filterByProductSaleElementsId($this->pse->getId())->update(['PromoPrice' => $promoPrice]);
        $this->forgetRequestMemos();
    }

    private function endThePromotion(): void
    {
        $this->pse->setPromo(0)->save($this->getPropelConnection());
        $this->forgetRequestMemos();
    }

    private function addToCart(Cart $cart, int $quantity): CartItem
    {
        $event = new CartEvent($cart);
        $event
            ->setProductId($this->product->getId())
            ->setProductSaleElementsId($this->pse->getId())
            ->setQuantity($quantity)
            ->setNewness(true)
            ->setAppend(true);
        $this->dispatch($event, TheliaEvents::CART_ADDITEM);

        return $event->getCartItem() ?? self::fail('The line was not added.');
    }

    private function changeQuantity(Cart $cart, CartItem $line, int $quantity): void
    {
        $event = new CartEvent($cart);
        $event->setCartItemId($line->getId())->setQuantity($quantity);
        $this->dispatch($event, TheliaEvents::CART_UPDATEITEM);
    }

    private function reloaded(CartItem $line): CartItem
    {
        return CartItemQuery::create()->findPk($line->getId()) ?? self::fail('The line is gone.');
    }

    private function taxRuleTaxingAt(string $percent): TaxRule
    {
        $taxRule = $this->factory->taxRule(['isDefault' => false]);
        (new TaxRuleCountry())
            ->setTaxRuleId($taxRule->getId())
            ->setCountryId($this->country->getId())
            ->setTaxId($this->factory->tax(['requirements' => ['percent' => $percent]])->getId())
            ->setPosition(1)
            ->save($this->getPropelConnection());

        return $taxRule;
    }

    private function placeOrder(Cart $cart): Order
    {
        $deliveryModule = ModuleQuery::create()->findOneByCode('CustomDelivery') ?? self::fail('No delivery module installed.');
        $paymentModule = ModuleQuery::create()->findOneByCode('Cheque') ?? self::fail('No payment module installed.');

        $sessionOrder = new Order();
        $sessionOrder
            ->setDeliveryOrderAddressId($this->factory->orderAddress($this->country)->getId())
            ->setInvoiceOrderAddressId($this->factory->orderAddress($this->country)->getId())
            ->setStatusId(OrderStatusQuery::getNotPaidStatus()->getId())
            ->setDeliveryModuleId($deliveryModule->getId())
            ->setPaymentModuleId($paymentModule->getId())
            ->setPostage('0')
            ->setPostageTax('0');

        return $this->getService(OrderFacade::class)->createOrder(
            $this->dispatcher,
            $sessionOrder,
            $this->currency,
            Lang::getDefaultLanguage(),
            $cart,
            $this->member,
            useOrderDefinedAddresses: true,
        );
    }
}
