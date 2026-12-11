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
use Thelia\Core\Event\Order\OrderEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Core\HttpFoundation\Session\Session;
use Thelia\Domain\OrderApproval\OrderApprovalActor;
use Thelia\Domain\OrderApproval\Service\OrderApprovalDecider;
use Thelia\Model\Cart;
use Thelia\Model\CartQuery;
use Thelia\Model\Coupon;
use Thelia\Model\Customer;
use Thelia\Model\Order;
use Thelia\Model\OrderApprovalRequest;
use Thelia\Model\OrderApprovalRequestCouponQuery;
use Thelia\Model\OrderCouponQuery;
use Thelia\Model\OrderStatus;
use Thelia\Model\OrderStatusQuery;

/**
 * The coupon of a frozen cart is not played again on the rebuilt cart: its discount stays frozen.
 * A limited coupon therefore serves one request, which holds its usage until it is ordered,
 * rejected, expired or closed, and the order placed from it counts that usage when it is paid.
 */
final class OrderApprovalCouponTest extends OrderApprovalTestCase
{
    public function testALimitedCouponFrozenInARequestServesNoOtherCart(): void
    {
        [$buyer] = $this->buyerAndApprover();
        $coupon = $this->onceOnlyCoupon();

        $first = $this->submit($this->withCoupon($this->readyCart($buyer, '300'), $buyer, $coupon), $buyer);

        self::assertSame('5.000000', $first->getDiscount(), 'The discount is frozen with the request.');
        self::assertSame(['5.000000'], $this->frozenAmountsOf($first), 'And the coupon it comes from.');
        self::assertSame(0, $this->reloaded($coupon)->getUsagesLeftForANewOrder((int) $buyer->getId()), 'The request holds the only usage.');

        $second = $this->submit($this->withCoupon($this->readyCart($buyer, '300'), $buyer, $coupon), $buyer);

        self::assertSame('0.000000', $second->getDiscount(), 'The coupon is not applied to another cart while the first request holds it.');
        self::assertSame([], $this->frozenAmountsOf($second));
    }

    public function testTwoCartsPricedWithTheSameLimitedCouponFreezeItsDiscountOnce(): void
    {
        [$buyer] = $this->buyerAndApprover();
        $coupon = $this->onceOnlyCoupon();
        $firstCart = $this->withCoupon($this->readyCart($buyer, '300'), $buyer, $coupon);
        $secondCart = $this->withCoupon($this->readyCart($buyer, '300'), $buyer, $coupon);
        self::assertSame(5.0, (float) $firstCart->getDiscount(), 'Both carts were priced with the coupon before either was frozen.');

        $this->session()->setSessionCart($firstCart);
        $this->submit($firstCart, $buyer);

        $this->session()->setSessionCart($secondCart);
        $this->session()->setConsumedCoupons([$coupon->getCode()]);

        $second = $this->submit(CartQuery::create()->findPk($secondCart->getId()) ?? $secondCart, $buyer);

        self::assertSame('0.000000', $second->getDiscount(), 'The discount priced before the coupon was taken is not frozen.');
        self::assertSame([], $this->frozenAmountsOf($second));
    }

    public function testTheOrderOfTheRequestCarriesTheFrozenCouponAndCountsItsUsageOncePaid(): void
    {
        [$buyer, $approver] = $this->buyerAndApprover();
        $coupon = $this->onceOnlyCoupon();
        $request = $this->submit($this->withCoupon($this->readyCart($buyer, '300'), $buyer, $coupon), $buyer);
        $this->accept($request, $approver);

        // Another coupon the buyer typed since is not played on the rebuilt cart.
        $other = $this->fixtures->coupon(['code' => 'OTHER-'.uniqid(), 'effects' => ['amount' => 7.0], 'conditions' => $this->atLeastOneArticle()]);
        $this->session()->setConsumedCoupons([$other->getCode()]);

        $order = $this->place($this->resume($request, $buyer), $buyer);

        self::assertSame(5.0, (float) $order->getDiscount(), 'The order carries the frozen discount.');
        $orderCoupons = OrderCouponQuery::create()->filterByOrderId($order->getId())->find();
        self::assertSame([$coupon->getCode() => '5.000000'], $orderCoupons->toKeyValue('Code', 'Amount'), 'Only the frozen coupon, at its frozen amount.');
        self::assertSame(0, $this->reloaded($coupon)->getUsagesLeftForANewOrder((int) $buyer->getId()), 'The unpaid order holds the usage the request held.');
        self::assertSame(1, $this->reloaded($coupon)->getUsagesLeft(), 'Not counted before the payment.');

        $this->changeStatus($order, OrderStatus::CODE_PAID);

        self::assertSame(0, $this->reloaded($coupon)->getUsagesLeft(), 'Counted once the order is paid.');
    }

    public function testARejectedRequestGivesTheUsageOfItsCouponBack(): void
    {
        [$buyer, $approver] = $this->buyerAndApprover();
        $coupon = $this->onceOnlyCoupon();
        $request = $this->submit($this->withCoupon($this->readyCart($buyer, '300'), $buyer, $coupon), $buyer);

        $this->getService(OrderApprovalDecider::class)->reject((int) $request->getId(), OrderApprovalActor::customer($approver), 'Not this month');

        self::assertSame(1, $this->reloaded($coupon)->getUsagesLeftForANewOrder((int) $buyer->getId()));
    }

    public function testARequestPastItsDelayGivesTheUsageOfItsCouponBackBeforeTheCommandRuns(): void
    {
        [$buyer] = $this->buyerAndApprover();
        $coupon = $this->onceOnlyCoupon();
        $request = $this->submit($this->withCoupon($this->readyCart($buyer, '300'), $buyer, $coupon), $buyer);

        $request->setExpiresAt(new \DateTimeImmutable('-1 minute'))->save($this->getPropelConnection());

        self::assertSame(1, $this->reloaded($coupon)->getUsagesLeftForANewOrder((int) $buyer->getId()));
    }

    private function onceOnlyCoupon(): Coupon
    {
        return $this->fixtures->coupon([
            'code' => 'ONCE-'.uniqid(),
            'maxUsage' => 1,
            'effects' => ['amount' => 5.0],
            'conditions' => $this->atLeastOneArticle(),
        ]);
    }

    /**
     * The cart of the session, priced with the coupon typed in, as the checkout leaves it.
     */
    private function withCoupon(Cart $cart, Customer $buyer, Coupon $coupon): Cart
    {
        $session = $this->session();
        $session->setCustomerUser($buyer);
        $session->setSessionCart($cart);
        $session->setConsumedCoupons([$coupon->getCode()]);
        $this->getService(CouponAction::class)->updateOrderDiscount(new Event(), 'test.recompute', $this->dispatcher);

        return CartQuery::create()->findPk($cart->getId()) ?? $cart;
    }

    /**
     * @return list<string>
     */
    private function frozenAmountsOf(OrderApprovalRequest $request): array
    {
        return array_values(OrderApprovalRequestCouponQuery::create()
            ->filterByOrderApprovalRequestId($request->getId())
            ->find()
            ->toKeyValue('Id', 'Amount'));
    }

    private function changeStatus(Order $order, string $statusCode): void
    {
        $event = new OrderEvent($order);
        $event->setStatus((int) OrderStatusQuery::create()->findOneByCode($statusCode)?->getId());
        $this->dispatcher->dispatch($event, TheliaEvents::ORDER_UPDATE_STATUS);
    }

    private function reloaded(Coupon $coupon): Coupon
    {
        $coupon->reload();

        return $coupon;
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
