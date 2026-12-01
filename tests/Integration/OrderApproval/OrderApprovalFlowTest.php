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

use Thelia\Domain\Cart\Service\CartLinePricer;
use Thelia\Domain\OrderApproval\Exception\OrderApprovalReasonRequiredException;
use Thelia\Domain\OrderApproval\OrderApprovalActor;
use Thelia\Domain\OrderApproval\OrderApprovalStatus;
use Thelia\Domain\OrderApproval\Rule\OrderLimitRule;
use Thelia\Domain\OrderApproval\Service\OrderApprovalDecider;
use Thelia\Domain\OrderApproval\Service\OrderApprovalReader;
use Thelia\Model\CartItemQuery;
use Thelia\Model\CartQuery;
use Thelia\Model\OrderApprovalRequestEventQuery;
use Thelia\Model\OrderApprovalRequestItemQuery;
use Thelia\Model\OrderApprovalRequestQuery;
use Thelia\Model\OrderProductQuery;
use Thelia\Model\OrderQuery;

/**
 * The walk of the US: a buyer with a limit of 200 orders 100 and pays; orders 300 and waits, with
 * an empty cart; the approver accepts; the buyer follows the link, finds the cart at the frozen
 * prices and pays. Or the approver refuses, with a reason the buyer reads.
 */
final class OrderApprovalFlowTest extends OrderApprovalTestCase
{
    public function testAnOrderUnderTheLimitIsPlacedWithoutAnyRequest(): void
    {
        [$buyer] = $this->buyerAndApprover();

        $order = $this->place($this->readyCart($buyer, '100'), $buyer);

        self::assertNotNull($order->getId());
        self::assertSame(0, OrderApprovalRequestQuery::create()->filterByCustomerId($buyer->getId())->count());
    }

    public function testAnOrderOverTheLimitIsFrozenInARequestAndTheCartIsEmptied(): void
    {
        [$buyer, , $company] = $this->buyerAndApprover();
        $cart = $this->readyCart($buyer, '300');

        $request = $this->submit($cart, $buyer);

        self::assertSame(OrderApprovalStatus::Pending->value, $request->getStatus());
        self::assertSame((int) $company->getId(), (int) $request->getCompanyId());
        self::assertSame('300.000000', $request->getTotalAmount());
        self::assertSame([OrderLimitRule::CODE === 'company.order_limit' ? 'company-order-limit-exceeded' : ''], array_map(static fn ($trigger): string => $trigger->code, OrderApprovalReader::triggersOf($request)));
        self::assertNotNull($request->getDeliveryAddress(), 'The addresses are frozen with the request.');

        $items = OrderApprovalRequestItemQuery::create()->filterByOrderApprovalRequestId($request->getId())->find();
        self::assertCount(1, $items);
        self::assertSame('300.000000', $items[0]->getPrice());
        self::assertSame(1.0, (float) $items[0]->getQuantity());

        self::assertSame(0, CartItemQuery::create()->filterByCartId($cart->getId())->count(), 'The cart is free again.');
        self::assertSame(0, OrderQuery::create()->filterByCartId($cart->getId())->count(), 'No order is placed.');
        self::assertSame(['created'], $this->actionsOf($request));
    }

    public function testAnAcceptedRequestRebuildsTheCartAtTheFrozenPricesAndPlacesTheOrder(): void
    {
        [$buyer, $approver] = $this->buyerAndApprover();
        $request = $this->submit($this->readyCart($buyer, '300'), $buyer);

        $this->accept($request, $approver);
        self::assertSame(OrderApprovalStatus::Accepted->value, $this->fresh($request)->getStatus());
        self::assertSame((int) $approver->getId(), (int) $request->getDecidedByCustomerId());

        $cart = $this->resume($request, $buyer);
        $lines = CartItemQuery::create()->filterByCartId($cart->getId())->find();

        self::assertSame((int) $request->getId(), (int) $cart->getOrderApprovalRequestId());
        self::assertCount(1, $lines);
        self::assertSame('300.000000', $lines[0]->getPrice());

        $order = $this->place(CartQuery::create()->findPk($cart->getId()) ?? $cart, $buyer);

        self::assertSame('300.000000', OrderProductQuery::create()->filterByOrderId($order->getId())->findOne()?->getPrice(), 'The order carries the frozen price.');
        self::assertSame((int) $order->getId(), (int) $this->fresh($request)->getOrderId());
        self::assertSame(['created', 'accepted', 'resumed', 'ordered'], $this->actionsOf($request));
    }

    public function testTheLinesOfARebuiltCartAreNotPricedAgainByTheCatalog(): void
    {
        [$buyer, $approver] = $this->buyerAndApprover();
        $ordinary = $this->readyCart($buyer, '300');
        $pricer = $this->getService(CartLinePricer::class);
        $currency = $ordinary->getCurrency() ?? $this->fixtures->currency();

        self::assertNotSame([], $pricer->staleLinesOf($ordinary, $currency, $buyer), 'The catalog asks another price than the 300 of the line: without that this proves nothing.');

        $request = $this->submit($ordinary, $buyer);
        $this->accept($request, $approver);
        $rebuilt = $this->resume($request, $buyer);

        self::assertSame([], $pricer->staleLinesOf($rebuilt, $currency, $buyer));
        self::assertSame([], $pricer->reprice($rebuilt, $currency, $buyer));
    }

    public function testARejectionNeedsAReasonClosesTheRequestAndTheBuyerCanStartAgain(): void
    {
        [$buyer, $approver] = $this->buyerAndApprover();
        $request = $this->submit($this->readyCart($buyer, '300'), $buyer);
        $decider = $this->getService(OrderApprovalDecider::class);

        try {
            $decider->reject((int) $request->getId(), OrderApprovalActor::customer($approver), '  <b></b> ');
            self::fail('A refusal without a reason was written.');
        } catch (OrderApprovalReasonRequiredException) {
        }

        $decider->reject((int) $request->getId(), OrderApprovalActor::customer($approver), 'Over <b>budget</b> this quarter');

        self::assertSame(OrderApprovalStatus::Rejected->value, $this->fresh($request)->getStatus());
        self::assertSame('Over budget this quarter', $request->getDecisionReason(), 'The reason is stored without markup.');
        self::assertSame(OrderApprovalStatus::Rejected, $this->getService(OrderApprovalReader::class)->viewFor((int) $request->getId(), $buyer)->status);

        // A new cart under the limit goes through.
        self::assertNotNull($this->place($this->readyCart($buyer, '50'), $buyer)->getId());
    }

    /**
     * @return list<string>
     */
    private function actionsOf(\Thelia\Model\OrderApprovalRequest $request): array
    {
        return array_values(array_map(
            static fn ($event): string => (string) $event->getAction(),
            iterator_to_array(OrderApprovalRequestEventQuery::create()->filterByOrderApprovalRequestId($request->getId())->orderById()->find()),
        ));
    }
}
