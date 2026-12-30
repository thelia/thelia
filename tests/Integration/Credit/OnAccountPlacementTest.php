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

use Thelia\Core\Event\TheliaEvents;
use Thelia\Domain\Checkout\DTO\CheckoutPlacementRequest;
use Thelia\Domain\Checkout\Exception\CheckoutRefusedException;
use Thelia\Domain\Checkout\Service\CheckoutPlacementService;
use Thelia\Domain\Checkout\Service\ConsentProvider;
use Thelia\Domain\Credit\Checkout\Exception\CreditAccountBlockedException;
use Thelia\Domain\Credit\Checkout\Exception\CreditLimitExceededException;
use Thelia\Domain\Credit\Checkout\OnAccountCreditStepProvider;
use Thelia\Domain\Order\OrderFacade;
use Thelia\Domain\Payment\Service\OrderPaymentPartSettlement;
use Thelia\Model\Cart;
use Thelia\Model\ConsentQuery;
use Thelia\Model\Customer;
use Thelia\Model\CustomerQuery;
use Thelia\Model\Order;
use Thelia\Model\OrderQuery;
use Thelia\Tests\Support\Payment\InstantTestPaymentModule;
use Thelia\Tests\Support\Payment\UsesInstantPaymentModules;

/**
 * An order paid on account placed the way the checkout places it: judged against the credit of
 * the buyer under the lock of their account, and counted in the outstanding in its own transaction.
 */
final class OnAccountPlacementTest extends OnAccountCheckoutTestCase
{
    use UsesInstantPaymentModules;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (ConsentQuery::create()->filterByMandatory(1)->find($this->getPropelConnection()) as $consent) {
            $consent->setActive(0)->save($this->getPropelConnection());
        }

        $this->getService(ConsentProvider::class)->forgetCache();
    }

    protected function tearDown(): void
    {
        $this->getService(ConsentProvider::class)->forgetCache();
        $this->uninstallThePaymentModules(static::getContainer());

        parent::tearDown();
    }

    public function testTheOrderIsCountedInTheOutstandingInTheTransactionThatWritesIt(): void
    {
        $buyer = $this->creditCustomer('1000');

        $order = $this->placeOnAccount($this->readyCart($buyer, '400'), $buyer);

        // No ORDER_BEFORE_PAYMENT was sent: nothing but the placement could have flagged it.
        self::assertSame(1, $this->stored($order)->getOutstanding());
        self::assertSame('400.000000', $this->getService(\Thelia\Domain\Credit\Service\OutstandingCalculator::class)->outstandingWithoutMemo((int) $buyer->getId()));
    }

    public function testTheOutstandingTheRequestRemembersCountsTheOrderJustPlaced(): void
    {
        $buyer = $this->creditCustomer('1000');

        $this->placeOnAccount($this->readyCart($buyer, '400'), $buyer);

        // Judged before the flag, the remembered outstanding must not stay at 0 for the rest of the request.
        self::assertSame('400.000000', $this->getService(\Thelia\Domain\Credit\Service\OutstandingCalculator::class)->outstandingOf((int) $buyer->getId()));
    }

    public function testAnOrderPaidAnotherWayIsNotCounted(): void
    {
        $buyer = $this->creditCustomer('1000');

        $order = $this->place($this->readyCart($buyer, '400', $this->chequeModule()), $buyer);

        self::assertSame(0, $this->stored($order)->getOutstanding());
    }

    public function testAnOrderThatTakesTheOutstandingOverTheLimitIsRefused(): void
    {
        $buyer = $this->creditCustomer('1000');
        $this->outstandingOrder($buyer, '700');
        $cart = $this->readyCart($buyer, '400');

        try {
            $this->placeOnAccount($cart, $buyer);
            self::fail('The order went over the limit.');
        } catch (CreditLimitExceededException $refusal) {
            self::assertStringNotContainsString('1000', $refusal->getMessage());
            self::assertSame([], $refusal->violationDetails());
        }
    }

    public function testTheLastCentLeftIsSpent(): void
    {
        $buyer = $this->creditCustomer('1000');
        $this->outstandingOrder($buyer, '700');

        self::assertSame(1, $this->stored($this->placeOnAccount($this->readyCart($buyer, '300'), $buyer))->getOutstanding());
    }

    public function testABlockedAccountIsRefusedAtThePlacement(): void
    {
        $buyer = $this->creditCustomer('1000');
        $cart = $this->readyCart($buyer, '10');
        CustomerQuery::create()->findPk($buyer->getId())->setCreditBlocked(1)->save($this->getPropelConnection());

        $this->expectException(CreditAccountBlockedException::class);
        $this->placeOnAccount($cart, $buyer);
    }

    public function testARunningOverrunLetsTheOrderGoOverTheLimit(): void
    {
        $buyer = $this->creditCustomer('1000');
        $cart = $this->readyCart($buyer, '5000');
        CustomerQuery::create()->findPk($buyer->getId())->setCreditOverrideUntil(new \DateTimeImmutable('+1 day'))->save($this->getPropelConnection());

        self::assertSame(1, $this->stored($this->placeOnAccount($cart, $buyer))->getOutstanding());
    }

    public function testAnExpiredOverrunDoesNot(): void
    {
        $buyer = $this->creditCustomer('1000');
        $cart = $this->readyCart($buyer, '5000');
        CustomerQuery::create()->findPk($buyer->getId())->setCreditOverrideUntil(new \DateTimeImmutable('-1 minute'))->save($this->getPropelConnection());

        $this->expectException(CreditLimitExceededException::class);
        $this->placeOnAccount($cart, $buyer);
    }

    public function testAPlacementNotMadeAtTheKeyboardIsCountedAndNotBoundByTheLimit(): void
    {
        $buyer = $this->creditCustomer('1000');
        $cart = $this->readyCart($buyer, '5000');

        $order = $this->placeOnAccount($cart, $buyer, atTheKeyboard: false);

        self::assertSame(1, $this->stored($order)->getOutstanding());
    }

    public function testTheOutstandingThatMovedBetweenTheCheckoutAndTheWritingIsJudgedAgain(): void
    {
        $buyer = $this->creditCustomer('1000');
        $cart = $this->readyCart($buyer, '400');

        // The checkout read the outstanding as empty; another order of the same buyer is counted before this one is written.
        $this->listen(TheliaEvents::ORDER_PAY, function () use ($buyer): void {
            $this->outstandingOrder($buyer, '800');
        }, 1024);

        try {
            $this->getService(CheckoutPlacementService::class)->place(new CheckoutPlacementRequest($cart, $buyer, $this->fixtures->currency(), $this->fixtures->lang(), []));
            self::fail('The limit was used up and the order was placed.');
        } catch (CheckoutRefusedException $refusal) {
            self::assertCount(1, $refusal->violations);
            self::assertSame(OnAccountCreditStepProvider::CODE, $refusal->violations[0]->stepCode);
            self::assertSame('credit-limit-exceeded', $refusal->violations[0]->code);
        }
    }

    public function testTheCheckoutRefusesACartOverTheLimitBeforeAnythingIsWritten(): void
    {
        $buyer = $this->creditCustomer('1000');
        $cart = $this->readyCart($buyer, '1500');

        try {
            $this->getService(CheckoutPlacementService::class)->place(new CheckoutPlacementRequest($cart, $buyer, $this->fixtures->currency(), $this->fixtures->lang(), []));
            self::fail('A cart over the limit was placed.');
        } catch (CheckoutRefusedException $refusal) {
            self::assertContains('credit-limit-exceeded', array_map(static fn ($violation): string => $violation->code, $refusal->violations));
            self::assertContains(OnAccountCreditStepProvider::CODE, array_map(static fn ($violation): string => $violation->stepCode, $refusal->violations));
        }

        self::assertNull(OrderQuery::create()->filterByCartId($cart->getId())->findOne());
    }

    public function testTheStepSaysWhyAndIsLeftOutOfACartPaidAnotherWay(): void
    {
        $step = $this->getService(OnAccountCreditStepProvider::class);
        $buyer = $this->creditCustomer('1000');

        self::assertTrue($step->isSkippedFor($this->readyCart($buyer, '10', $this->chequeModule())));
        self::assertSame([], $step->collectRefusals($this->readyCart($buyer, '10', $this->chequeModule())));

        $over = $this->readyCart($buyer, '2000');
        self::assertFalse($step->isSkippedFor($over));
        self::assertSame(['credit-limit-exceeded'], array_map(static fn ($refusal): string => $refusal->violationCode(), $step->collectRefusals($over)));

        self::assertSame([], $step->collectRefusals($this->readyCart($buyer, '10')));

        $stranger = $this->customer();
        self::assertSame(['credit-on-account-not-entitled'], array_map(static fn ($refusal): string => $refusal->violationCode(), $step->collectRefusals($this->readyCart($stranger, '10'))));

        CustomerQuery::create()->findPk($buyer->getId())->setCreditBlocked(1)->save($this->getPropelConnection());
        $this->getService(\Thelia\Domain\Credit\Service\OutstandingCalculator::class)->reset();
        self::assertSame(['credit-account-blocked'], array_map(static fn ($refusal): string => $refusal->violationCode(), $step->collectRefusals($this->readyCart($buyer, '10'))));
    }

    public function testAnOrderAGiftCardPaysInFullIsNeitherJudgedNorCounted(): void
    {
        $buyer = $this->creditCustomer('50');
        $giftCard = $this->installPaymentModule(InstantTestPaymentModule::class, static::getContainer(), $this->getPropelConnection());
        InstantTestPaymentModule::$appliedAmount = '500';

        $order = $this->stored($this->placeOnAccount($this->readyCart($buyer, '100'), $buyer));

        self::assertSame($giftCard->getId(), $order->getPaymentModuleId());
        self::assertSame(0, $order->getOutstanding());
    }

    public function testACartWithNothingLeftToPayIsNotJudgedOnALimitAlreadyExceeded(): void
    {
        $buyer = $this->creditCustomer('1000');
        $this->outstandingOrder($buyer, '1200');
        $this->installPaymentModule(InstantTestPaymentModule::class, static::getContainer(), $this->getPropelConnection());
        InstantTestPaymentModule::$appliedAmount = '1500';
        $cart = $this->readyCart($buyer, '1500');

        self::assertSame([], $this->getService(OnAccountCreditStepProvider::class)->collectRefusals($cart));

        $order = $this->placeOnAccount($cart, $buyer);
        self::assertNotNull($this->stored($order)->getRef());

        CustomerQuery::create()->findPk($buyer->getId())->setCreditBlocked(1)->save($this->getPropelConnection());
        self::assertCount(1, $this->getService(OnAccountCreditStepProvider::class)->collectRefusals($cart), 'A blocked account stays refused.');
    }

    public function testACartThatCostsNothingIsPlacedOnAnAccountOverItsLimit(): void
    {
        $buyer = $this->creditCustomer('1000');
        $this->outstandingOrder($buyer, '1200');
        $cart = $this->readyCart($buyer, '0');

        self::assertSame([], $this->getService(OnAccountCreditStepProvider::class)->collectRefusals($cart));
        self::assertNotNull($this->stored($this->placeOnAccount($cart, $buyer))->getRef());
    }

    public function testTheShareOfAGiftCardIsNotJudgedAgainstTheLimitNorCounted(): void
    {
        $buyer = $this->creditCustomer('1000');
        $this->installPaymentModule(InstantTestPaymentModule::class, static::getContainer(), $this->getPropelConnection());
        InstantTestPaymentModule::$appliedAmount = '500';
        $cart = $this->readyCart($buyer, '1500');

        self::assertSame([], $this->getService(OnAccountCreditStepProvider::class)->collectRefusals($cart));

        $order = $this->placeOnAccount($cart, $buyer);

        self::assertSame(1, $this->stored($order)->getOutstanding());

        $this->getService(OrderPaymentPartSettlement::class)->settleInstantPartsOf($order);
        self::assertSame('1000.000000', $this->getService(\Thelia\Domain\Credit\Service\OutstandingCalculator::class)->outstandingWithoutMemo((int) $buyer->getId()));
    }

    public function testWhatAGiftCardLeavesOverTheLimitIsRefusedByTheStepAndAtThePlacement(): void
    {
        $buyer = $this->creditCustomer('1000');
        $this->installPaymentModule(InstantTestPaymentModule::class, static::getContainer(), $this->getPropelConnection());
        InstantTestPaymentModule::$appliedAmount = '499.99';
        $cart = $this->readyCart($buyer, '1500');

        self::assertCount(1, $this->getService(OnAccountCreditStepProvider::class)->collectRefusals($cart));

        $this->expectException(CreditLimitExceededException::class);
        $this->placeOnAccount($cart, $buyer);
    }

    private function placeOnAccount(Cart $cart, Customer $buyer, bool $atTheKeyboard = true): Order
    {
        return $this->getService(OrderFacade::class)->createOrder(
            $this->dispatcher,
            $this->sessionOrder()->setPaymentModuleId($this->onAccountModule()->getId()),
            $this->fixtures->currency(),
            $this->fixtures->lang(),
            $cart,
            $buyer,
            useOrderDefinedAddresses: true,
            recordConsentAnswers: $atTheKeyboard,
        );
    }

    private function stored(Order $order): Order
    {
        return OrderQuery::create()->findPk($order->getId()) ?? throw new \LogicException('Stored.');
    }

    private function outstandingOrder(Customer $customer, string $price): void
    {
        $order = $this->fixtures->order($customer);
        $this->fixtures->orderProduct($order, ['price' => $price, 'promoPrice' => $price]);
        $order->setOutstanding(1)->save($this->getPropelConnection());
    }
}
