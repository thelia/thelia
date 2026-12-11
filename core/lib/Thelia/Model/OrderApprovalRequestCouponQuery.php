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

namespace Thelia\Model;

use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Exception\PropelException;
use Propel\Runtime\Propel;
use Thelia\Domain\OrderApproval\OrderApprovalStatus;
use Thelia\Model\Base\OrderApprovalRequestCouponQuery as BaseOrderApprovalRequestCouponQuery;
use Thelia\Model\Map\OrderApprovalRequestTableMap;

class OrderApprovalRequestCouponQuery extends BaseOrderApprovalRequestCouponQuery
{
    /**
     * How many usages of the coupon the requests still open hold: waiting for a decision and not
     * past their delay, or accepted and not ordered.
     *
     * @param int|null $customerId only the requests of this buyer, for a coupon counted per customer
     *
     * @throws PropelException
     */
    public function countUsagesHeldByOpenRequests(Coupon $coupon, ?int $customerId = null, ?ConnectionInterface $connection = null): int
    {
        $sql = 'SELECT COUNT(*) FROM order_approval_request_coupon held
            INNER JOIN order_approval_request request ON request.id = held.order_approval_request_id
            WHERE held.coupon_id = :coupon_id
            AND request.order_id IS NULL
            AND ((request.status = :pending AND request.expires_at > :now) OR request.status = :accepted)';
        $parameters = [
            ':coupon_id' => (int) $coupon->getId(),
            ':pending' => OrderApprovalStatus::Pending->value,
            ':accepted' => OrderApprovalStatus::Accepted->value,
            ':now' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
        ];

        if (null !== $customerId) {
            $sql .= ' AND request.customer_id = :customer_id';
            $parameters[':customer_id'] = $customerId;
        }

        $connection ??= Propel::getServiceContainer()->getWriteConnection(OrderApprovalRequestTableMap::DATABASE_NAME);
        $statement = $connection->prepare($sql);
        $statement->execute($parameters);

        return (int) $statement->fetchColumn();
    }
}
