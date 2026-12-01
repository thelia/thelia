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

namespace Thelia\Domain\OrderApproval\Exception;

use Thelia\Domain\OrderApproval\OrderApprovalStatus;

/**
 * The request is no longer pending: another decision, the expiry or the shop closed it first.
 */
final class OrderApprovalAlreadyDecidedException extends OrderApprovalException
{
    public const string CODE = 'order-approval-already-decided';

    public function __construct(public readonly OrderApprovalStatus $status, ?\Throwable $previous = null)
    {
        parent::__construct('This approval request has already been closed (%status).', ['%status' => $status->value], $previous);
    }

    public function errorCode(): string
    {
        return self::CODE;
    }
}
