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

use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;
use Thelia\Domain\Company\Checkout\Service\CompanySpendingJudge;

/**
 * The order goes over the limit the buyer has for a single order.
 */
#[AsTaggedItem(priority: 40)]
final readonly class OrderLimitRule implements OrderApprovalRuleInterface
{
    public const string CODE = 'company.order_limit';

    public function __construct(private CompanySpendingJudge $judge)
    {
    }

    public function code(): string
    {
        return self::CODE;
    }

    public function evaluate(OrderApprovalContext $context): ?OrderApprovalTrigger
    {
        $exceeded = $this->judge->orderLimitExceededBy($context->membership, $context->total);

        return null === $exceeded ? null : OrderApprovalTrigger::fromRefusal($exceeded);
    }
}
