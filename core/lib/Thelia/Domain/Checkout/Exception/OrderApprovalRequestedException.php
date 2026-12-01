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

namespace Thelia\Domain\Checkout\Exception;

use Thelia\Model\OrderApprovalRequest;

/**
 * The order was not placed: a rule of the company of the buyer sent it to an approver. The cart
 * is frozen in the request and emptied; nothing was charged.
 *
 * Not a failure of the buyer: a theme sends them to the page that explains the wait
 * (`approvalRequestId` names the request), the front API answers 202 with the request. A theme
 * that does not know about approvals shows the message, which says what happened.
 */
final class OrderApprovalRequestedException extends CheckoutException
{
    public const string VIOLATION_CODE = 'order-approval-requested';

    public function __construct(public readonly OrderApprovalRequest $request, ?\Throwable $previous = null)
    {
        parent::__construct('Your order has been sent to an approver of your company. You will receive an e-mail once it is decided.', 0, $previous);
    }

    public function violationCode(): string
    {
        return self::VIOLATION_CODE;
    }

    public function violationDetails(): array
    {
        return ['approvalRequestId' => (int) $this->request->getId()];
    }
}
