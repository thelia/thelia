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

use Propel\Runtime\Propel;
use Thelia\Domain\OrderApproval\Exception\OrderApprovalAlreadyDecidedException;
use Thelia\Domain\OrderApproval\Exception\OrderApprovalCommentRequiredException;
use Thelia\Domain\OrderApproval\Exception\OrderApprovalNotFoundException;
use Thelia\Domain\OrderApproval\OrderApprovalActor;
use Thelia\Domain\OrderApproval\OrderApprovalEventAction;
use Thelia\Domain\OrderApproval\OrderApprovalStatus;
use Thelia\Model\Customer;
use Thelia\Model\Map\OrderApprovalRequestTableMap;
use Thelia\Model\OrderApprovalRequest;
use Thelia\Model\OrderApprovalRequestQuery;

/**
 * The note the buyer leaves the approvers on the page that explains the wait. Only the buyer who
 * asked writes it, only while the request is pending; writing it again replaces it, and each note
 * stays in the history.
 */
final readonly class OrderApprovalCommenter
{
    public function __construct(
        private OrderApprovalExpiry $expiry,
        private OrderApprovalHistory $history,
    ) {
    }

    /**
     * @throws OrderApprovalNotFoundException        the request is not the customer's
     * @throws OrderApprovalAlreadyDecidedException  the request no longer waits
     * @throws OrderApprovalCommentRequiredException the note is empty once its markup is removed
     */
    public function comment(int $requestId, Customer $customer, string $comment): OrderApprovalRequest
    {
        $request = OrderApprovalRequestQuery::create()->findPk($requestId);

        if (null === $request || (int) $request->getCustomerId() !== (int) $customer->getId()) {
            throw new OrderApprovalNotFoundException();
        }

        $status = $this->expiry->statusOf($request);

        if (OrderApprovalStatus::Pending !== $status) {
            throw new OrderApprovalAlreadyDecidedException($status);
        }

        $comment = OrderApprovalText::clean($comment) ?? throw new OrderApprovalCommentRequiredException();
        $connection = Propel::getWriteConnection(OrderApprovalRequestTableMap::DATABASE_NAME);
        $connection->beginTransaction();

        try {
            $request->setBuyerComment($comment)->save($connection);
            $this->history->record($requestId, OrderApprovalEventAction::Commented, OrderApprovalActor::customer($customer), $comment, $connection);
            $connection->commit();
        } catch (\Throwable $throwable) {
            $connection->rollBack();

            throw $throwable;
        }

        return $request;
    }
}
