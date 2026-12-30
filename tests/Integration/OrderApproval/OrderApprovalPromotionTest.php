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

namespace Thelia\Tests\Integration\OrderApproval;

use Symfony\Contracts\EventDispatcher\Event;
use Thelia\Action\Coupon as CouponAction;
use Thelia\Condition\ConditionCollection;
use Thelia\Condition\ConditionFactory;
use Thelia\Condition\Operators;
use Thelia\Core\Event\Cart\CartCheckoutEvent;
use Thelia\Core\Event\ProductSaleElement\StockReservationEvent;
use Thelia\Core\Event\ProductSaleElement\StockReservationLine;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Core\HttpFoundation\Session\Session;
use Thelia\Domain\Cart\Exception\CartPostageChangedException;
use Thelia\Domain\Catalog\Stock\StockReservationService;
use Thelia\Domain\Catalog\Stock\StockSettings;
use Thelia\Domain\Company\CompanyFacade;
use Thelia\Domain\Company\Service\CompanyMembershipReader;
use Thelia\Domain\OrderApproval\DTO\OrderApprovalLineView;
use Thelia\Domain\OrderApproval\OrderApprovalActor;
use Thelia\Domain\OrderApproval\Service\OrderApprovalCoupons;
use Thelia\Domain\OrderApproval\Service\OrderApprovalDecider;
use Thelia\Domain\OrderApproval\Service\OrderApprovalHistory;
use Thelia\Domain\OrderApproval\Service\OrderApprovalLineInspector;
use Thelia\Domain\OrderApproval\Service\OrderApprovalPlacement;
use Thelia\Domain\Pricing\CustomerPrice\CustomerPriceContext;
use Thelia\Domain\Promotion\Coupon\Type\BuyXGetY;
use Thelia\Domain\Shipping\ProductRule\CartShippingRules;
use Thelia\Domain\Shipping\ProductRule\ShippingSurchargeMode;
use Thelia\Model\Cart;
use Thelia\Model\CartItemQuery;
use Thelia\Model\CartQuery;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Coupon;
use Thelia\Model\Customer;
use Thelia\Model\Map\CartTableMap;
use Thelia\Model\OrderApprovalRequest;
use Thelia\Model\OrderApprovalRequestItemQuery;
use Thelia\Model\OrderCouponQuery;
use Thelia\Model\OrderProductQuery;
use Thelia\Model\ProductPriceQuery;
use Thelia\Model\ProductQuery;
use Thelia\Tests\Support\Stock\TestCallerTransaction;
use Thelia\Tests\Support\Trait\ResetsPriceMemos;

/**
 * What a promotion gave the frozen cart (a discount, an offered line, a free delivery) follows the
 * request to the order, and leaves the cart that no longer stands for the request.
 */
final class OrderApprovalPromotionTest extends OrderApprovalTestCase
{
    use ResetsPriceMemos;

    public function testTheOfferedLineIsApprovedAndOrderedWithTheDiscountThatPaysForIt(): void
    {
        [$buyer, $approver] = $this->buyerAndApprover();
        $request = $this->submit($this->cartWithAGift($buyer), $buyer);
        self::assertSame(['300.000000', '50.000000'], [$request->getTotalAmount(), $request->getDiscount()]);

        $this->accept($request, $approver);
        $rebuilt = $this->resume($request, $buyer);
        $gift = CartItemQuery::create()->filterByCartId($rebuilt->getId())->filterByIsOffered(1)->findOne();
        $this->session()->setSessionCart($rebuilt);
        $order = $this->place($rebuilt, $buyer);

        self::assertSame(
            ['total' => 300.0, 'discount' => 50.0, 'lines' => 2],
            ['total' => (float) $order->getTotalAmount(), 'discount' => (float) $order->getDiscount(), 'lines' => $this->lineCountOf($order->getId())],
        );
        self::assertNotNull($gift?->getOfferedByCouponId(), 'The promotion that offers the line is still named.');
        self::assertSame((int) $order->getId(), (int) $this->fresh($request)->getOrderId());
    }

    public function testTheOfferedLineIsNotReadAsAPriceChange(): void
    {
        [$buyer] = $this->buyerAndApprover();
        $request = $this->submit($this->cartWithAGift($buyer), $buyer);
        $gift = OrderApprovalRequestItemQuery::create()->filterByOrderApprovalRequestId((int) $request->getId())->filterByIsOffered(1)->findOne();
        ProductPriceQuery::create()->filterByProductSaleElementsId($gift?->getProductSaleElementsId())->update(['Price' => '70', 'PromoPrice' => '70'], $this->getPropelConnection());
        // Read by the approver in a request of their own.
        $this->resetPriceMemos();

        $line = array_values(array_filter(
            $this->getService(OrderApprovalLineInspector::class)->linesOf($request),
            static fn (OrderApprovalLineView $line): bool => $line->id === (int) $gift?->getId(),
        ))[0];

        self::assertSame(['50.000000', '50.000000', false], [$line->frozenUnitPrice, $line->currentUnitPrice, $line->hasPriceGap()]);
    }

    public function testTheCartOfAClosedRequestLosesTheFrozenDiscount(): void
    {
        [$buyer, $approver] = $this->buyerAndApprover();
        $request = $this->submit($this->withCoupon($this->readyCart($buyer, '400'), $buyer, $this->onceOnlyCoupon()), $buyer);
        self::assertSame('150.000000', $request->getDiscount());
        $rebuilt = $this->rebuiltInTheSession($request, $buyer, $approver);
        $this->theCatalogAsks('400', $rebuilt);

        $this->getService(OrderApprovalDecider::class)->cancel((int) $request->getId(), OrderApprovalActor::system(), 'No longer needed');
        $this->raiseTheLimitOf($buyer);
        $order = $this->place($this->reread($rebuilt), $buyer);

        self::assertSame(
            ['discount' => 0.0, 'total' => 400.0, 'coupons' => 0],
            ['discount' => (float) $order->getDiscount(), 'total' => (float) $order->getTotalAmount(), 'coupons' => OrderCouponQuery::create()->filterByOrderId($order->getId())->count()],
        );
    }

    public function testTheCartOfABuyerWhoLeftTheCompanyLosesTheFrozenDiscount(): void
    {
        [$buyer, $approver] = $this->buyerAndApprover();
        $request = $this->submit($this->withCoupon($this->readyCart($buyer, '400'), $buyer, $this->onceOnlyCoupon()), $buyer);
        $rebuilt = $this->rebuiltInTheSession($request, $buyer, $approver);

        $this->getService(CompanyFacade::class)->detach($buyer);

        // Out of the company, the buyer is asked for a billing address of their own.
        $left = $this->reread($rebuilt);
        self::assertNull($left->getAddressInvoiceId());
        $left->setAddressInvoiceId($this->fixtures->cartAddress(null, $this->servedCountry())->getId())->save($this->getPropelConnection());

        self::assertSame(0.0, (float) $this->place($this->reread($left), $buyer)->getDiscount());
    }

    public function testTheCartOfAClosedRequestKeepsNoGiftTheBuyerWouldPay(): void
    {
        [$buyer, $approver] = $this->buyerAndApprover();
        $request = $this->submit($this->cartWithAGift($buyer), $buyer);
        $rebuilt = $this->rebuiltInTheSession($request, $buyer, $approver);
        ProductPriceQuery::create()
            ->filterByProductSaleElementsId(CartItemQuery::create()->filterByCartId($rebuilt->getId())->filterByIsOffered(0)->findOne()?->getProductSaleElementsId())
            ->update(['Price' => '300'], $this->getPropelConnection());
        $this->getService(CustomerPriceContext::class)->reset();

        $this->getService(OrderApprovalDecider::class)->cancel((int) $request->getId(), OrderApprovalActor::system(), 'No longer needed');

        self::assertSame(0.0, (float) $this->reread($rebuilt)->getDiscount());
        self::assertSame(0, CartItemQuery::create()->filterByCartId($rebuilt->getId())->filterByIsOffered(1)->count());

        // The promotion still applies: the ordinary pricing gives the gift and its discount back.
        $this->raiseTheLimitOf($buyer);
        $order = $this->place($this->reread($rebuilt), $buyer);
        self::assertSame([300.0, 2], [(float) $order->getTotalAmount(), $this->lineCountOf($order->getId())]);
    }

    public function testTheStockAGiftHeldIsToldAsReleasedWhenItLeavesTheCart(): void
    {
        ConfigQuery::write('check-available-stock', '1');
        ConfigQuery::write(StockSettings::RESERVATION_ENABLED, '1');
        ConfigQuery::write(StockSettings::RESERVATION_SCOPE, 'checkout');
        ConfigQuery::resetCache();
        $this->getService(TestCallerTransaction::class)->ignoreTheLevelsOpenOn($this->getPropelConnection());
        $released = [];
        $this->listen(TheliaEvents::STOCK_RELEASED, static function (StockReservationEvent $event) use (&$released): void {
            $released = [...$released, ...array_map(static fn (StockReservationLine $line): int => $line->cartItemId, $event->getLines())];
        }, 0);
        [$buyer, $approver] = $this->buyerAndApprover();
        $rebuilt = $this->rebuiltInTheSession($this->submit($this->cartWithAGift($buyer), $buyer), $buyer, $approver);
        $gift = CartItemQuery::create()->filterByCartId($rebuilt->getId())->filterByIsOffered(1)->findOne();
        $this->getService(StockReservationService::class)->holdForCheckout($rebuilt);
        $released = [];

        (new OrderApprovalPlacement(
            $this->getService(OrderApprovalHistory::class),
            $this->getService(OrderApprovalCoupons::class),
            $this->getService(StockReservationService::class),
        ))->release($this->reread($rebuilt));

        $this->getService(TestCallerTransaction::class)->reset();
        self::assertSame([(int) $gift?->getId()], $released);
    }

    public function testTheCartOfAClosedRequestDoesNotKeepADeliveryACouponOffered(): void
    {
        [$buyer, $approver] = $this->buyerAndApprover();
        $coupon = $this->fixtures->coupon(['code' => 'FREE-'.uniqid(), 'effects' => ['amount' => 0.0], 'isRemovingPostage' => true, 'conditions' => $this->atLeastOneArticle()]);
        $cart = $this->withCoupon($this->readyCart($buyer, '300'), $buyer, $coupon);
        $cart->setPostage(null)->setPostageTax(null)->save($this->getPropelConnection());
        $this->carrierPostage = 12.0;
        $request = $this->submit($cart, $buyer);
        self::assertSame('0.000000', $request->getPostage());
        $rebuilt = $this->rebuiltInTheSession($request, $buyer, $approver);
        $this->getService(OrderApprovalDecider::class)->cancel((int) $request->getId(), OrderApprovalActor::system(), 'No longer needed');
        $this->raiseTheLimitOf($buyer);

        $this->expectException(CartPostageChangedException::class);

        $this->place($this->reread($rebuilt), $buyer);
    }

    public function testADeliveryACouponOffersButForItsSurchargeIsPaidAtTheFirstAttempt(): void
    {
        [$buyer, $approver] = $this->buyerAndApprover();
        $this->carrierPostage = 12.0;
        $cart = $this->readyCart($buyer, '300');
        $product = $cart->getCartItems()->getFirst()->getProduct();
        ProductQuery::create()->filterById($product->getId())->update(['ShippingSurcharge' => '10', 'ShippingSurchargeMode' => ShippingSurchargeMode::PerLine->value], $this->getPropelConnection());
        $this->getService(CartShippingRules::class)->reset();
        $coupon = $this->fixtures->coupon(['code' => 'FREE-'.uniqid(), 'effects' => ['amount' => 0.0], 'isRemovingPostage' => true, 'conditions' => $this->atLeastOneArticle()]);
        $cart = $this->withCoupon($cart, $buyer, $coupon);
        $this->dispatcher->dispatch(new CartCheckoutEvent($cart), TheliaEvents::CART_SET_POSTAGE);
        $cart = $this->reread($cart);
        self::assertSame(10.0, (float) $cart->getPostage(), 'The surcharge alone.');
        $request = $this->submit($cart, $buyer);
        $rebuilt = $this->rebuiltInTheSession($request, $buyer, $approver);

        $order = $this->place($rebuilt, $buyer);

        self::assertSame([10.0, 310.0], [(float) $order->getPostage(), (float) $order->getTotalAmount()]);
        self::assertSame(10.0, (float) $this->reread($rebuilt)->getPostage());
    }

    private function cartWithAGift(Customer $buyer): Cart
    {
        $cart = $this->readyCart($buyer, '300');
        $bought = $cart->getCartItems()->getFirst()->getProduct();
        $gift = $this->fixtures->product($this->fixtures->category(), $this->fixtures->taxRule(['isDefault' => false]), $cart->getCurrency(), ['baseQuantity' => 100, 'basePrice' => 50.0]);
        $this->fixtures->coupon([
            'code' => null,
            'triggerMode' => Coupon::TRIGGER_MODE_AUTOMATIC,
            'type' => 'thelia.coupon.type.buy_x_get_y',
            'effects' => [
                BuyXGetY::TRIGGER_SCOPE_FIELD => BuyXGetY::TRIGGER_SCOPE_PRODUCT,
                BuyXGetY::TRIGGER_IDS_FIELD => [$bought->getId()],
                BuyXGetY::TRIGGER_QUANTITY_FIELD => 1,
                BuyXGetY::TARGET_MODE_FIELD => BuyXGetY::TARGET_MODE_PRODUCT,
                BuyXGetY::TARGET_PRODUCT_ID_FIELD => $gift->getId(),
                BuyXGetY::OFFERED_QUANTITY_FIELD => 1,
                BuyXGetY::DISCOUNT_TYPE_FIELD => BuyXGetY::DISCOUNT_TYPE_FREE,
                BuyXGetY::DISCOUNT_VALUE_FIELD => 0.0,
            ],
            'conditions' => $this->atLeastOneArticle(),
        ]);

        return $this->pricedInTheSession($cart, $buyer);
    }

    private function onceOnlyCoupon(): Coupon
    {
        return $this->fixtures->coupon([
            'code' => 'ONCE-'.uniqid(),
            'maxUsage' => 1,
            'effects' => ['amount' => 150.0],
            'conditions' => $this->atLeastOneArticle(),
        ]);
    }

    private function withCoupon(Cart $cart, Customer $buyer, Coupon $coupon): Cart
    {
        return $this->pricedInTheSession($cart, $buyer, [$coupon->getCode()]);
    }

    /**
     * The cart of the session, priced with its promotions, as the checkout leaves it.
     *
     * @param list<string> $codes
     */
    private function pricedInTheSession(Cart $cart, Customer $buyer, array $codes = []): Cart
    {
        $session = $this->session();
        $session->setCustomerUser($buyer);
        $session->setSessionCart($cart);
        $session->setConsumedCoupons($codes);
        $this->getService(CouponAction::class)->updateOrderDiscount(new Event(), 'test.recompute', $this->dispatcher);

        return CartQuery::create()->findPk($cart->getId()) ?? $cart;
    }

    private function rebuiltInTheSession(OrderApprovalRequest $request, Customer $buyer, Customer $approver): Cart
    {
        $this->accept($request, $approver);
        $rebuilt = $this->resume($request, $buyer);
        $this->session()->setSessionCart($rebuilt);

        return $rebuilt;
    }

    private function raiseTheLimitOf(Customer $buyer): void
    {
        $this->getService(CompanyFacade::class)->changeLimits($buyer, '1000', null, null);
        $this->getService(CompanyMembershipReader::class)->reset();
    }

    private function reread(Cart $cart): Cart
    {
        CartTableMap::clearInstancePool();

        return CartQuery::create()->findPk($cart->getId()) ?? self::fail('The cart is gone.');
    }

    private function lineCountOf(?int $orderId): int
    {
        return OrderProductQuery::create()->filterByOrderId($orderId)->count();
    }

    private function atLeastOneArticle(): string
    {
        $conditions = new ConditionCollection();
        $conditions[] = $this->getService(ConditionFactory::class)->build(
            'thelia.condition.match_for_x_articles',
            ['quantity' => Operators::SUPERIOR_OR_EQUAL],
            ['quantity' => 1],
        );

        return $this->getService(ConditionFactory::class)->serializeConditionCollection($conditions);
    }

    private function session(): Session
    {
        $session = static::getContainer()->get('request_stack')->getCurrentRequest()?->getSession();
        self::assertInstanceOf(Session::class, $session);

        return $session;
    }
}
