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

namespace Thelia\Domain\OrderApproval\Event;

use Symfony\Contracts\EventDispatcher\Event;
use Thelia\Domain\OrderApproval\OrderApprovalActor;
use Thelia\Domain\OrderApproval\OrderApprovalEventAction;
use Thelia\Model\OrderApprovalRequest;

/**
 * A request that was just created, decided or closed, as it now stands in the database; sent
 * once the transaction that wrote it is committed.
 */
final class OrderApprovalRequestEvent extends Event
{
    public function __construct(
        private readonly OrderApprovalRequest $request,
        private readonly OrderApprovalEventAction $action,
        private readonly OrderApprovalActor $actor,
    ) {
    }

    public function getRequest(): OrderApprovalRequest
    {
        return $this->request;
    }

    public function getAction(): OrderApprovalEventAction
    {
        return $this->action;
    }

    public function getActor(): OrderApprovalActor
    {
        return $this->actor;
    }
}
