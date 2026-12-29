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

use Thelia\Core\Event\TheliaEvents;
use Thelia\Core\HttpFoundation\Request;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Domain\Customer\Service\CustomerAnonymizer;
use Thelia\Domain\Customer\Service\CustomerPersonalDataExporter;
use Thelia\Domain\Customer\Service\CustomerPurger;
use Thelia\Domain\OrderApproval\DTO\OrderApprovalListFilter;
use Thelia\Domain\OrderApproval\Exception\OrderApprovalAlreadyDecidedException;
use Thelia\Domain\OrderApproval\Exception\OrderApprovalNotFoundException;
use Thelia\Domain\OrderApproval\OrderApprovalActor;
use Thelia\Domain\OrderApproval\OrderApprovalStatus;
use Thelia\Domain\OrderApproval\Service\OrderApprovalAdministration;
use Thelia\Domain\OrderApproval\Service\OrderApprovalCommenter;
use Thelia\Domain\OrderApproval\Service\OrderApprovalReader;
use Thelia\Model\AdminLogQuery;
use Thelia\Model\CustomerQuery;
use Thelia\Model\Event\CustomerEvent;
use Thelia\Model\Map\CustomerTableMap;
use Thelia\Model\OrderApprovalRequestEventQuery;

/**
 * The back office lists the requests by company and by status, shows one with its history, and
 * lets an administrator decide in place of an approver, extend or close a request, with a trace
 * that never passes for an approver's. The buyer comments on a pending request, and an erased
 * buyer leaves no address behind in it.
 */
final class OrderApprovalAdministrationTest extends OrderApprovalTestCase
{
    public function testAnAdministratorDecidesInPlaceOfAnApproverAndIsTracedAsAnAdministrator(): void
    {
        [$buyer] = $this->buyerAndApprover();
        $request = $this->submit($this->readyCart($buyer, '300'), $buyer);
        $admin = $this->fixtures->admin(['firstname' => 'Ada', 'lastname' => 'Lovelace']);

        $this->getService(OrderApprovalAdministration::class)->accept((int) $request->getId(), $admin, 'Approved by phone', Request::create('/admin/order-approvals/'.$request->getId().'/accept', 'POST'));

        $this->fresh($request);
        self::assertSame(OrderApprovalStatus::Accepted->value, $request->getStatus());
        self::assertSame((int) $admin->getId(), (int) $request->getDecidedByAdminId());
        self::assertNull($request->getDecidedByCustomerId(), 'Never written as a decision of the company.');

        $event = OrderApprovalRequestEventQuery::create()->filterByOrderApprovalRequestId($request->getId())->filterByAction('accepted')->findOne();
        self::assertSame(OrderApprovalActor::ADMIN, $event?->getActorType());
        self::assertSame('Ada Lovelace', $event?->getActorName());

        $log = AdminLogQuery::create()->filterByResource(AdminResources::ORDER)->filterByResourceId($request->getId())->findOne();
        self::assertNotNull($log, 'The decision is in the journal of the administration.');
    }

    public function testAnAdministratorExtendsAPendingRequestAndClosesAnother(): void
    {
        [$buyer] = $this->buyerAndApprover();
        $first = $this->submit($this->readyCart($buyer, '300'), $buyer);
        $second = $this->submit($this->readyCart($buyer, '300'), $buyer);
        $admin = $this->fixtures->admin();
        $administration = $this->getService(OrderApprovalAdministration::class);
        $first->setRemindedAt(new \DateTimeImmutable())->save($this->getPropelConnection());

        $administration->extend((int) $first->getId(), new \DateTimeImmutable('+20 days'), $admin);
        $administration->close((int) $second->getId(), $admin, 'Ordered by phone instead');

        self::assertGreaterThan(new \DateTimeImmutable('+19 days'), $this->fresh($first)->getExpiresAt());
        self::assertNull($first->getRemindedAt(), 'The approvers are reminded again before the new expiry.');
        self::assertSame(OrderApprovalStatus::Cancelled->value, $this->fresh($second)->getStatus());
        self::assertSame('Ordered by phone instead', $second->getDecisionReason());

        $this->expectException(OrderApprovalAlreadyDecidedException::class);
        $administration->extend((int) $second->getId(), new \DateTimeImmutable('+20 days'), $admin);
    }

    public function testTheListsArePagedByTheDatabaseAndFilteredByCompanyAndStatus(): void
    {
        [$buyer, $approver, $company] = $this->buyerAndApprover();
        [$otherBuyer] = $this->buyerAndApprover();
        $requests = [];

        for ($i = 0; $i < 3; ++$i) {
            $requests[] = $this->submit($this->readyCart($buyer, '300'), $buyer);
        }

        $this->submit($this->readyCart($otherBuyer, '300'), $otherBuyer);
        $requests[0]->setExpiresAt(new \DateTimeImmutable('-1 minute'))->save($this->getPropelConnection());
        $reader = $this->getService(OrderApprovalReader::class);

        $page = $reader->list(new OrderApprovalListFilter(companyId: (int) $company->getId(), status: OrderApprovalStatus::Pending, perPage: 1));
        self::assertSame(2, $page->total, 'A request past its delay no longer waits.');
        self::assertCount(1, $page->items);
        self::assertSame(2, $page->pageCount());

        $expired = $reader->list(new OrderApprovalListFilter(companyId: (int) $company->getId(), status: OrderApprovalStatus::Expired));
        self::assertSame([(int) $requests[0]->getId()], array_map(static fn ($summary): int => $summary->id, $expired->items));
        self::assertSame(2, $reader->pendingCount((int) $company->getId()));
        self::assertSame(3, $reader->listFor($approver, new OrderApprovalListFilter())->total);
        self::assertSame(0, $reader->listFor($approver, new OrderApprovalListFilter(companyId: (int) $company->getId() + 1000))->total);
    }

    public function testTheBuyerCommentsTheirPendingRequestAndNobodyElseDoes(): void
    {
        [$buyer, $approver] = $this->buyerAndApprover();
        $request = $this->submit($this->readyCart($buyer, '300'), $buyer);
        $commenter = $this->getService(OrderApprovalCommenter::class);

        $commenter->comment((int) $request->getId(), $buyer, 'Needed for the <script>x</script>Monday site visit');

        self::assertSame('Needed for the xMonday site visit', $this->fresh($request)->getBuyerComment());

        $this->expectException(OrderApprovalNotFoundException::class);
        $commenter->comment((int) $request->getId(), $approver, 'Not mine to write');
    }

    public function testADeletedBuyerLeavesNoAddressNorNameInTheRequests(): void
    {
        [$buyer] = $this->buyerAndApprover();
        $cart = $this->readyCart($buyer, '300');
        $cart->setGiftMessage('Happy birthday Zoe')->save();
        $request = $this->submit($cart, $buyer);
        self::assertSame('Happy birthday Zoe', $request->getGiftMessage());
        self::assertSame('Happy birthday Zoe', $this->getService(CustomerPersonalDataExporter::class)->export($buyer)['order_approval_requests'][0]['gift_message'] ?? null);
        $this->getService(OrderApprovalCommenter::class)->comment((int) $request->getId(), $buyer, 'For the new office');
        self::assertNotNull($request->getDeliveryAddress());
        $buyerId = (int) $buyer->getId();

        $this->dispatcher->dispatch(new CustomerEvent($buyer), TheliaEvents::CUSTOMER_DELETEACCOUNT);

        $this->fresh($request);
        self::assertNull($request->getCustomerId(), 'The account is gone.');
        self::assertNull($request->getDeliveryAddress());
        self::assertNull($request->getInvoiceAddress());
        self::assertNull($request->getBuyerComment());
        self::assertNull($request->getGiftMessage());
        self::assertSame(0, OrderApprovalRequestEventQuery::create()->filterByOrderApprovalRequestId($request->getId())->filterByActorType(OrderApprovalActor::CUSTOMER)->filterByActorName(null, \Propel\Runtime\ActiveQuery\Criteria::ISNOTNULL)->count(), 'The name of the buyer is gone from the history.');
        self::assertGreaterThan(0, $buyerId);
    }

    public function testAnErasedBuyerLeavesNoAddressNorNameInTheRequests(): void
    {
        [$buyer, $approver] = $this->buyerAndApprover();
        $cart = $this->readyCart($buyer, '300');
        $cart->setGiftMessage('Happy birthday Zoe')->save();
        $request = $this->submit($cart, $buyer);
        self::assertSame('Happy birthday Zoe', $request->getGiftMessage());
        self::assertSame('Happy birthday Zoe', $this->getService(CustomerPersonalDataExporter::class)->export($buyer)['order_approval_requests'][0]['gift_message'] ?? null);
        $this->getService(OrderApprovalCommenter::class)->comment((int) $request->getId(), $buyer, 'For the new office');
        self::assertNotNull($request->getDeliveryAddress());

        $this->getService(CustomerAnonymizer::class)->anonymize($buyer);

        $this->fresh($request);
        self::assertNull($request->getDeliveryAddress());
        self::assertNull($request->getInvoiceAddress());
        self::assertNull($request->getBuyerComment());
        self::assertNull($request->getGiftMessage());
        self::assertSame(OrderApprovalStatus::Cancelled->value, $request->getStatus(), 'The buyer left the company with the erasure.');
        self::assertSame(0, OrderApprovalRequestEventQuery::create()->filterByCustomerId($buyer->getId())->filterByActorName(null, \Propel\Runtime\ActiveQuery\Criteria::ISNOTNULL)->count());
        self::assertNotNull($approver->getId());
    }

    public function testAnApproverWhoStillDecidesIsNotPurgedAsAnIdleAccount(): void
    {
        [$buyer, $approver, $company] = $this->buyerAndApprover();
        $idleApprover = $this->buyerOf($company, 'approver');
        $request = $this->submit($this->readyCart($buyer, '300'), $buyer);
        $this->accept($request, $approver);

        foreach ([$approver, $idleApprover] as $customer) {
            $customer->setCreatedAt(new \DateTime('-400 days'))->save();
        }

        self::assertSame(1, $this->getService(CustomerPurger::class)->anonymizeAccountsWithoutOrder(365));
        CustomerTableMap::clearInstancePool();
        self::assertNull(CustomerQuery::create()->findPk($approver->getId())?->getAnonymizedAt(), 'The role orders nothing: deciding is how the account is used.');
        self::assertNotNull(CustomerQuery::create()->findPk($idleApprover->getId())?->getAnonymizedAt());
    }

    public function testAnApproverWhoOrderedLongAgoAndStillDecidesIsNotPurged(): void
    {
        [$buyer, $approver, $company] = $this->buyerAndApprover();
        $this->orderInTheBooks($approver, $company, '50', createdAt: new \DateTimeImmutable('-400 days'));
        $request = $this->submit($this->readyCart($buyer, '300'), $buyer);
        $this->accept($request, $approver);
        $purger = $this->getService(CustomerPurger::class);

        self::assertSame(0, $purger->countAccountsAfterLastOrder(365));

        OrderApprovalRequestEventQuery::create()->update(['CreatedAt' => new \DateTime('-400 days')]);

        self::assertSame(1, $purger->countAccountsAfterLastOrder(365), 'A decision as old as the order keeps nothing.');
    }
}
