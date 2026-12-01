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
 * The note of the buyer is empty once its markup is removed.
 */
final class OrderApprovalCommentRequiredException extends OrderApprovalException
{
    public const string CODE = 'order-approval-comment-required';

    public function __construct(?\Throwable $previous = null)
    {
        parent::__construct('Please write a comment.', previous: $previous);
    }

    public function errorCode(): string
    {
        return self::CODE;
    }
}
