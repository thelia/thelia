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
 * The caller sees the request but may not decide on it: their role does not approve orders, or it is their own request and the shop does not let a buyer approve their own.
 */
final class OrderApprovalDecisionRefusedException extends OrderApprovalException
{
    public const string CODE = 'order-approval-decision-refused';

    public function __construct(?\Throwable $previous = null)
    {
        parent::__construct('You may not decide on this approval request.', previous: $previous);
    }

    public function errorCode(): string
    {
        return self::CODE;
    }
}
