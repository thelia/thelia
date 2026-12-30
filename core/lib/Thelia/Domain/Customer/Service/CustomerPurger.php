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

namespace Thelia\Domain\Customer\Service;

use Propel\Runtime\ActiveQuery\Criteria;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Thelia\Core\Event\Customer\CustomerAnonymizeEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Domain\OrderApproval\OrderApprovalStatus;
use Thelia\Domain\Quote\Enum\QuoteState;
use Thelia\Domain\Subscription\Enum\SubscriptionStatus;
use Thelia\Model\CustomerQuery;
use Thelia\Model\OrderReturnStatus;
use Thelia\Model\OrderReturnStatusQuery;

/**
 * Applies a retention period to customer accounts: past it, an account that
 * nobody uses anymore is anonymized rather than kept with its identity.
 *
 * An account is measured against two distinct periods, because an account
 * backed by orders is also backed by an accounting retention obligation:
 *
 *  - an account that never ordered ages from the day it was created;
 *  - an account that ordered ages from its most recent order.
 *
 * Either way, an account is in use, and kept, when:
 *
 *  - it took part in an order approval within the period, an approver who decides without ever
 *    ordering for one, or had a quote that moved within it;
 *  - something it asked for is still running, however old: a quote, an order approval, a return
 *    or a subscription. Belonging to a company is not a use by itself.
 *
 * Accounts already carrying the anonymization marker are skipped, so a job
 * that runs every night does its work once per account. The last administrator
 * of a company is purged like any other idle account: the erasure hands the
 * company to the buyer who joined first, or suspends it when nobody else is left.
 */
final readonly class CustomerPurger
{
    public function __construct(
        private EventDispatcherInterface $eventDispatcher,
    ) {
    }

    public function countAccountsWithoutOrder(int $days): int
    {
        return $this->accountsWithoutOrder($days)->count();
    }

    public function anonymizeAccountsWithoutOrder(int $days): int
    {
        return $this->anonymizeAll($this->accountsWithoutOrder($days));
    }

    public function countAccountsAfterLastOrder(int $days): int
    {
        return $this->accountsAfterLastOrder($days)->count();
    }

    public function anonymizeAccountsAfterLastOrder(int $days): int
    {
        return $this->anonymizeAll($this->accountsAfterLastOrder($days));
    }

    private function accountsWithoutOrder(int $days): CustomerQuery
    {
        $query = $this->identifiedAccounts()
            ->filterByCreatedAt($this->thresholdDate($days), Criteria::LESS_THAN);

        $query->useOrderNotExistsQuery()->endUse();

        return $this->withNothingRunning($this->withoutRecentActivity($query, $days));
    }

    private function accountsAfterLastOrder(int $days): CustomerQuery
    {
        $query = $this->identifiedAccounts();

        // An account with no order at all ages on the other period, so it is
        // excluded here rather than counted as idle since forever.
        $query->useOrderExistsQuery()->endUse();

        $query->useOrderNotExistsQuery('recent_order')
            ->filterByCreatedAt($this->thresholdDate($days), Criteria::GREATER_EQUAL)
            ->endUse();

        return $this->withNothingRunning($this->withoutRecentActivity($query, $days));
    }

    /**
     * An approver may not be allowed to order: deciding on the orders of the others is how
     * the account is used. A buyer who negotiates may not have ordered yet.
     */
    private function withoutRecentActivity(CustomerQuery $query, int $days): CustomerQuery
    {
        $query->useOrderApprovalRequestEventNotExistsQuery('recent_approval_activity')
            ->filterByCreatedAt($this->thresholdDate($days), Criteria::GREATER_EQUAL)
            ->endUse();

        $query->useQuoteNotExistsQuery('recent_quote')
            ->filterByUpdatedAt($this->thresholdDate($days), Criteria::GREATER_EQUAL)
            ->endUse();

        return $query;
    }

    /**
     * What was accepted and never ordered is over once the period has gone by: nothing closes it.
     */
    private function withNothingRunning(CustomerQuery $query): CustomerQuery
    {
        $query->useQuoteNotExistsQuery('running_quote')
            ->filterByState([QuoteState::Accepted->value, QuoteState::Rejected->value, QuoteState::Expired->value, QuoteState::Ordered->value], Criteria::NOT_IN)
            ->endUse();

        $query->useRequestedOrderApprovalNotExistsQuery('pending_approval')
            ->filterByStatus(OrderApprovalStatus::Pending->value)
            ->endUse();

        $query->useOrderReturnNotExistsQuery('running_return')
            ->filterByStatusId(OrderReturnStatusQuery::create()->findIdsNotStandingFor([
                OrderReturnStatus::CODE_REFUSED,
                OrderReturnStatus::CODE_SETTLED,
                OrderReturnStatus::CODE_EXPIRED,
            ]), Criteria::IN)
            ->endUse();

        $query->useSubscriptionNotExistsQuery('running_subscription')
            ->filterByStatus(SubscriptionStatus::Ended->value, Criteria::NOT_EQUAL)
            ->endUse();

        return $query;
    }

    private function identifiedAccounts(): CustomerQuery
    {
        return CustomerQuery::create()->filterByAnonymizedAt(null, Criteria::ISNULL);
    }

    /**
     * Anonymization goes through the event, so that the modules listening to
     * it erase their own data on a retention run exactly as they do when an
     * administrator triggers the operation by hand.
     */
    private function anonymizeAll(CustomerQuery $query): int
    {
        $anonymized = 0;

        foreach ($query->find() as $customer) {
            $this->eventDispatcher->dispatch(
                new CustomerAnonymizeEvent($customer),
                TheliaEvents::CUSTOMER_ANONYMIZE,
            );

            ++$anonymized;
        }

        return $anonymized;
    }

    private function thresholdDate(int $days): \DateTime
    {
        return (new \DateTime())->modify(\sprintf('-%d days', $days));
    }
}
