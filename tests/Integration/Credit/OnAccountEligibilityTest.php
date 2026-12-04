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

namespace Thelia\Tests\Integration\Credit;

use Thelia\Domain\Credit\DTO\OnAccountStatus;
use Thelia\Domain\Credit\Service\OnAccountEligibility;
use Thelia\Domain\TradeTerms\PaymentDelayStart;
use Thelia\Model\Customer;
use Thelia\Model\CustomerQuery;

final class OnAccountEligibilityTest extends OnAccountCheckoutTestCase
{
    public function testAVisitorIsNotEntitled(): void
    {
        self::assertSame(OnAccountStatus::NotEntitled, $this->eligibility()->decide(null, '10')->status);
    }

    public function testAGuestIsNotEntitledEvenWithTermsAssignedToTheirRow(): void
    {
        $guest = $this->creditCustomer('1000');
        $guest->setIsGuest(1)->save($this->getPropelConnection());

        self::assertSame(OnAccountStatus::NotEntitled, $this->eligibility()->decide($guest, '10')->status);
    }

    public function testACustomerWithoutTermsIsNotEntitled(): void
    {
        self::assertSame(OnAccountStatus::NotEntitled, $this->eligibility()->decide($this->customer(), '10')->status);
    }

    public function testTermsWithoutALimitGiveNoRightToPayOnAccount(): void
    {
        $customer = $this->customer();
        $this->assignTo($this->terms('no-limit', ['PaymentDelayDays' => 30]), $customer);

        $decision = $this->eligibility()->decide($customer, '10');

        self::assertSame(OnAccountStatus::NotEntitled, $decision->status);
        self::assertNull($decision->paymentDelayDays);
    }

    public function testAnAmountWithinWhatIsLeftIsAvailableAndCarriesTheDelay(): void
    {
        $customer = $this->creditCustomer('1000', ['PaymentDelayStart' => 'end_of_month']);
        $this->outstandingOrder($customer, '700');

        $decision = $this->eligibility()->decide($customer, '300');

        self::assertSame(OnAccountStatus::Available, $decision->status, 'What is left is spent to the cent.');
        self::assertSame(30, $decision->paymentDelayDays);
        self::assertSame(PaymentDelayStart::EndOfMonth, $decision->paymentDelayStart);
    }

    public function testAnAmountOverWhatIsLeftIsOverTheLimit(): void
    {
        $customer = $this->creditCustomer('1000');
        $this->outstandingOrder($customer, '700');

        $decision = $this->eligibility()->decide($customer, '300.01');

        self::assertSame(OnAccountStatus::OverLimit, $decision->status);
        self::assertSame(30, $decision->paymentDelayDays, 'The delay is still given: the front can word its message.');
    }

    public function testABlockedAccountIsBlockedWhateverIsLeft(): void
    {
        $customer = $this->creditCustomer('1000');
        $this->stored($customer)->setCreditBlocked(1)->save($this->getPropelConnection());

        self::assertSame(OnAccountStatus::Blocked, $this->eligibility()->decide($customer, '1')->status);
    }

    public function testABlockIsStrongerThanAnOverrun(): void
    {
        $customer = $this->creditCustomer('1000');
        $this->stored($customer)->setCreditBlocked(1)->setCreditOverrideUntil(new \DateTimeImmutable('+1 day'))->save($this->getPropelConnection());

        self::assertSame(OnAccountStatus::Blocked, $this->eligibility()->decide($customer, '1')->status);
    }

    public function testARunningOverrunAllowsWhatTheLimitRefusesAndAnExpiredOneDoesNot(): void
    {
        $customer = $this->creditCustomer('1000');
        $this->stored($customer)->setCreditOverrideUntil(new \DateTimeImmutable('+1 day'))->save($this->getPropelConnection());

        self::assertSame(OnAccountStatus::Available, $this->eligibility()->decide($customer, '5000')->status);

        $this->stored($customer)->setCreditOverrideUntil(new \DateTimeImmutable('-1 minute'))->save($this->getPropelConnection());
        $this->getService(\Thelia\Domain\Credit\Service\OutstandingCalculator::class)->reset();

        self::assertSame(OnAccountStatus::OverLimit, $this->eligibility()->decide($customer, '5000')->status);
    }

    public function testTheDecisionForACartReadsWhatTheCheckoutCharges(): void
    {
        $customer = $this->creditCustomer('1000');
        $cart = $this->readyCart($customer, '1200');

        self::assertSame(OnAccountStatus::OverLimit, $this->eligibility()->decideForCart($cart)->status);
        self::assertSame('1200.000000', $this->eligibility()->amountOf($cart));

        $cart = $this->readyCart($customer, '900');

        self::assertSame(OnAccountStatus::Available, $this->eligibility()->decideForCart($cart)->status);
    }

    public function testTheDecisionCarriesNeitherTheLimitNorTheOutstanding(): void
    {
        $customer = $this->creditCustomer('1234.5');
        $this->outstandingOrder($customer, '10');

        $exposed = json_encode(get_object_vars($this->eligibility()->decide($customer, '99999')), \JSON_THROW_ON_ERROR);

        self::assertStringNotContainsString('1234', $exposed);
        self::assertSame(['status', 'paymentDelayDays', 'paymentDelayStart'], array_keys(get_object_vars($this->eligibility()->decide($customer, '1'))));
    }

    public function testADelayStartTheColumnShouldNotHoldCountsFromTheInvoiceDate(): void
    {
        $customer = $this->creditCustomer('1000', ['PaymentDelayStart' => 'end of month']);

        $decision = $this->eligibility()->decide($customer, '10');

        self::assertSame(OnAccountStatus::Available, $decision->status);
        self::assertSame(PaymentDelayStart::InvoiceDate, $decision->paymentDelayStart);
    }

    private function eligibility(): OnAccountEligibility
    {
        return $this->getService(OnAccountEligibility::class);
    }

    private function stored(Customer $customer): Customer
    {
        return CustomerQuery::create()->findPk($customer->getId()) ?? throw new \LogicException('Stored.');
    }

    private function outstandingOrder(Customer $customer, string $price): void
    {
        $order = $this->fixtures->order($customer);
        $this->fixtures->orderProduct($order, ['price' => $price, 'promoPrice' => $price]);
        $order->setOutstanding(1)->save($this->getPropelConnection());
    }
}
