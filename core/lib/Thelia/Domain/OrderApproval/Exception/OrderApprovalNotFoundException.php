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
 * The request does not exist, or the caller may not see it: the two are answered alike, so that nobody learns that a request of another company exists.
 */
final class OrderApprovalNotFoundException extends OrderApprovalException
{
    public const string CODE = 'order-approval-not-found';

    public function __construct(?\Throwable $previous = null)
    {
        parent::__construct('This approval request does not exist or is not yours to see.', previous: $previous);
    }

    public function errorCode(): string
    {
        return self::CODE;
    }
}
