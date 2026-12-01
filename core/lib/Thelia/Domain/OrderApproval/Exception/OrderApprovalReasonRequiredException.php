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
 * A refusal, or the closing of a request by the shop, is made with a reason the buyer reads.
 */
final class OrderApprovalReasonRequiredException extends OrderApprovalException
{
    public const string CODE = 'order-approval-reason-required';

    public function __construct(?\Throwable $previous = null)
    {
        parent::__construct('Please give the reason of the refusal.', previous: $previous);
    }

    public function errorCode(): string
    {
        return self::CODE;
    }
}
