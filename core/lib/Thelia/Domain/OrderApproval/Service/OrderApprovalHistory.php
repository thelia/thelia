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

use Propel\Runtime\Connection\ConnectionInterface;
use Psr\Clock\ClockInterface;
use Thelia\Domain\OrderApproval\OrderApprovalActor;
use Thelia\Domain\OrderApproval\OrderApprovalEventAction;
use Thelia\Model\OrderApprovalRequestEvent;

/**
 * Writes one line of the history of a request: what happened, who did it, and what they wrote.
 *
 * An administrator who decides in place of an approver is written as an administrator, never as
 * a customer of the company: the two are told apart for good.
 */
final readonly class OrderApprovalHistory
{
    public function __construct(private ClockInterface $clock)
    {
    }

    public function record(int $requestId, OrderApprovalEventAction $action, OrderApprovalActor $actor, ?string $comment, ConnectionInterface $connection): void
    {
        (new OrderApprovalRequestEvent())
            ->setOrderApprovalRequestId($requestId)
            ->setAction($action->value)
            ->setActorType($actor->type)
            ->setCustomerId($actor->customerId)
            ->setAdminId($actor->adminId)
            ->setActorName(null === $actor->name || '' === $actor->name ? null : mb_substr($actor->name, 0, 255))
            ->setComment($comment)
            ->setCreatedAt($this->clock->now())
            ->save($connection);
    }
}
