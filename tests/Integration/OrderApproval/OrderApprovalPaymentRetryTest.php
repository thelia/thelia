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

use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Thelia\Core\Event\Order\OrderEvent;
use Thelia\Core\Event\Order\OrderPaymentEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Core\Security\SecurityContext;
use Thelia\Domain\Checkout\DTO\OrderPaymentRequest;
use Thelia\Domain\Checkout\Exception\OrderApprovalRequestedException;
use Thelia\Domain\Checkout\Service\CheckoutPaymentService;
use Thelia\Domain\Order\Exception\CartAlreadyOrderedException;
use Thelia\Domain\OrderApproval\OrderApprovalStatus;
use Thelia\Domain\OrderApproval\Service\OrderApprovalPlacement;
use Thelia\Model\Cart;
use Thelia\Model\CartQuery;
use Thelia\Model\Customer;
use Thelia\Model\Map\CartItemTableMap;
use Thelia\Model\Map\CartTableMap;
use Thelia\Model\Map\OrderTableMap;
use Thelia\Model\ModuleQuery;
use Thelia\Model\Order;
use Thelia\Model\OrderApprovalRequestQuery;
use Thelia\Model\OrderProductQuery;
use Thelia\Model\OrderQuery;
use Thelia\Model\OrderStatus;
use Thelia\Model\OrderStatusQuery;

/**
 * A payment that does not go through costs the buyer neither the approval of their company nor a
 * share of their limit: the order that was not paid is replaced by the next one, or taken back.
 */
final class OrderApprovalPaymentRetryTest extends OrderApprovalTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // The module would answer with a page of its own, or settle the order: only the placement matters.
        $this->listen(TheliaEvents::MODULE_PAY, static fn (OrderPaymentEvent $event) => $event->stopPropagation(), 512);
    }

    public function testAnApprovedOrderIsPaidWithAnotherModuleWithoutAskingTheApproverAgain(): void
    {
        [$buyer, $approver] = $this->buyerAndApprover();
        $request = $this->submit($this->readyCart($buyer, '300'), $buyer);
        $this->accept($request, $approver);
        $cart = $this->resume($request, $buyer);
        $unpaid = $this->pay($cart, $buyer);
        self::assertSame((int) $unpaid->getId(), (int) $this->fresh($request)->getOrderId());

        $order = $this->pay($cart, $buyer, $this->anotherPaymentModuleId());

        self::assertNotSame($unpaid->getId(), $order->getId());
        self::assertTrue($this->reread($unpaid)->isCancelled(), 'The order that was not paid is taken back.');
        self::assertSame((int) $order->getId(), (int) $this->fresh($request)->getOrderId(), 'The request is the order that stands.');
        self::assertSame('300.000000', OrderProductQuery::create()->filterByOrderId($order->getId())->findOne()?->getPrice(), 'Still at the frozen price.');
        self::assertSame(1, OrderApprovalRequestQuery::create()->filterByCustomerId($buyer->getId())->count(), 'The approver is not asked twice.');
    }

    public function testTheSameUnpaidOrderIsPresentedAgainAndTheCartStaysApproved(): void
    {
        [$buyer, $approver] = $this->buyerAndApprover();
        $request = $this->submit($this->readyCart($buyer, '300'), $buyer);
        $this->accept($request, $approver);
        $cart = $this->resume($request, $buyer);
        $unpaid = $this->pay($cart, $buyer);

        $this->pay($cart, $buyer);

        self::assertSame((int) $request->getId(), (int) $this->reloadedCart($cart)->getOrderApprovalRequestId());
        self::assertTrue($this->getService(OrderApprovalPlacement::class)->isStillApproved($this->reloadedCart($cart)));
        self::assertSame(1, OrderApprovalRequestQuery::create()->filterByCustomerId($buyer->getId())->count());
        self::assertNotNull($this->fresh($request)->getOrderId());
        self::assertSame($unpaid->getCartId(), $cart->getId());
    }

    public function testAnOrderTakenBackAfterItsPaymentFailedGivesTheApprovalBack(): void
    {
        [$buyer, $approver] = $this->buyerAndApprover();
        $request = $this->submit($this->readyCart($buyer, '300'), $buyer);
        $this->accept($request, $approver);
        $cart = $this->resume($request, $buyer);
        $unpaid = $this->pay($cart, $buyer);

        $this->getService(CheckoutPaymentService::class)->cancel((int) $unpaid->getId());

        self::assertNull($this->fresh($request)->getOrderId(), 'A cancelled order is no order.');
        self::assertSame(OrderApprovalStatus::Accepted->value, $request->getStatus());
        self::assertSame($cart->getId(), $this->resume($request, $buyer)->getId(), 'The link of the e-mail opens the same cart.');

        $order = $this->pay($cart, $buyer);

        self::assertSame((int) $order->getId(), (int) $this->fresh($request)->getOrderId());
    }

    public function testAnOrderCancelledUnderAStatusOfTheShopGivesTheApprovalBackToo(): void
    {
        [$buyer, $approver] = $this->buyerAndApprover();
        $request = $this->submit($this->readyCart($buyer, '300'), $buyer);
        $this->accept($request, $approver);
        $unpaid = $this->pay($this->resume($request, $buyer), $buyer);
        $abandoned = $this->fixtures->orderStatus(['code' => 'abandoned-'.uniqid(), 'equivalentCode' => OrderStatus::CODE_CANCELED]);

        $this->changeStatus($unpaid, (int) $abandoned->getId());

        self::assertNull($this->fresh($request)->getOrderId());
    }

    public function testAnOrderThatComesBackToLifeTakesItsRequestAgain(): void
    {
        [$buyer, $approver] = $this->buyerAndApprover();
        $request = $this->submit($this->readyCart($buyer, '300'), $buyer);
        $this->accept($request, $approver);
        $order = $this->pay($this->resume($request, $buyer), $buyer);
        $order->setCancelled($this->getService(EventDispatcherInterface::class));
        self::assertNull($this->fresh($request)->getOrderId());

        $this->changeStatus($this->reread($order), (int) OrderStatusQuery::getNotPaidStatus()?->getId());

        self::assertSame((int) $order->getId(), (int) $this->fresh($request)->getOrderId());
    }

    public function testTheRequestOfABuyerWhoLeftIsClosedWhenItsOrderIsCancelled(): void
    {
        [$buyer, $approver] = $this->buyerAndApprover();
        $request = $this->submit($this->readyCart($buyer, '300'), $buyer);
        $this->accept($request, $approver);
        $cart = $this->resume($request, $buyer);
        $order = $this->pay($cart, $buyer);
        $this->facade->detach($buyer);
        self::assertSame(OrderApprovalStatus::Accepted->value, $this->fresh($request)->getStatus(), 'Ordered: the departure leaves it alone.');

        $order->setCancelled($this->getService(EventDispatcherInterface::class));

        self::assertSame(OrderApprovalStatus::Cancelled->value, $this->fresh($request)->getStatus(), 'Nobody orders for a company they left.');
        self::assertNull($this->reloadedCart($cart)->getOrderApprovalRequestId());
    }

    public function testAnApprovedCartAlreadyPaidIsNotSentToTheApproverAgain(): void
    {
        [$buyer, $approver] = $this->buyerAndApprover();
        $request = $this->submit($this->readyCart($buyer, '300'), $buyer);
        $this->accept($request, $approver);
        $cart = $this->resume($request, $buyer);
        $order = $this->pay($cart, $buyer);
        $this->changeStatus($order, (int) OrderStatusQuery::getPaidStatus()?->getId());

        try {
            $this->pay($cart, $buyer);
            self::fail('A cart already paid was ordered again.');
        } catch (CartAlreadyOrderedException) {
        }

        self::assertSame(1, OrderApprovalRequestQuery::create()->filterByCustomerId($buyer->getId())->count());
    }

    public function testTheUnpaidOrderOfTheCartIsNotCountedTwiceInTheLimitOfThePeriod(): void
    {
        $company = $this->company();
        $buyer = $this->buyerOf($company, periodLimit: '500.000000', period: 'month');
        $cart = $this->readyCart($buyer, '300');
        $unpaid = $this->pay($cart, $buyer);

        // 300 replaces 300: the buyer spends 300 of their 500, not 600.
        $order = $this->pay($cart, $buyer, $this->anotherPaymentModuleId());

        self::assertTrue($this->reread($unpaid)->isCancelled());
        self::assertFalse($order->isCancelled());
        self::assertSame(0, OrderApprovalRequestQuery::create()->filterByCustomerId($buyer->getId())->count());
    }

    public function testTheOtherOrdersOfThePeriodStillCountWhenThePaymentIsTriedAgain(): void
    {
        $company = $this->company();
        $buyer = $this->buyerOf($company, periodLimit: '500.000000', period: 'month');
        $cart = $this->readyCart($buyer, '300');
        $unpaid = $this->pay($cart, $buyer);
        $this->orderInTheBooks($buyer, $company, '250');

        try {
            $this->pay($cart, $buyer, $this->anotherPaymentModuleId());
            self::fail('250 and 300 went under a limit of 500.');
        } catch (OrderApprovalRequestedException $requested) {
            self::assertStringContainsString('250', (string) $requested->request->getTriggerReasons());
        }

        self::assertTrue($this->reread($unpaid)->isCancelled(), 'The request stands for the purchase: the order that was not paid would double it.');
    }

    /**
     * The payment of the first order is confirmed while the next one is sent to the approvers: the
     * purchase is paid, there is nothing left to approve.
     */
    public function testAnOrderPaidWhileTheNextOneIsSentToTheApproversClosesTheirRequest(): void
    {
        $company = $this->company();
        $buyer = $this->buyerOf($company, periodLimit: '500.000000', period: 'month');
        $cart = $this->readyCart($buyer, '300');
        $unpaid = $this->pay($cart, $buyer);
        $this->orderInTheBooks($buyer, $company, '250');
        $paidStatusId = (int) OrderStatusQuery::getPaidStatus()?->getId();
        $this->listen(TheliaEvents::ORDER_UPDATE_STATUS, fn () => $this->getPropelConnection()->exec(\sprintf('UPDATE `order` SET `status_id` = %d WHERE `id` = %d', $paidStatusId, (int) $unpaid->getId())), 1024);

        $order = $this->pay($cart, $buyer, $this->anotherPaymentModuleId());

        self::assertSame($unpaid->getId(), $order->getId(), 'The buyer gets the order they paid.');
        self::assertSame($paidStatusId, $order->getStatusId());
        $requests = OrderApprovalRequestQuery::create()->filterByCustomerId($buyer->getId())->find();
        self::assertCount(1, $requests);
        self::assertSame(OrderApprovalStatus::Cancelled->value, $requests->getFirst()->getStatus());
    }

    /**
     * The payment of the themes, which a buyer whose payment failed goes through again with the same cart.
     */
    private function pay(Cart $cart, Customer $buyer, ?int $paymentModuleId = null): Order
    {
        $cart = $this->reloadedCart($cart);
        $this->getService(SecurityContext::class)->setCustomerUser($buyer);

        if (null !== $paymentModuleId) {
            $cart->setPaymentModuleId($paymentModuleId)->save($this->getPropelConnection());
        }

        $order = $this->getService(CheckoutPaymentService::class)->payAndReturnOutcome(new OrderPaymentRequest(
            $cart,
            (int) $cart->getAddressDeliveryId(),
            (int) $cart->getAddressInvoiceId(),
            (int) $cart->getDeliveryModuleId(),
            (int) $cart->getPaymentModuleId(),
            $cart->getCurrency(),
        ))->placedOrder;

        return $this->reread($order);
    }

    private function anotherPaymentModuleId(): int
    {
        return (int) (ModuleQuery::create()->findOneByCode('FreeOrder') ?? throw new \RuntimeException('No second payment module installed.'))->getId();
    }

    private function changeStatus(Order $order, int $statusId): void
    {
        $this->getService(EventDispatcherInterface::class)->dispatch(
            (new OrderEvent($order))->setStatus($statusId)->forceStatusTransition(),
            TheliaEvents::ORDER_UPDATE_STATUS,
        );
    }

    private function reloadedCart(Cart $cart): Cart
    {
        CartTableMap::clearInstancePool();
        CartItemTableMap::clearInstancePool();

        return CartQuery::create()->findPk($cart->getId()) ?? throw new \LogicException('The cart is gone.');
    }

    private function reread(Order $order): Order
    {
        OrderTableMap::clearInstancePool();

        return OrderQuery::create()->findPk($order->getId()) ?? throw new \LogicException('The order is gone.');
    }
}
