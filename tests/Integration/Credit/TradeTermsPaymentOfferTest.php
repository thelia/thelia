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

use Thelia\Core\Event\Payment\IsValidPaymentEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Core\Template\Loop\LoopExecutor;
use Thelia\Domain\Cart\Service\CartGuard;
use Thelia\Domain\Checkout\Exception\InvalidPaymentException;
use Thelia\Domain\Module\Payment\PaymentModuleService;
use Thelia\Model\Customer;
use Thelia\Model\CustomerQuery;
use Thelia\Model\LangQuery;
use Thelia\Model\Module;
use Thelia\Tests\Support\Order\RecordsStatements;

/**
 * The payment options of a customer with trade terms, as the API provider, the payment loop and
 * the guard of the placement build them.
 */
final class TradeTermsPaymentOfferTest extends OnAccountCheckoutTestCase
{
    use RecordsStatements;

    public function testThePaymentOnAccountIsOfferedWithinTheLimitThenTakenOutOnceTheCartGoesOver(): void
    {
        $customer = $this->creditCustomer('1000');
        $this->signIn($customer, $this->readyCart($customer, '300'));

        self::assertContains($this->onAccountModule()->getId(), $this->validIds());

        $this->outstandingOrder($customer, '800');

        self::assertNotContains($this->onAccountModule()->getId(), $this->validIds(), 'Outstanding 800 and a cart of 300 go over 1000.');
        self::assertContains($this->chequeModule()->getId(), $this->validIds(), 'The other modules are not touched.');
    }

    public function testABlockedCustomerIsNotOfferedThePaymentOnAccount(): void
    {
        $customer = $this->creditCustomer('1000');
        CustomerQuery::create()->findPk($customer->getId())->setCreditBlocked(1)->save($this->getPropelConnection());
        $this->signIn($customer, $this->readyCart($customer, '10'));

        self::assertNotContains($this->onAccountModule()->getId(), $this->validIds());
    }

    public function testARunningOverrunKeepsTheModuleOfferedAndAnExpiredOneDoesNot(): void
    {
        $customer = $this->creditCustomer('1000');
        $stored = CustomerQuery::create()->findPk($customer->getId());
        $stored->setCreditOverrideUntil(new \DateTimeImmutable('+1 day'))->save($this->getPropelConnection());
        $this->signIn($customer, $this->readyCart($customer, '5000'));

        self::assertContains($this->onAccountModule()->getId(), $this->validIds());

        $stored->setCreditOverrideUntil(new \DateTimeImmutable('-1 minute'))->save($this->getPropelConnection());

        self::assertNotContains($this->onAccountModule()->getId(), $this->validIds());
    }

    public function testAVisitorAndACustomerWithoutTermsAreNeverOfferedThePaymentOnAccount(): void
    {
        $customer = $this->customer();
        $this->signIn($customer, $this->readyCart($customer, '10'));
        self::assertNotContains($this->onAccountModule()->getId(), $this->validIds());

        $this->signIn(null, $this->fixtures->cart());
        self::assertNotContains($this->onAccountModule()->getId(), $this->validIds());
    }

    public function testTheApiTellsWhyButNeverByHowMuch(): void
    {
        $customer = $this->creditCustomer('1000');
        $this->signIn($customer, $this->readyCart($customer, '2000'));

        $onAccount = $this->apiModule($this->onAccountModule());

        self::assertFalse($onAccount->getValid());
        self::assertSame(['status' => 'over_limit', 'paymentDelayDays' => 30, 'paymentDelayStart' => 'invoice_date'], $onAccount->getOnAccount());
        self::assertNull($this->apiModule($this->chequeModule())->getOnAccount());

        $visitor = $this->customer();
        $this->signIn($visitor, $this->readyCart($visitor, '10'));
        self::assertNull($this->apiModule($this->onAccountModule())->getOnAccount(), 'Not entitled: nothing is said.');
    }

    public function testTheApiSaysNothingOfThePaymentOnAccountWhenTheTermsCloseIt(): void
    {
        $customer = $this->customer();
        $terms = $this->terms('credit-no-account', ['CreditLimit' => '1000', 'PaymentDelayDays' => 30]);
        $this->moduleRule($terms, $this->onAccountModule(), 'deny');
        $this->assignTo($terms, $customer);
        $this->signIn($customer, $this->readyCart($customer, '2000'));

        self::assertNull($this->apiModule($this->onAccountModule())->getOnAccount(), 'A module the terms deny gets no reason: it is closed, not over the limit.');
    }

    public function testAModuleTheTermsDenyIsNotOfferedAndTheGuardRefusesItWhateverAListenerAnswers(): void
    {
        $customer = $this->customer();
        $this->moduleRule($terms = $this->terms('no-cheque'), $this->chequeModule(), 'deny');
        $this->assignTo($terms, $customer);
        $cart = $this->readyCart($customer, '10', $this->chequeModule());
        $this->signIn($customer, $cart);
        $this->answerYesToEveryModule();

        self::assertNotContains($this->chequeModule()->getId(), $this->validIds());
        self::assertNotContains($this->chequeModule()->getId(), $this->loopIds());

        $this->expectException(InvalidPaymentException::class);
        $this->getService(CartGuard::class)->checkValidPayment($cart);
    }

    public function testTheGuardDoesNotRelyOnTheEventToRefuseAModuleTheTermsDeny(): void
    {
        $customer = $this->customer();
        $this->moduleRule($terms = $this->terms('no-cheque'), $this->chequeModule(), 'deny');
        $this->assignTo($terms, $customer);
        $cart = $this->readyCart($customer, '10', $this->chequeModule());
        $this->signIn($customer, $cart);
        // A listener above the one of the core answers yes and stops the event: only an explicit refusal holds.
        $this->listen(TheliaEvents::MODULE_PAYMENT_IS_VALID, static function (IsValidPaymentEvent $event): void {
            $event->setValidModule(true);
            $event->stopPropagation();
        }, 4096);

        $this->expectException(InvalidPaymentException::class);
        $this->getService(CartGuard::class)->checkValidPayment($cart);
    }

    public function testARestrictiveAllowKeepsOnlyTheAllowedPaymentModules(): void
    {
        $customer = $this->customer();
        $this->moduleRule($terms = $this->terms('only-cheque'), $this->chequeModule(), 'allow');
        $this->assignTo($terms, $customer);
        $cart = $this->readyCart($customer, '10', $this->onAccountModule());
        $this->signIn($customer, $cart);
        $this->answerYesToEveryModule();

        self::assertSame([$this->chequeModule()->getId()], $this->validIds());

        $this->expectException(InvalidPaymentException::class);
        $this->getService(CartGuard::class)->checkValidPayment($cart);
    }

    public function testAnAllowOnADeliveryModuleLeavesThePaymentModulesAlone(): void
    {
        $customer = $this->customer();
        $this->moduleRule($terms = $this->terms('delivery-only'), $this->deliveryModule(), 'allow');
        $this->assignTo($terms, $customer);
        $this->signIn($customer, $this->readyCart($customer, '10', $this->chequeModule()));
        $this->answerYesToEveryModule();

        self::assertContains($this->chequeModule()->getId(), $this->validIds());
    }

    public function testTheGuardRefusesAnOverTheLimitPaymentOnAccountEvenWhenAListenerAnswersYes(): void
    {
        $customer = $this->creditCustomer('1000');
        $cart = $this->readyCart($customer, '2000');
        $this->signIn($customer, $cart);
        $this->answerYesToEveryModule();

        $this->expectException(InvalidPaymentException::class);
        $this->getService(CartGuard::class)->checkValidPayment($cart);
    }

    public function testTheGuardAcceptsAPaymentOnAccountWithinTheLimit(): void
    {
        $customer = $this->creditCustomer('1000');
        $cart = $this->readyCart($customer, '900');
        $this->signIn($customer, $cart);

        $this->getService(CartGuard::class)->checkValidPayment($cart);

        $this->addToAssertionCount(1);
    }

    public function testACustomerWithoutTermsCostsOneStatementAndAVisitorNone(): void
    {
        $customer = $this->customer();
        $this->signIn($customer, $this->readyCart($customer, '10', $this->chequeModule()));
        $this->resetMemos();
        $withCustomer = $this->statementsDuring(fn () => $this->getService(PaymentModuleService::class)->getPaymentModules());

        $this->signIn(null, $this->readyCart($this->customer(), '10', $this->chequeModule())->setCustomerId(null));
        $this->resetMemos();
        $withVisitor = $this->statementsDuring(fn () => $this->getService(PaymentModuleService::class)->getPaymentModules());

        $touchingTheCredit = static fn (array $statements): array => array_values(array_filter($statements, static fn (string $sql): bool => 1 === preg_match('/trade_terms|company_customer|"CustomerGroupId"/', $sql)));

        self::assertCount(1, $touchingTheCredit($withCustomer), 'A shop with no terms costs a customer one statement for the request, whatever the number of modules, and neither the group nor the company is read: '.implode("\n", $withCustomer));
        self::assertSame([], $touchingTheCredit($withVisitor));
    }

    /**
     * @return list<int>
     */
    private function validIds(): array
    {
        $this->resetMemos();

        return array_values(array_map(
            static fn ($module): int => (int) $module->getId(),
            array_filter($this->getService(PaymentModuleService::class)->getPaymentModules(), static fn ($module): bool => true === $module->getValid()),
        ));
    }

    private function apiModule(Module $module): \Thelia\Api\Resource\PaymentModule
    {
        $this->resetMemos();

        foreach ($this->getService(PaymentModuleService::class)->getPaymentModules() as $candidate) {
            if ($candidate->getId() === $module->getId()) {
                return $candidate;
            }
        }

        throw new \LogicException('The module is not listed.');
    }

    /**
     * @return list<int>
     */
    private function loopIds(): array
    {
        $lang = LangQuery::create()->filterByByDefault(1)->findOne() ?? LangQuery::create()->findOne();
        $ids = [];

        foreach ($this->getService(LoopExecutor::class)->execute('payment', ['lang' => $lang->getId()]) as $row) {
            $ids[] = (int) $row->getVarVal()['ID'];
        }

        return $ids;
    }

    private function resetMemos(): void
    {
        $this->getService(\Thelia\Domain\Credit\Service\OutstandingCalculator::class)->reset();
        $this->getService(\Thelia\Domain\TradeTerms\TradeTermsResolver::class)->reset();
    }

    private function answerYesToEveryModule(): void
    {
        $this->listen(TheliaEvents::MODULE_PAYMENT_IS_VALID, static function (IsValidPaymentEvent $event): void {
            $event->setValidModule(true);
            $event->stopPropagation();
        }, 512);
    }

    private function outstandingOrder(Customer $customer, string $price): void
    {
        $order = $this->fixtures->order($customer);
        $this->fixtures->orderProduct($order, ['price' => $price, 'promoPrice' => $price]);
        $order->setOutstanding(1)->save($this->getPropelConnection());
    }
}
