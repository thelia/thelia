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
 * The order, with what the buyer already ordered for the company over the period, goes over
 * the limit the buyer has for the period.
 */
#[AsTaggedItem(priority: 30)]
final readonly class PeriodLimitRule implements OrderApprovalRuleInterface
{
    public const string CODE = 'company.period_limit';

    public function __construct(private CompanySpendingJudge $judge)
    {
    }

    public function code(): string
    {
        return self::CODE;
    }

    public function evaluate(OrderApprovalContext $context): ?OrderApprovalTrigger
    {
        $exceeded = $this->judge->periodLimitExceededBy($context->membership, $context->total, $context->spentInPeriod(...));

        return null === $exceeded ? null : OrderApprovalTrigger::fromRefusal($exceeded);
    }
}
