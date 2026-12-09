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

namespace Thelia\Domain\OrderReturn\Service;

use Propel\Runtime\ActiveQuery\Criteria;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Thelia\Core\Event\OrderReturn\OrderReturnEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Domain\OrderReturn\Exception\ReturnNotAllowedException;
use Thelia\Model\Map\OrderReturnTableMap;
use Thelia\Model\OrderReturnQuery;
use Thelia\Model\OrderReturnStatus;
use Thelia\Model\OrderReturnStatusQuery;

/**
 * Expires the return requests the merchant never answered, so that they stop holding the
 * returnable quantity of their order. Each one moves through the status update of every
 * other transition: history, e-mail to the customer and freed quantity come with it.
 */
final readonly class UnansweredRequestExpirer
{
    public function __construct(
        private ReturnEligibilityChecker $eligibility,
        private EventDispatcherInterface $dispatcher,
    ) {
    }

    /**
     * The requests left unchanged for longer than the configured delay, oldest id first;
     * none when the delay is 0.
     *
     * @return list<int>
     */
    public function overdueRequestIds(\DateTimeImmutable $now): array
    {
        $days = $this->eligibility->unansweredRequestDays();
        $requestedStatusIds = $this->requestedStatusIds();

        if (0 === $days || [] === $requestedStatusIds) {
            return [];
        }

        /** @var list<int|string> $ids */
        $ids = OrderReturnQuery::create()
            ->filterByStatusId($requestedStatusIds, Criteria::IN)
            ->filterByUpdatedAt($now->modify(\sprintf('-%d days', $days)), Criteria::LESS_THAN)
            ->orderById()
            ->select([OrderReturnTableMap::COL_ID])
            ->find()
            ->getData();

        return array_map(intval(...), $ids);
    }

    /**
     * Expires one request; false when it is gone or no longer a request, answered between
     * the reading of the overdue ones and its turn.
     */
    public function expire(int $returnId): bool
    {
        $return = OrderReturnQuery::create()->findPk($returnId);
        $expired = OrderReturnStatusQuery::create()->findOneByCodeCached(OrderReturnStatus::CODE_EXPIRED);

        if (null === $return || null === $expired) {
            return false;
        }

        $event = (new OrderReturnEvent($return))
            ->setTargetStatusId((int) $expired->getId())
            ->setExpectedStatusCode(OrderReturnStatus::CODE_REQUESTED);

        try {
            $this->dispatcher->dispatch($event, TheliaEvents::ORDER_RETURN_UPDATE_STATUS);
        } catch (ReturnNotAllowedException) {
            return false;
        }

        return true;
    }

    /**
     * @return list<int> the statuses that stand for a request, custom equivalents included
     */
    private function requestedStatusIds(): array
    {
        $ids = [];

        foreach (OrderReturnStatusQuery::create()->find() as $status) {
            if ($status->hasStatusHelper(OrderReturnStatus::CODE_REQUESTED)) {
                $ids[] = (int) $status->getId();
            }
        }

        return $ids;
    }
}
