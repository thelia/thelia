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

namespace Thelia\Domain\OrderApproval\Rule;

/**
 * A reason for the order of a buyer of a company to wait for an approver.
 *
 * Every rule is asked once per attempt to pay, never when the cart is shown. A rule that
 * triggers answers why; the request is created when at least one does, and keeps every answer.
 * A module adds its own rule by implementing this interface: the service is tagged
 * `thelia.order_approval.rule` by autoconfiguration and handed to the evaluator by
 * {@see \Thelia\Core\DependencyInjection\Compiler\RegisterOrderApprovalRulePass}.
 */
interface OrderApprovalRuleInterface
{
    /**
     * A stable machine name, kept on the request with its message.
     */
    public function code(): string;

    public function evaluate(OrderApprovalContext $context): ?OrderApprovalTrigger;
}
