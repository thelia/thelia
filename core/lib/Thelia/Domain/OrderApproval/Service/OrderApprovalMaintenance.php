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
use Psr\Cache\CacheItemPoolInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Thelia\Domain\OrderApproval\Exception\OrderApprovalException;
use Thelia\Domain\OrderApproval\OrderApprovalActor;
use Thelia\Domain\OrderApproval\OrderApprovalEventAction;
use Thelia\Domain\OrderApproval\OrderApprovalSettings;
use Thelia\Domain\OrderApproval\OrderApprovalStatus;
use Thelia\Log\Tlog;
use Thelia\Model\Map\OrderApprovalRequestTableMap;
use Thelia\Model\OrderApprovalRequest;
use Thelia\Model\OrderApprovalRequestQuery;

/**
 * What the command of the order approval does each time it runs: write the expiry of the pending
 * requests past their delay, and remind the approvers of the ones about to expire. Both by bounded
 * batches, both safe to run again at any time: an expired request is not expired twice, a reminder
 * is not sent twice (the reminder is claimed on the row before it is sent). A reminder that did not
 * leave gives its claim back, and the next run tries the approvers it missed: the ones it reached
 * are kept in the cache until the request expires.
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
        #[Autowire(service: 'thelia.cache.sent_mails')]
        private CacheItemPoolInterface $sentMails,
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
        // A reminder that failed is due again at once: this run does not come back to it.
        $tried = [];

        do {
            $query = OrderApprovalRequestQuery::create()
                ->filterByStatus(OrderApprovalStatus::Pending->value)
                ->filterByRemindedAt(null, Criteria::ISNULL)
                ->filterByExpiresAt($now, Criteria::GREATER_THAN)
                ->filterByExpiresAt($now->modify(\sprintf('+%d hours', $hours)), Criteria::LESS_EQUAL)
                ->orderByExpiresAt()
                ->limit($batchSize);

            if ([] !== $tried) {
                $query->filterById($tried, Criteria::NOT_IN);
            }

            $requests = $query->find();

            foreach ($requests as $request) {
                $tried[] = (int) $request->getId();

                if ($this->claimTheReminder((int) $request->getId()) && $this->remind($request)) {
                    ++$reminded;
                }
            }
        } while ($requests->count() === $batchSize);

        return $reminded;
    }

    /**
     * @return bool whether this run reached the approvers it had to, or some of them
     */
    private function remind(OrderApprovalRequest $request): bool
    {
        $requestId = (int) $request->getId();
        // A request whose delay is extended is reminded again, to everyone.
        $item = $this->sentMails->getItem(\sprintf('order_approval_reminder.%d.%d', $requestId, $request->getExpiresAt()?->getTimestamp()));
        $reachedBefore = $item->isHit() ? $item->get() : [];

        try {
            ['reached' => $reached, 'missed' => $missed] = $this->notifier->remindApprovers($request, $reachedBefore);
        } catch (\Throwable $throwable) {
            Tlog::getInstance()->error(\sprintf('The approvers of the approval request %d could not be reminded: %s', $requestId, $throwable->getMessage()));
            $this->giveTheReminderBack($requestId);

            return false;
        }

        if ([] !== $reached) {
            $item->set([...$reachedBefore, ...$reached]);
            $item->expiresAt($request->getExpiresAt());
            $this->sentMails->save($item);
        }

        if ($missed > 0) {
            $this->giveTheReminderBack($requestId);
        }

        $done = [] !== $reached || 0 === $missed;

        // One line of history per reminder, written the first time it reaches someone.
        if ($done && [] === $reachedBefore) {
            $this->history->record($requestId, OrderApprovalEventAction::Reminded, OrderApprovalActor::system(), null, Propel::getWriteConnection(OrderApprovalRequestTableMap::DATABASE_NAME));
        }

        return $done;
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
        $statement = Propel::getWriteConnection(OrderApprovalRequestTableMap::DATABASE_NAME)
            ->prepare('UPDATE order_approval_request SET reminded_at = :now WHERE id = :id AND reminded_at IS NULL AND status = :pending');
        $statement->bindValue(':now', $this->clock->now()->format('Y-m-d H:i:s'));
        $statement->bindValue(':id', $requestId, \PDO::PARAM_INT);
        $statement->bindValue(':pending', OrderApprovalStatus::Pending->value);
        $statement->execute();

        return 1 === $statement->rowCount();
    }

    private function giveTheReminderBack(int $requestId): void
    {
        $statement = Propel::getWriteConnection(OrderApprovalRequestTableMap::DATABASE_NAME)
            ->prepare('UPDATE order_approval_request SET reminded_at = NULL WHERE id = :id');
        $statement->bindValue(':id', $requestId, \PDO::PARAM_INT);
        $statement->execute();
    }
}
