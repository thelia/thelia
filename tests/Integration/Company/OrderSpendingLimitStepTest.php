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

namespace Thelia\Tests\Integration\Company;

use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;
use Thelia\Core\Template\Helper\FormatService;
use Thelia\Domain\Checkout\Exception\CheckoutException;
use Thelia\Domain\Checkout\Service\CheckoutProgressionService;
use Thelia\Domain\Checkout\Service\CheckoutValidationService;
use Thelia\Domain\Checkout\Service\Step\CheckoutStepProviderInterface;
use Thelia\Domain\Checkout\Service\Step\CheckoutStepViolationCollectorInterface;
use Thelia\Domain\Company\Checkout\CompanySpendingStepProvider;
use Thelia\Domain\Company\Checkout\Exception\CompanyOrderLimitExceededException;
use Thelia\Domain\Company\Checkout\Exception\CompanyOrderNotPermittedException;
use Thelia\Domain\Company\Checkout\Exception\CompanyPeriodLimitExceededException;
use Thelia\Domain\Company\Checkout\Exception\CompanySuspendedException;
use Thelia\Domain\Company\Checkout\Exception\CompanyWithoutBillingAddressException;
use Thelia\Domain\Company\Checkout\Service\CompanySpendingJudge;
use Thelia\Domain\Company\Checkout\Service\CompanySpendingReader;
use Thelia\Domain\Company\Checkout\Service\SpendingPeriod;
use Thelia\Domain\OrderApproval\Service\OrderApprovalRuleEvaluator;
use Thelia\Model\Cart;
use Thelia\Model\Company;
use Thelia\Model\Customer;
use Thelia\Model\OrderStatus;

/**
 * What a company lets a buyer order, asked of a cart at the step of the tunnel and of the API, and
 * which limits of the buyer the cart goes over.
 *
 * The step refuses what no approver can lift (a suspended company, no billing address, a role
 * that does not order). Going over a limit sends the order to an approver instead: order limit
 * 500, limit over a month 2 000, 1 800 already ordered this month and not cancelled, a cart of 600
 * goes over the first, one of 300 over the second, one of 150 over none.
 */
final class OrderSpendingLimitStepTest extends OrderCompanyTestCase
{
    public function testACartOverTheLimitOfAnOrderGoesOverIt(): void
    {
        [$buyer, $company] = $this->limitedBuyer();
        $this->alreadyOrdered($buyer, $company, '1800');

        $refusal = $this->exceededOf($this->cartOf($buyer, '600'));

        self::assertInstanceOf(CompanyOrderLimitExceededException::class, $refusal);
        self::assertStringContainsString('500', $refusal->getMessage());
        self::assertStringContainsString('600', $refusal->getMessage());
    }

    public function testACartThatMakesTheMonthGoOverItsLimitGoesOverIt(): void
    {
        [$buyer, $company] = $this->limitedBuyer();
        $this->alreadyOrdered($buyer, $company, '1800');

        $refusal = $this->exceededOf($this->cartOf($buyer, '300'));

        self::assertInstanceOf(CompanyPeriodLimitExceededException::class, $refusal);
        self::assertSame(['limit' => '2000', 'period' => 'month', 'spent' => '1800', 'total' => '300'], $refusal->violationDetails());
    }

    public function testACartWithinBothLimitsGoesOverNone(): void
    {
        [$buyer, $company] = $this->limitedBuyer();
        $this->alreadyOrdered($buyer, $company, '1800');

        self::assertNull($this->exceededOf($this->cartOf($buyer, '150')));
    }

    public function testABuyerWithoutLimitsOrdersAnyAmount(): void
    {
        $company = $this->company();
        $buyer = $this->buyerOf($company);
        $this->alreadyOrdered($buyer, $company, '1800');

        self::assertNull($this->exceededOf($this->cartOf($buyer, '5000')));
    }

    public function testAnOrderCancelledOrRefundedThisMonthIsNotCounted(): void
    {
        [$buyer, $company] = $this->limitedBuyer();
        $this->alreadyOrdered($buyer, $company, '1600');
        $this->moveTo($this->alreadyOrdered($buyer, $company, '400'), OrderStatus::CODE_CANCELED);
        $this->moveTo($this->alreadyOrdered($buyer, $company, '400'), OrderStatus::CODE_REFUNDED);

        // 1 600 + 300 = 1 900 within 2 000; counting the cancelled and the refunded ones it would be 2 700.
        self::assertNull($this->exceededOf($this->cartOf($buyer, '300')));
        // And an order that is only waiting for its payment is counted: 1 600 + 450 = 2 050.
        self::assertInstanceOf(CompanyPeriodLimitExceededException::class, $this->exceededOf($this->cartOf($buyer, '450')));
    }

    public function testAnOrderUnderAStatusOfTheShopThatStandsForCancelledOrRefundedIsNotCounted(): void
    {
        [$buyer, $company] = $this->limitedBuyer();
        $this->alreadyOrdered($buyer, $company, '1600');

        foreach ([OrderStatus::CODE_CANCELED, OrderStatus::CODE_REFUNDED] as $standsFor) {
            $status = $this->fixtures->orderStatus(['code' => 'shop-'.$standsFor.'-'.uniqid(), 'equivalentCode' => $standsFor]);
            $this->moveTo($this->alreadyOrdered($buyer, $company, '400'), (string) $status->getCode());
        }

        self::assertNull($this->exceededOf($this->cartOf($buyer, '300')), '1 600 + 300 = 1 900 within 2 000');

        // A status that stands for another one, or for itself, still counts.
        $paid = $this->fixtures->orderStatus(['code' => 'shop-paid-'.uniqid(), 'equivalentCode' => OrderStatus::CODE_PAID]);
        $own = $this->fixtures->orderStatus(['code' => 'shop-own-'.uniqid(), 'equivalentCode' => '']);
        $this->moveTo($this->alreadyOrdered($buyer, $company, '60'), (string) $paid->getCode());
        $this->moveTo($this->alreadyOrdered($buyer, $company, '60'), (string) $own->getCode());

        self::assertInstanceOf(CompanyPeriodLimitExceededException::class, $this->exceededOf($this->cartOf($buyer, '300')), '1 600 + 60 + 60 + 300 = 2 020');
    }

    public function testThePostageIsPartOfTheAmountJudged(): void
    {
        [$buyer] = $this->limitedBuyer();

        // 450 of goods and 100 of postage: 550, over the 500 of one order.
        self::assertInstanceOf(CompanyOrderLimitExceededException::class, $this->exceededOf($this->cartOf($buyer, '450', postage: '100')));
        self::assertNull($this->exceededOf($this->cartOf($buyer, '400', postage: '100')));
    }

    public function testTheAmountIsJudgedInTheDefaultCurrency(): void
    {
        [$buyer] = $this->limitedBuyer();
        $twoPerEuro = $this->fixtures->currency(['code' => 'XTS', 'rate' => 2.0]);

        // 1 000 in a currency worth half an euro is 500: the limit of an order, reached and not passed.
        self::assertNull($this->exceededOf($this->cartOf($buyer, '1000', currency: $twoPerEuro)));
        self::assertInstanceOf(CompanyOrderLimitExceededException::class, $this->exceededOf($this->cartOf($buyer, '1002', currency: $twoPerEuro)));
    }

    public function testTheOrdersOfThePeriodAreAddedInTheDefaultCurrencyToo(): void
    {
        [$buyer, $company] = $this->limitedBuyer();
        // 3 600 in a currency worth half an euro: 1 800 euros.
        $this->orderInTheBooks($buyer, $company, '3600', ['currencyRate' => 2.0]);

        self::assertInstanceOf(CompanyPeriodLimitExceededException::class, $this->exceededOf($this->cartOf($buyer, '300')));
        self::assertNull($this->exceededOf($this->cartOf($buyer, '150')));
    }

    public function testAnOrderIsCountedForWhatItWasChargedPostageIncludedAndDiscountRemoved(): void
    {
        [$buyer, $company] = $this->limitedBuyer();
        // 700 of goods, 100 of postage, 50 of discount: the buyer was charged 750.
        $order = $this->orderInTheBooks($buyer, $company, '700', ['postage' => '100']);
        $order->setDiscount('50')->save($this->getPropelConnection());

        $since = new \DateTimeImmutable('first day of this month 00:00:00');

        self::assertSame('750.000000', (new CompanySpendingReader())->spentSince((int) $company->getId(), (int) $buyer->getId(), $since));
        // 750 + 300 = 1 050, and the buyer may spend 2 000 over the month.
        self::assertNull($this->exceededOf($this->cartOf($buyer, '300')));
    }

    public function testOnlyTheOrdersTheBuyerPlacedForTheirCompanyAreCounted(): void
    {
        [$buyer, $company] = $this->limitedBuyer();
        $colleague = $this->buyerOf($company);
        $other = $this->company('Other');
        $this->orderInTheBooks($colleague, $company, '1800');
        $this->orderInTheBooks($buyer, $other, '1800');
        $this->orderInTheBooks($buyer, null, '1800');

        // A colleague's orders, the orders the buyer placed for another company and the ones of their own account are not theirs to this company.
        self::assertNull($this->exceededOf($this->cartOf($buyer, '300')));
    }

    public function testOnlyTheOrdersOfTheCurrentPeriodAreCounted(): void
    {
        $company = $this->company();
        $buyer = $this->buyerOf($company, orderLimit: '500', periodLimit: '600', period: 'week');
        // Wednesday 18 November 2026: the week started on Monday the 16th at midnight.
        $clock = new MockClock('2026-11-18 10:00:00');
        $this->orderInTheBooks($buyer, $company, '500', createdAt: new \DateTimeImmutable('2026-11-15 23:59:59'));

        self::assertNull($this->exceededOf($this->cartOf($buyer, '400'), $clock), 'Sunday night belongs to the week before.');

        $this->orderInTheBooks($buyer, $company, '500', createdAt: new \DateTimeImmutable('2026-11-16 00:00:00'));

        self::assertInstanceOf(CompanyPeriodLimitExceededException::class, $this->exceededOf($this->cartOf($buyer, '400'), $clock), 'Monday midnight belongs to this one.');
    }

    public function testASuspendedCompanyPlacesNothing(): void
    {
        [$buyer, $company] = $this->limitedBuyer();
        $this->facade->suspend($company);

        self::assertInstanceOf(CompanySuspendedException::class, $this->refusalOf($this->cartOf($buyer, '1')));
    }

    public function testACompanyWithoutBillingAddressPlacesNothing(): void
    {
        $buyer = $this->buyerOf($this->company(withBillingAddress: false));

        self::assertInstanceOf(CompanyWithoutBillingAddressException::class, $this->refusalOf($this->cartOf($buyer, '1')));
    }

    public function testARoleWithoutThePermissionToOrderPlacesNothing(): void
    {
        $company = $this->company();
        $approver = $this->buyerOf($company, 'approver');

        self::assertInstanceOf(CompanyOrderNotPermittedException::class, $this->refusalOf($this->cartOf($approver, '1')));
    }

    public function testTheStepIsLeftOutOfTheTunnelOfACustomerWithoutACompany(): void
    {
        $customer = $this->customer();
        $cart = $this->cartOf($customer, '5000');

        self::assertTrue($this->provider()->isSkippedFor($cart));
        self::assertNull($this->refusalOf($cart));
        self::assertSame([], $this->provider()->collectRefusals($cart));
    }

    public function testTheStepIsShownToTheBuyerOfACompany(): void
    {
        [$buyer] = $this->limitedBuyer();

        self::assertFalse($this->provider()->isSkippedFor($this->cartOf($buyer, '10')));
    }

    public function testACartNobodyOwnsIsLeftOutToo(): void
    {
        $cart = $this->cartOf($this->customer(), '10');
        $cart->setCustomerId(null)->save($this->getPropelConnection());

        self::assertTrue($this->provider()->isSkippedFor($cart));
    }

    public function testACartNotPricedYetIsOnlyJudgedOnTheCompany(): void
    {
        [$buyer, $company] = $this->limitedBuyer();
        $cart = $this->cartOf($buyer, '600');
        $cart->setDeliveryModuleId(null)->save($this->getPropelConnection());

        self::assertNull($this->refusalOf($cart), 'No carrier: the total is not known, and the placement judges the order once it is.');

        $this->facade->suspend($company);

        self::assertInstanceOf(CompanySuspendedException::class, $this->refusalOf($cart));
    }

    public function testTheStepAndTheApiNoLongerRefuseAnOrderOverTheLimitsTheOrderWaitsForAnApproverInstead(): void
    {
        [$buyer, $company] = $this->limitedBuyer();
        $this->alreadyOrdered($buyer, $company, '1800');
        $cart = $this->cartOf($buyer, '600');

        $violations = array_values(array_filter(
            $this->getService(CheckoutValidationService::class)->collectViolations($cart),
            static fn ($violation): bool => CompanySpendingStepProvider::CODE === $violation->stepCode,
        ));

        self::assertNull($this->refusalOf($cart), 'Going over a limit is no longer a refusal of the step.');
        self::assertSame([], $this->provider()->collectRefusals($cart));
        self::assertSame([], $violations);

        $triggers = $this->getService(OrderApprovalRuleEvaluator::class)->evaluate($cart);

        self::assertSame(['company-order-limit-exceeded', 'company-period-limit-exceeded'], array_map(static fn ($trigger): string => $trigger->code, $triggers), 'The order limit and the month are both over: both are reasons of the approval.');
        self::assertSame(['limit' => '500', 'total' => '600'], $triggers[0]->details);
    }

    public function testTheValidationOfTheTunnelLetsAnOrderOverTheLimitsThrough(): void
    {
        [$buyer, $company] = $this->limitedBuyer();
        $this->alreadyOrdered($buyer, $company, '1800');
        $cart = $this->cartOf($buyer, '300');

        foreach ($this->getService(CheckoutProgressionService::class)->providersInTunnelOrder() as $provider) {
            if (CompanySpendingStepProvider::CODE === $provider->code()) {
                $provider->check($cart);
            }
        }

        self::assertInstanceOf(CompanyPeriodLimitExceededException::class, $this->exceededOf($cart));
    }

    public function testTheStepIsDeclaredBetweenTheDeliveryAndThePayment(): void
    {
        $codes = array_map(
            static fn (CheckoutStepProviderInterface $provider): string => $provider->code(),
            $this->getService(CheckoutProgressionService::class)->providersInTunnelOrder(),
        );

        self::assertSame(['cart', 'delivery', 'company.spending_limit', 'credit.on_account', 'payment', 'confirmation'], $codes);
        self::assertInstanceOf(CheckoutStepViolationCollectorInterface::class, $this->provider());
    }

    /**
     * @return array{0: Customer, 1: Company}
     */
    private function limitedBuyer(): array
    {
        $company = $this->company();

        return [$this->buyerOf($company, orderLimit: '500.000000', periodLimit: '2000.000000', period: 'month'), $company];
    }

    private function alreadyOrdered(Customer $buyer, Company $company, string $amount): \Thelia\Model\Order
    {
        return $this->orderInTheBooks($buyer, $company, $amount);
    }

    private function refusalOf(Cart $cart): ?CheckoutException
    {
        try {
            $this->provider()->check($cart);
        } catch (CheckoutException $refusal) {
            return $refusal;
        }

        return null;
    }

    /**
     * The first limit of the buyer the cart goes over, judged as the rules of the approval judge it.
     */
    private function exceededOf(Cart $cart, ?ClockInterface $clock = null): ?CheckoutException
    {
        $clock ??= $this->getService(ClockInterface::class);
        $membership = $this->reader->membershipOf((int) $cart->getCustomerId());
        self::assertNotNull($membership);

        $judge = new CompanySpendingJudge($this->getService(FormatService::class));
        $total = $this->getService(OrderApprovalRuleEvaluator::class)->totalInDefaultCurrency($cart);

        return $judge->limitsExceededBy(
            $membership,
            $total,
            static fn (): string => (new CompanySpendingReader())->spentSince(
                $membership->companyId,
                $membership->customerId,
                SpendingPeriod::from((string) $membership->period)->startAt($clock->now()),
            ),
        )[0] ?? null;
    }

    private function provider(): CompanySpendingStepProvider
    {
        return new CompanySpendingStepProvider(
            $this->reader,
            new CompanySpendingJudge($this->getService(FormatService::class)),
        );
    }
}
