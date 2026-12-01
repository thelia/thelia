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

namespace Thelia\Domain\OrderApproval\Service;

use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\Propel;
use Psr\Clock\ClockInterface;
use Thelia\Domain\OrderApproval\Exception\OrderApprovalException;
use Thelia\Domain\OrderApproval\OrderApprovalActor;
use Thelia\Domain\OrderApproval\OrderApprovalEventAction;
use Thelia\Domain\OrderApproval\OrderApprovalSettings;
use Thelia\Domain\OrderApproval\OrderApprovalStatus;
use Thelia\Model\Map\OrderApprovalRequestTableMap;
use Thelia\Model\OrderApprovalRequestQuery;

/**
 * What the command of the order approval does each time it runs: write the expiry of the pending
 * requests past their delay, and remind the approvers of the ones about to expire. Both by bounded
 * batches, both safe to run again at any time: an expired request is not expired twice, a reminder
 * is not sent twice (the reminder is claimed on the row before it is sent).
 *
 * The expiry does not wait on this command to be true: a decision met after the delay is refused
 * anyway. The command writes it down and tells the buyer.
 */
final readonly class OrderApprovalMaintenance
{
    public const int DEFAULT_BATCH_SIZE = 100;

    public function __construct(
        private OrderApprovalDecider $decider,
        private OrderApprovalNotifier $notifier,
        private OrderApprovalHistory $history,
        private OrderApprovalSettings $settings,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return int the requests this run expired
     */
    public function expireDue(int $batchSize = self::DEFAULT_BATCH_SIZE): int
    {
        $expired = 0;
        $skipped = [];

        do {
            $ids = $this->due($batchSize, $skipped);

            foreach ($ids as $id) {
                try {
                    if ($this->decider->expire($id)) {
                        ++$expired;
                    } else {
                        $skipped[] = $id;
                    }
                } catch (OrderApprovalException) {
                    // Being decided at this very moment: the next run sees it again if it is still due.
                    $skipped[] = $id;
                }
            }
        } while (\count($ids) === $batchSize);

        return $expired;
    }

    /**
     * @return int the requests whose approvers this run reminded
     */
    public function remindDue(int $batchSize = self::DEFAULT_BATCH_SIZE): int
    {
        $hours = $this->settings->reminderHours();

        if (0 === $hours) {
            return 0;
        }

        $now = $this->clock->now();
        $reminded = 0;

        do {
            $requests = OrderApprovalRequestQuery::create()
                ->filterByStatus(OrderApprovalStatus::Pending->value)
                ->filterByRemindedAt(null, Criteria::ISNULL)
                ->filterByExpiresAt($now, Criteria::GREATER_THAN)
                ->filterByExpiresAt($now->modify(\sprintf('+%d hours', $hours)), Criteria::LESS_EQUAL)
                ->orderByExpiresAt()
                ->limit($batchSize)
                ->find();

            $claimed = 0;

            foreach ($requests as $request) {
                if (!$this->claimTheReminder((int) $request->getId())) {
                    continue;
                }

                $this->notifier->requestToApprovers($request, OrderApprovalNotifier::REMINDER);
                ++$claimed;
            }

            $reminded += $claimed;
            // A batch where another run claimed everything is not read again: the next run sees what is left.
        } while ($requests->count() === $batchSize && $claimed > 0);

        return $reminded;
    }

    /**
     * @param list<int> $skipped
     *
     * @return list<int>
     */
    private function due(int $batchSize, array $skipped): array
    {
        $query = OrderApprovalRequestQuery::create()
            ->filterByStatus(OrderApprovalStatus::Pending->value)
            ->filterByExpiresAt($this->clock->now(), Criteria::LESS_EQUAL)
            ->orderByExpiresAt()
            ->limit($batchSize)
            ->select(['Id']);

        if ([] !== $skipped) {
            $query->filterById($skipped, Criteria::NOT_IN);
        }

        return array_map(static fn (int|string $id): int => (int) $id, $query->find()->getData());
    }

    private function claimTheReminder(int $requestId): bool
    {
        $connection = Propel::getWriteConnection(OrderApprovalRequestTableMap::DATABASE_NAME);
        $connection->beginTransaction();

        try {
            $statement = $connection->prepare('UPDATE order_approval_request SET reminded_at = :now WHERE id = :id AND reminded_at IS NULL AND status = :pending');
            $statement->bindValue(':now', $this->clock->now()->format('Y-m-d H:i:s'));
            $statement->bindValue(':id', $requestId, \PDO::PARAM_INT);
            $statement->bindValue(':pending', OrderApprovalStatus::Pending->value);
            $statement->execute();

            $claimed = 1 === $statement->rowCount();

            if ($claimed) {
                $this->history->record($requestId, OrderApprovalEventAction::Reminded, OrderApprovalActor::system(), null, $connection);
            }

            $connection->commit();
        } catch (\Throwable $throwable) {
            $connection->rollBack();

            throw $throwable;
        }

        return $claimed;
    }
}
