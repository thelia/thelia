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

use Symfony\Component\HttpFoundation\Request;
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Domain\OrderApproval\Exception\OrderApprovalException;
use Thelia\Domain\OrderApproval\OrderApprovalActor;
use Thelia\Model\Admin;
use Thelia\Model\AdminLog;
use Thelia\Model\OrderApprovalRequest;

/**
 * What an administrator does to a request from the back office: decide in place of an approver,
 * extend the delay, close a request that no longer has a purpose.
 *
 * The rights are the ones of the orders ({@see AdminResources::ORDER}): reading the requests asks
 * VIEW, every action here asks UPDATE, which the back office checks before calling. Each action is
 * written in the history of the request as the administrator's, never as an approver's, and in the
 * journal of the administration.
 */
final readonly class OrderApprovalAdministration
{
    public const string RESOURCE = AdminResources::ORDER;

    public function __construct(private OrderApprovalDecider $decider)
    {
    }

    /**
     * @throws OrderApprovalException
     */
    public function accept(int $requestId, Admin $admin, ?string $comment = null, ?Request $request = null): OrderApprovalRequest
    {
        $approval = $this->decider->accept($requestId, OrderApprovalActor::admin($admin), $comment);
        $this->log($requestId, \sprintf('Order approval request %d accepted in place of an approver of the company', $requestId), $admin, $request);

        return $approval;
    }

    /**
     * @throws OrderApprovalException
     */
    public function reject(int $requestId, Admin $admin, string $reason, ?Request $request = null): OrderApprovalRequest
    {
        $approval = $this->decider->reject($requestId, OrderApprovalActor::admin($admin), $reason);
        $this->log($requestId, \sprintf('Order approval request %d rejected in place of an approver of the company', $requestId), $admin, $request);

        return $approval;
    }

    /**
     * @throws OrderApprovalException
     * @throws \InvalidArgumentException when the new expiry is not later than now
     */
    public function extend(int $requestId, \DateTimeImmutable $expiresAt, Admin $admin, ?Request $request = null): OrderApprovalRequest
    {
        $approval = $this->decider->extend($requestId, $expiresAt, OrderApprovalActor::admin($admin));
        $this->log($requestId, \sprintf('Order approval request %d extended until %s', $requestId, $expiresAt->format('Y-m-d H:i')), $admin, $request);

        return $approval;
    }

    /**
     * @throws OrderApprovalException
     */
    public function close(int $requestId, Admin $admin, string $reason, ?Request $request = null): OrderApprovalRequest
    {
        $approval = $this->decider->cancel($requestId, OrderApprovalActor::admin($admin), $reason);
        $this->log($requestId, \sprintf('Order approval request %d closed', $requestId), $admin, $request);

        return $approval;
    }

    private function log(int $requestId, string $message, Admin $admin, ?Request $request): void
    {
        if (null === $request) {
            return;
        }

        AdminLog::append(self::RESOURCE, AccessManager::UPDATE, $message, $request, $admin, false, $requestId);
    }
}
