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
 * The delay of the request ran out, whether or not the expiry command has recorded it yet.
 */
final class OrderApprovalExpiredException extends OrderApprovalException
{
    public const string CODE = 'order-approval-expired';

    public function __construct(?\Throwable $previous = null)
    {
        parent::__construct('This approval request has expired: the buyer has to place the order again.', previous: $previous);
    }

    public function errorCode(): string
    {
        return self::CODE;
    }
}
