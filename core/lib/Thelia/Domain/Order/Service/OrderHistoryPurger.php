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

namespace Thelia\Domain\Order\Service;

use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\Exception\PropelException;
use Thelia\Domain\Order\Enum\OrderHistoryEventType;
use Thelia\Model\Map\OrderHistoryTableMap;
use Thelia\Model\OrderHistoryQuery;

/**
 * Applies a retention period to the timestamped history of orders.
 *
 * The rows are dated by when the gesture happened, not by the age of the order,
 * so a long-running order keeps its recent entries and loses only the old ones.
 * Deleting an entry never touches the order it belongs to: the amounts, the
 * invoice number and the current status are the accounting record and live on
 * the order itself.
 */
class OrderHistoryPurger
{
    /**
     * @throws PropelException
     */
    public function purgeOrderHistory(int $days): int
    {
        return $this->expiredOrderHistory($days)->delete();
    }

    /**
     * @throws PropelException
     */
    public function countOrderHistory(int $days): int
    {
        return $this->expiredOrderHistory($days)->count();
    }

    /**
     * Every entry past the period but one: the status line a stock action wrote when the order
     * was placed, from no status, which is the only record that the stock left then
     * (Order::isStockTakenAtCreation()). Purged, an order still waiting for its cheque would have
     * its stock taken a second time when paid, and not put back when cancelled.
     *
     * The line is recognised on its decoded JSON, as the order reads it, so neither the order of
     * its keys nor its spaces matter. CASE evaluates JSON_VALID() first: MySQL refuses to read a
     * payload that is not JSON, and a module may write any text there.
     */
    private function expiredOrderHistory(int $days): OrderHistoryQuery
    {
        return OrderHistoryQuery::create()
            ->filterByCreatedAt($this->getThresholdDate($days), Criteria::LESS_THAN)
            ->where(
                'CASE WHEN '.OrderHistoryTableMap::COL_EVENT_TYPE.' = ? AND JSON_VALID('.OrderHistoryTableMap::COL_PAYLOAD.') THEN '
                .'COALESCE(JSON_TYPE(JSON_EXTRACT('.OrderHistoryTableMap::COL_PAYLOAD.", '$.from')), 'NULL') = 'NULL' "
                .'AND COALESCE(JSON_TYPE(JSON_EXTRACT('.OrderHistoryTableMap::COL_PAYLOAD.", '$.stock_action_id')), 'NULL') <> 'NULL' "
                .'ELSE 0 END = 0',
                OrderHistoryEventType::STATUS_CHANGED->value,
                \PDO::PARAM_STR,
            );
    }

    private function getThresholdDate(int $days): \DateTime
    {
        return (new \DateTime())->modify(\sprintf('-%d days', $days));
    }
}
