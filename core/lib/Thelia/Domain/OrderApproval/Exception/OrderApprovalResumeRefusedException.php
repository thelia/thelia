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
 * The link that rebuilds the cart of an accepted request is refused, whatever the reason: a forged or altered signature, an expired link, a request of another buyer, a request not accepted, or one already ordered. The answer is the same in every case, so that the link tells nothing about any request.
 */
final class OrderApprovalResumeRefusedException extends OrderApprovalException
{
    public const string CODE = 'order-approval-resume-refused';

    public function __construct(?\Throwable $previous = null)
    {
        parent::__construct('This link is not valid or has expired.', previous: $previous);
    }

    public function errorCode(): string
    {
        return self::CODE;
    }
}
