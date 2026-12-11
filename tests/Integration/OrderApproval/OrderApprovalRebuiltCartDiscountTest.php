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
use Thelia\Core\Event\Coupon\CouponConsumeEvent;
use Thelia\Core\HttpFoundation\Session\Session;
use Thelia\Model\Cart;
use Thelia\Model\CartQuery;
use Thelia\Model\Coupon;
use Thelia\Model\Customer;
use Thelia\Model\Order;
use Thelia\Model\OrderApprovalRequest;
use Thelia\Model\OrderApprovalRequestCouponQuery;
use Thelia\Model\OrderCouponQuery;

/**
 * The resume link puts the rebuilt cart in the session, then the buyer pays it. A coupon the buyer
 * adds on the rebuilt cart never makes the order carry a discount its recorded coupons do not explain.
 */
final class OrderApprovalRebuiltCartDiscountTest extends OrderApprovalTestCase
{
    public function testThePricingOfTheSessionKeepsTheDiscountTheApproverSaw(): void
    {
        [$buyer, $frozen, $rebuilt] = $this->rebuiltCartInTheSession();

        $other = $this->coupon('OTHER-', 7.0);
        $session = $this->session();
        $session->setConsumedCoupons([$other->getCode()]);
        $this->getService(CouponAction::class)->updateOrderDiscount(new Event(), 'test.recompute', $this->dispatcher);

        $order = $this->place(CartQuery::create()->findPk($rebuilt->getId()) ?? $rebuilt, $buyer);

        self::assertSame(
            ['discount' => 5.0, 'coupons' => [$frozen->getCode() => '5.000000']],
            ['discount' => (float) $order->getDiscount(), 'coupons' => $this->recordedCoupons($order)],
        );
    }

    public function testACouponTypedOnTheRebuiltCartReleasesItFromTheApprovedRequest(): void
    {
        [$buyer, , $rebuilt, $approved] = $this->rebuiltCartInTheSession();

        $other = $this->coupon('OTHER-', 7.0);
        $consume = new CouponConsumeEvent($other->getCode());
        $this->getService(CouponAction::class)->consume($consume, 'test.consume', $this->dispatcher);
        self::assertTrue($consume->getIsValid());

        // The discount changed since the approver decided: the cart is judged again, like any other.
        $again = $this->submit(CartQuery::create()->findPk($rebuilt->getId()) ?? $rebuilt, $buyer);

        self::assertNotSame((int) $approved->getId(), (int) $again->getId());
        self::assertNull($this->fresh($approved)->getOrderId(), 'The approved request is not ordered with a discount the approver did not see.');

        /** @var array<string, string> $frozen */
        $frozen = OrderApprovalRequestCouponQuery::create()
            ->filterByOrderApprovalRequestId((int) $again->getId())
            ->find()
            ->toKeyValue('Code', 'Amount');
        self::assertArrayHasKey($other->getCode(), $frozen, 'The coupon the new request uses is frozen with it.');
        self::assertEqualsWithDelta(
            array_sum(array_map(floatval(...), $frozen)),
            (float) $again->getDiscount(),
            0.001,
            'The discount of the new request is the one its frozen coupons give.',
        );
    }

    /**
     * @return array{Customer, Coupon, Cart, OrderApprovalRequest}
     */
    private function rebuiltCartInTheSession(): array
    {
        [$buyer, $approver] = $this->buyerAndApprover();
        $frozen = $this->coupon('ONCE-', 5.0);
        $request = $this->submit($this->withCoupon($this->readyCart($buyer, '300'), $buyer, $frozen), $buyer);
        $this->accept($request, $approver);

        $rebuilt = $this->resume($request, $buyer);
        // What the resume controller does with the rebuilt cart.
        $this->session()->setSessionCart($rebuilt);

        return [$buyer, $frozen, $rebuilt, $request];
    }

    /**
     * @return array<string, string>
     */
    private function recordedCoupons(Order $order): array
    {
        /** @var array<string, string> $recorded */
        $recorded = OrderCouponQuery::create()->filterByOrderId($order->getId())->find()->toKeyValue('Code', 'Amount');

        return $recorded;
    }

    private function coupon(string $prefix, float $amount): Coupon
    {
        return $this->fixtures->coupon([
            'code' => $prefix.uniqid(),
            'maxUsage' => 1,
            'effects' => ['amount' => $amount],
            'conditions' => $this->atLeastOneArticle(),
        ]);
    }

    private function withCoupon(Cart $cart, Customer $buyer, Coupon $coupon): Cart
    {
        $session = $this->session();
        $session->setCustomerUser($buyer);
        $session->setSessionCart($cart);
        $session->setConsumedCoupons([$coupon->getCode()]);
        $this->getService(CouponAction::class)->updateOrderDiscount(new Event(), 'test.recompute', $this->dispatcher);

        return CartQuery::create()->findPk($cart->getId()) ?? $cart;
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
