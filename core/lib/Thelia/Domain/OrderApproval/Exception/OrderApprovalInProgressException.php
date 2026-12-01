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

/**
 * Another request holds the lock of the approval request: a decision, or the rebuilding of the cart, is under way.
 */
final class OrderApprovalInProgressException extends OrderApprovalException
{
    public const string CODE = 'order-approval-in-progress';

    public function __construct(?\Throwable $previous = null)
    {
        parent::__construct('This approval request is being handled by someone else at this very moment. Please try again.', previous: $previous);
    }

    public function errorCode(): string
    {
        return self::CODE;
    }
}
