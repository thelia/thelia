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

use Thelia\Domain\OrderApproval\DTO\OrderApprovalLineView;

/**
 * The request cannot be accepted: a product of it is no longer sold, or no longer in stock for
 * the quantity asked. The lines at fault are named, so that the approver can tell the buyer.
 */
final class OrderApprovalLinesUnavailableException extends OrderApprovalException
{
    public const string CODE = 'order-approval-lines-unavailable';

    /**
     * @param list<OrderApprovalLineView> $lines
     */
    public function __construct(public readonly array $lines, ?\Throwable $previous = null)
    {
        parent::__construct(
            'This approval request cannot be accepted: %lines can no longer be ordered.',
            ['%lines' => implode(', ', array_map(static fn (OrderApprovalLineView $line): string => $line->title, $lines))],
            $previous,
        );
    }

    public function errorCode(): string
    {
        return self::CODE;
    }
}
