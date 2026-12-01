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

namespace Thelia\Tests\Unit\Domain\OrderApproval;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\RequestStack;
use Thelia\Core\Translation\Translator;
use Thelia\Domain\Company\Checkout\Service\CompanySpendingJudge;
use Thelia\Domain\Company\CompanyPermission;
use Thelia\Domain\Company\DTO\CompanyMembership;
use Thelia\Domain\OrderApproval\Rule\AlwaysApproveRule;
use Thelia\Domain\OrderApproval\Rule\CompanyThresholdRule;
use Thelia\Domain\OrderApproval\Rule\OrderApprovalContext;
use Thelia\Domain\OrderApproval\Rule\OrderApprovalRuleInterface;
use Thelia\Domain\OrderApproval\Rule\OrderApprovalTrigger;
use Thelia\Domain\OrderApproval\Rule\OrderLimitRule;
use Thelia\Domain\OrderApproval\Rule\PeriodLimitRule;
use Thelia\Model\Cart;

/**
 * The four rules shipped with the core, each alone, together, and on a buyer none of them
 * concerns. Order limit 500, 2 000 over a month with 1 800 spent, threshold of the company 1 000.
 */
final class OrderApprovalRulesTest extends TestCase
{
    private int $spentReads = 0;

    protected function setUp(): void
    {
        new Translator(new RequestStack());
        $this->spentReads = 0;
    }

    public function testTheOrderLimitAloneTriggers(): void
    {
        $triggers = $this->evaluate($this->membership(orderLimit: '500.000000'), '600.000000');

        self::assertSame(['company-order-limit-exceeded'], $this->codes($triggers));
        self::assertSame(['limit' => '500', 'total' => '600'], $triggers[0]->details);
    }

    public function testThePeriodLimitAloneTriggersAndReadsWhatWasSpentOnce(): void
    {
        $triggers = $this->evaluate($this->membership(periodLimit: '2000.000000', period: 'month'), '300.000000');

        self::assertSame(['company-period-limit-exceeded'], $this->codes($triggers));
        self::assertSame(1, $this->spentReads);
    }

    public function testTheThresholdOfTheCompanyAloneTriggers(): void
    {
        $triggers = $this->evaluate($this->membership(threshold: '1000.000000'), '1000.010000');

        self::assertSame([CompanyThresholdRule::CODE], $this->codes($triggers));
        self::assertSame(['threshold' => '1000', 'total' => '1000.01'], $triggers[0]->details);
        self::assertSame([], $this->evaluate($this->membership(threshold: '1000.000000'), '1000.000000'), 'Reaching the threshold is not going over it.');
    }

    public function testAlwaysTriggersWhateverTheAmount(): void
    {
        self::assertSame([AlwaysApproveRule::CODE], $this->codes($this->evaluate($this->membership(always: true), '0.010000')));
        self::assertSame([AlwaysApproveRule::CODE], $this->codes($this->evaluate($this->membership(always: true), null)), 'Even before the cart is priced.');
    }

    public function testTwoRulesTriggerTogetherAndBothReasonsAreKept(): void
    {
        $triggers = $this->evaluate($this->membership(orderLimit: '500.000000', threshold: '400.000000'), '600.000000');

        self::assertSame(['company-order-limit-exceeded', CompanyThresholdRule::CODE], $this->codes($triggers));
    }

    public function testNoRuleTriggersForABuyerWithinEverything(): void
    {
        $triggers = $this->evaluate($this->membership(orderLimit: '500.000000', periodLimit: '2000.000000', period: 'month', threshold: '1000.000000'), '150.000000');

        self::assertSame([], $triggers);
    }

    public function testABuyerWithoutLimitsNorThresholdNorFlagIsConcernedByNoRuleAndNothingIsRead(): void
    {
        self::assertSame([], $this->evaluate($this->membership(), '99999.000000'));
        self::assertSame(0, $this->spentReads);
    }

    public function testACartNotPricedYetTriggersNoRuleThatNeedsAnAmount(): void
    {
        self::assertSame([], $this->evaluate($this->membership(orderLimit: '1.000000', periodLimit: '1.000000', period: 'month', threshold: '1.000000'), null));
    }

    public function testATriggerKeepsItsCodeMessageAndDetailsThroughItsStoredForm(): void
    {
        $trigger = new OrderApprovalTrigger('custom.rule', 'Because.', ['a' => 1]);

        self::assertEquals($trigger, OrderApprovalTrigger::fromArray(json_decode((string) json_encode($trigger->toArray()), true)));
    }

    /**
     * @return list<OrderApprovalTrigger>
     */
    private function evaluate(CompanyMembership $membership, ?string $total): array
    {
        $judge = new CompanySpendingJudge();
        $context = new OrderApprovalContext(new Cart(), $membership, $total, function (): string {
            ++$this->spentReads;

            return '1800.000000';
        });

        /** @var list<OrderApprovalRuleInterface> $rules */
        $rules = [new OrderLimitRule($judge), new PeriodLimitRule($judge), new CompanyThresholdRule(), new AlwaysApproveRule()];

        return array_values(array_filter(array_map(static fn (OrderApprovalRuleInterface $rule): ?OrderApprovalTrigger => $rule->evaluate($context), $rules)));
    }

    /**
     * @param list<OrderApprovalTrigger> $triggers
     *
     * @return list<string>
     */
    private function codes(array $triggers): array
    {
        return array_map(static fn (OrderApprovalTrigger $trigger): string => $trigger->code, $triggers);
    }

    private function membership(
        ?string $orderLimit = null,
        ?string $periodLimit = null,
        ?string $period = null,
        ?string $threshold = null,
        bool $always = false,
    ): CompanyMembership {
        return new CompanyMembership(1, 2, 'buyer', [CompanyPermission::ORDER_PLACE], true, true, $orderLimit, $periodLimit, $period, $threshold, $always);
    }
}
