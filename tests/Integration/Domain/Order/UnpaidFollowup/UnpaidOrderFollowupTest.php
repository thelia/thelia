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

namespace Thelia\Tests\Integration\Domain\Order\UnpaidFollowup;

use App\Kernel;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Mailer\MailerInterface;
use Thelia\Command\OrderUnpaidFollowupCommand;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Core\Template\Parser\ParserResolver;
use Thelia\Core\Template\TemplateHelperInterface;
use Thelia\Domain\Order\Enum\OrderHistoryEventType;
use Thelia\Domain\Order\Service\OrderHistoryRecorder;
use Thelia\Domain\Order\UnpaidFollowup\DueUnpaidFollowup;
use Thelia\Domain\Order\UnpaidFollowup\UnpaidFollowupOutcome;
use Thelia\Domain\Order\UnpaidFollowup\UnpaidFollowupSettings;
use Thelia\Domain\Order\UnpaidFollowup\UnpaidOrderFollowup;
use Thelia\Domain\Order\UnpaidFollowup\UnpaidOrderPaymentLinkGenerator;
use Thelia\Domain\Payment\Enum\PaymentTransactionState;
use Thelia\Domain\Payment\Enum\PaymentTransactionType;
use Thelia\Mailer\Exception\EmailNotSentException;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Map\MessageI18nTableMap;
use Thelia\Model\Map\MessageTableMap;
use Thelia\Model\Map\OrderTableMap;
use Thelia\Model\MessageI18nQuery;
use Thelia\Model\MessageQuery;
use Thelia\Model\Order;
use Thelia\Model\OrderHistoryQuery;
use Thelia\Model\OrderPaymentTransaction;
use Thelia\Model\OrderQuery;
use Thelia\Model\OrderSettlement;
use Thelia\Model\OrderStatus;
use Thelia\Model\OrderStatusQuery;
use Thelia\Model\ProductSaleElements;
use Thelia\Model\ProductSaleElementsQuery;
use Thelia\Test\ActionIntegrationTestCase;
use Thelia\Test\RecordingMailerFactory;
use Thelia\Tools\URL;

/**
 * The unpaid orders are reminded, then cancelled, as the schedule of the shop says, from the
 * scheduled run: no request, no session, each step once per order.
 */
final class UnpaidOrderFollowupTest extends ActionIntegrationTestCase
{
    private const string REMINDER = 'order_unpaid_reminder';

    private RecordingMailerFactory $mailer;

    /** @var list<Request> */
    private array $requestsTakenAway = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->mailer = $this->recordingMailer();
        $this->schedule('[{"delay_hours": 24, "type": "reminder", "message": "order_unpaid_reminder"}, {"delay_hours": 72, "type": "reminder", "message": "order_unpaid_reminder"}]');
        ConfigQuery::write(UnpaidFollowupSettings::EXCLUDED_PAYMENT_MODULES_CONFIG_KEY, '');
        ConfigQuery::write('url_site', 'https://shop.example.com');
    }

    protected function tearDown(): void
    {
        $requestStack = $this->getService(RequestStack::class);

        foreach (array_reverse($this->requestsTakenAway) as $request) {
            $requestStack->push($request);
        }

        ConfigQuery::write(UnpaidFollowupSettings::SCHEDULE_CONFIG_KEY, '');
        ConfigQuery::write(UnpaidFollowupSettings::EXCLUDED_PAYMENT_MODULES_CONFIG_KEY, '');
        ConfigQuery::resetCache();

        parent::tearDown();
    }

    public function testAnUnpaidOrderPastTheFirstDelayIsRemindedOnceAndItIsWritten(): void
    {
        $order = $this->unpaidOrder(hoursAgo: 25);
        $this->takeTheRequestsAway();

        self::assertSame([UnpaidFollowupOutcome::REMINDED], $this->followUpTheOrdersOfThisTest());

        $sent = $this->mailer->parametersOfMessagesSent(self::REMINDER);
        self::assertCount(1, $sent);
        self::assertSame((int) $order->getId(), $sent[0]['order_id']);
        self::assertSame($order->getRef(), $sent[0]['order_ref']);
        self::assertSame(24, $sent[0]['followup_delay_hours']);
        self::assertArrayHasKey('payment_url', $sent[0], 'The template is told whether there is a link back to the payment.');
        self::assertSame([['step' => 'reminder', 'delay_hours' => 24, 'message_code' => self::REMINDER]], $this->followupHistoryOf($order));

        self::assertSame([], $this->followUpTheOrdersOfThisTest(), 'The second run finds nothing to do.');
        self::assertCount(1, $this->mailer->parametersOfMessagesSent(self::REMINDER));
    }

    public function testTheSecondReminderComesOnceItsDelayHasPassed(): void
    {
        $order = $this->unpaidOrder(hoursAgo: 25);
        $this->followUpTheOrdersOfThisTest();
        $this->age($order, hoursAgo: 80);

        self::assertSame([UnpaidFollowupOutcome::REMINDED], $this->followUpTheOrdersOfThisTest());
        self::assertSame([24, 72], array_column($this->followupHistoryOf($order), 'delay_hours'));
    }

    /**
     * A run missed for days does not send the customer two reminders in a row.
     */
    public function testAnOrderPastTwoDelaysGetsTheLatestStepOnly(): void
    {
        $order = $this->unpaidOrder(hoursAgo: 100);

        self::assertSame([UnpaidFollowupOutcome::REMINDED], $this->followUpTheOrdersOfThisTest());
        self::assertSame([72], array_column($this->followupHistoryOf($order), 'delay_hours'));
        self::assertSame([], $this->followUpTheOrdersOfThisTest());
    }

    public function testAnOrderYoungerThanTheFirstDelayIsLeftAlone(): void
    {
        $this->unpaidOrder(hoursAgo: 20);

        self::assertSame([], $this->followUpTheOrdersOfThisTest());
    }

    public function testAPaidOrderIsNeverReminded(): void
    {
        $this->unpaidOrder(hoursAgo: 25, statusCode: OrderStatus::CODE_PAID);

        self::assertSame([], $this->followUpTheOrdersOfThisTest());
    }

    public function testAnOrderPaidBetweenTheReadingAndItsTurnIsSkipped(): void
    {
        $order = $this->unpaidOrder(hoursAgo: 25);
        $due = $this->followup()->dueFollowups(new \DateTimeImmutable(), 100);
        $paid = OrderStatusQuery::create()->findOneByCode(OrderStatus::CODE_PAID);
        OrderQuery::create()->filterById($order->getId())->update(['StatusId' => $paid?->getId()], $this->getPropelConnection());
        OrderTableMap::clearInstancePool();

        self::assertSame([UnpaidFollowupOutcome::SKIPPED], array_map(fn (DueUnpaidFollowup $followup): UnpaidFollowupOutcome => $this->followup()->apply($followup), $this->dueFor($order, $due)));
        self::assertSame([], $this->mailer->parametersOfMessagesSent(self::REMINDER));
    }

    public function testACustomStatusThatStandsForNotPaidIsReminded(): void
    {
        $status = (new OrderStatus())
            ->setCode('awaiting_wire_'.uniqid())
            ->setEquivalentCode(OrderStatus::CODE_NOT_PAID)
            ->setProtectedStatus(0);
        $status->save($this->getPropelConnection());
        $order = $this->unpaidOrder(hoursAgo: 25);
        $order->setStatusId((int) $status->getId())->save($this->getPropelConnection());

        self::assertSame([UnpaidFollowupOutcome::REMINDED], $this->followUpTheOrdersOfThisTest());
    }

    /**
     * `awaiting_capture` stands for `not_paid`, but the money is reserved: the customer has
     * nothing left to pay.
     */
    public function testAnOrderAwaitingTheCaptureOfItsAuthorizationIsNeverFollowedUp(): void
    {
        $order = $this->unpaidOrder(hoursAgo: 25, statusCode: OrderStatus::CODE_AWAITING_CAPTURE);
        self::assertSame(OrderStatus::CODE_AWAITING_CAPTURE, $order->getOrderStatus()->getCode());

        self::assertSame([], $this->dueFor($order, $this->followup()->dueFollowups(new \DateTimeImmutable(), 1000)));
        self::assertSame([], $this->followUpTheOrdersOfThisTest());
    }

    public function testAnUnpaidOrderWhoseAuthorizationAwaitsItsAnswerIsLeftAlone(): void
    {
        $order = $this->unpaidOrder(hoursAgo: 25);
        $this->pendingAuthorizationOf($order);

        self::assertSame([], $this->followUpTheOrdersOfThisTest());
        self::assertSame(UnpaidFollowupOutcome::SKIPPED, $this->followup()->apply($this->firstReminderOf($order)));
        self::assertSame([], $this->mailer->parametersOfMessagesSent(self::REMINDER));
        self::assertSame([], $this->followupHistoryOf($order));
    }

    public function testAnOrderPaidWhileItsCancellationStartsIsNotCancelled(): void
    {
        $this->schedule('[{"delay_hours": 24, "type": "cancel"}]');
        $order = $this->unpaidOrder(hoursAgo: 25);
        $paidStatusId = (int) OrderStatusQuery::getPaidStatus()->getId();
        // The provider confirms once the follow-up has read the order, before the status changes.
        $payment = function () use ($order, $paidStatusId): void {
            OrderQuery::create()->filterById($order->getId())->update(['StatusId' => $paidStatusId], $this->getPropelConnection());
        };
        $this->dispatcher->addListener(TheliaEvents::ORDER_UPDATE_STATUS, $payment, 1024);

        try {
            self::assertSame([UnpaidFollowupOutcome::SKIPPED], $this->followUpTheOrdersOfThisTest());
        } finally {
            $this->dispatcher->removeListener(TheliaEvents::ORDER_UPDATE_STATUS, $payment);
        }

        OrderTableMap::clearInstancePool();
        self::assertSame(OrderStatus::CODE_PAID, OrderQuery::create()->findPk($order->getId())?->getOrderStatus()->getCode());
        self::assertSame([], $this->followupHistoryOf($order));
    }

    /**
     * Its customer pays after the invoice, within the delay of their terms: no payment is late.
     */
    public function testAnOrderOnAccountIsNeverFollowedUp(): void
    {
        $order = $this->unpaidOrder(hoursAgo: 25);
        $order->setOutstanding(1)->save($this->getPropelConnection());

        self::assertSame([], $this->followUpTheOrdersOfThisTest());
        self::assertSame(UnpaidFollowupOutcome::SKIPPED, $this->followup()->apply($this->firstReminderOf($order)));
    }

    public function testAnOrderPartlySettledIsNeverFollowedUpUntilItsSettlementIsCancelled(): void
    {
        $order = $this->unpaidOrder(hoursAgo: 25);
        $settlement = (new OrderSettlement())
            ->setOrderId($order->getId())
            ->setAmount('10')
            ->setCurrencyId($order->getCurrencyId())
            ->setPaidAt(new \DateTimeImmutable('2026-06-01'))
            ->setMethod('transfer')
            ->setAdminId(1)
            ->setAdminLogin('admin');
        $settlement->save($this->getPropelConnection());

        self::assertSame([], $this->followUpTheOrdersOfThisTest());
        self::assertSame(UnpaidFollowupOutcome::SKIPPED, $this->followup()->apply($this->firstReminderOf($order)));

        $settlement->setCancelledAt(new \DateTimeImmutable())->save($this->getPropelConnection());

        self::assertSame([UnpaidFollowupOutcome::REMINDED], $this->followUpTheOrdersOfThisTest());
    }

    /**
     * The first attempt on a cart was replaced, then its payment was confirmed late: the customer
     * has paid that cart, and the order that replaced it has nothing to ask them for.
     */
    public function testAnOrderWhoseCartIsPaidByAnotherOrderIsCancelledButNeverReminded(): void
    {
        $this->schedule('[{"delay_hours": 24, "type": "reminder", "message": "order_unpaid_reminder"}, {"delay_hours": 72, "type": "cancel"}]');
        $cart = $this->factory->cart();
        $paid = $this->unpaidOrder(hoursAgo: 26, statusCode: OrderStatus::CODE_PAID);
        $paid->setCartId($cart->getId())->save($this->getPropelConnection());
        $order = $this->unpaidOrder(hoursAgo: 25);
        $order->setCartId($cart->getId())->save($this->getPropelConnection());

        self::assertSame([], $this->followUpTheOrdersOfThisTest());
        self::assertSame(UnpaidFollowupOutcome::SKIPPED, $this->followup()->apply($this->firstReminderOf($order)));
        self::assertSame([], $this->mailer->parametersOfMessagesSent(self::REMINDER));

        $this->age($order, hoursAgo: 80);

        self::assertSame([UnpaidFollowupOutcome::CANCELLED], $this->followUpTheOrdersOfThisTest());
    }

    public function testNoReminderLeavesForAShopWhoseAddressIsUnknown(): void
    {
        $order = $this->unpaidOrder(hoursAgo: 25);
        ConfigQuery::write('url_site', '');

        self::assertSame([UnpaidFollowupOutcome::FAILED], $this->followUpTheOrdersOfThisTest());
        self::assertSame([], $this->mailer->parametersOfMessagesSent(self::REMINDER));
        self::assertSame([], $this->followupHistoryOf($order));

        ConfigQuery::write('url_site', 'https://shop.example.com');

        self::assertSame([UnpaidFollowupOutcome::REMINDED], $this->followUpTheOrdersOfThisTest());
    }

    public function testAnExcludedPaymentModuleIsNeverFollowedUp(): void
    {
        ConfigQuery::write(UnpaidFollowupSettings::EXCLUDED_PAYMENT_MODULES_CONFIG_KEY, 'Cheque, NoSuchModule');
        $this->unpaidOrder(hoursAgo: 25);

        self::assertSame([], $this->followUpTheOrdersOfThisTest());
    }

    public function testNoScheduleSendsNothingAndCancelsNothing(): void
    {
        $this->schedule('');
        $this->unpaidOrder(hoursAgo: 400);

        self::assertSame([], $this->followUpTheOrdersOfThisTest());
    }

    public function testABrokenScheduleTurnsTheFollowUpOff(): void
    {
        $this->schedule('[{"delay_hours": 24, "type": "reminder", "message": "no_such_message"}]');
        $this->unpaidOrder(hoursAgo: 25);

        self::assertSame([], $this->followUpTheOrdersOfThisTest());
    }

    /**
     * Through the status flow, the same way as a cancellation made by hand: the stock moves
     * the same way for both.
     */
    public function testTheCancellationStepCancelsLikeAManualCancellation(): void
    {
        $this->schedule('[{"delay_hours": 24, "type": "reminder", "message": "order_unpaid_reminder"}, {"delay_hours": 168, "type": "cancel"}]');
        $pse = $this->factory->productSaleElement($this->factory->product($this->factory->category(), $this->factory->taxRule(), $this->factory->currency()), ['quantity' => 50.0]);

        $byHand = $this->unpaidOrder(hoursAgo: 1, pse: $pse);
        $before = $this->stockOf($pse);
        $byHand->setCancelled($this->getService(EventDispatcherInterface::class));
        $movedByHand = $this->stockOf($pse) - $before;

        $order = $this->unpaidOrder(hoursAgo: 200, pse: $pse);
        $this->takeTheRequestsAway();
        $before = $this->stockOf($pse);

        self::assertSame([UnpaidFollowupOutcome::CANCELLED], $this->followUpTheOrdersOfThisTest());

        OrderTableMap::clearInstancePool();
        self::assertSame(OrderStatus::CODE_CANCELED, OrderQuery::create()->findPk($order->getId())?->getOrderStatus()?->getCode());
        self::assertSame($movedByHand, $this->stockOf($pse) - $before);
        self::assertSame([['step' => 'cancel', 'delay_hours' => 168]], $this->followupHistoryOf($order));
        self::assertSame([], $this->mailer->parametersOfMessagesSent(self::REMINDER));
    }

    public function testAReminderThatDidNotLeaveIsTriedAgainOnTheNextRun(): void
    {
        $order = $this->unpaidOrder(hoursAgo: 25);
        $this->mailer = new class($this->getService(TemplateHelperInterface::class), $this->getService(ParserResolver::class), $this->getService(MailerInterface::class)) extends RecordingMailerFactory {
            public function sendEmailToCustomerOrFail(string $messageCode, \Thelia\Model\Customer $customer, array $messageParameters = []): void
            {
                throw new EmailNotSentException('invalid address');
            }
        };

        self::assertSame([UnpaidFollowupOutcome::FAILED], $this->followUpTheOrdersOfThisTest());
        self::assertSame([], $this->followupHistoryOf($order));

        $this->mailer = $this->recordingMailer();

        self::assertSame([UnpaidFollowupOutcome::REMINDED], $this->followUpTheOrdersOfThisTest());
    }

    public function testOneRunFollowsUpNoMoreThanItsLimit(): void
    {
        $this->unpaidOrder(hoursAgo: 25);
        $this->unpaidOrder(hoursAgo: 25);

        self::assertCount(1, $this->followup()->dueFollowups(new \DateTimeImmutable(), 1));
    }

    public function testAnOrderThatCannotBeFollowedUpTakesNoPlaceInTheLimit(): void
    {
        $authorized = $this->unpaidOrder(hoursAgo: 25);
        $this->pendingAuthorizationOf($authorized);
        $order = $this->unpaidOrder(hoursAgo: 25);

        $due = $this->followup()->dueFollowups(new \DateTimeImmutable(), 1);

        self::assertSame([(int) $order->getId()], array_map(static fn (DueUnpaidFollowup $followup): int => $followup->orderId, $due));
    }

    public function testAReminderThatFailsTakesNoPlaceInTheLimitOfTheRun(): void
    {
        $failing = $this->unpaidOrder(hoursAgo: 25);
        $following = [$this->unpaidOrder(hoursAgo: 25), $this->unpaidOrder(hoursAgo: 25), $this->unpaidOrder(hoursAgo: 25)];
        $this->mailer = $this->mailerFailingFor([(int) $failing->getId()]);

        $display = $this->runTheCommand(limit: 2, expectedExitCode: Command::FAILURE);

        self::assertStringContainsString(\sprintf('Order #%d: reminder at 24h, failed', $failing->getId()), $display);
        self::assertStringContainsString('2 reminded, 0 cancelled, 0 skipped, 1 failed', $display);
        self::assertCount(1, $this->followupHistoryOf($following[1]));
        self::assertSame([], $this->followupHistoryOf($following[2]), 'The limit still bounds the orders followed up.');
    }

    /**
     * A mail server that is down must not be asked about every unpaid order of the shop.
     */
    public function testARunStopsAfterAsManyFailuresInARowAsItsLimit(): void
    {
        $orders = [$this->unpaidOrder(hoursAgo: 25), $this->unpaidOrder(hoursAgo: 25), $this->unpaidOrder(hoursAgo: 25)];
        $this->mailer = $this->mailerFailingFor(array_map(static fn (Order $order): int => (int) $order->getId(), $orders));

        self::assertStringContainsString('0 reminded, 0 cancelled, 0 skipped, 2 failed', $this->runTheCommand(limit: 2, expectedExitCode: Command::FAILURE));
    }

    public function testTheDryRunListsTheDueStepsWithoutSendingAnything(): void
    {
        $order = $this->unpaidOrder(hoursAgo: 25);
        $this->takeTheRequestsAway();
        $tester = new CommandTester((new Application(self::$kernel))->find('order:unpaid-followup'));

        self::assertSame(Command::SUCCESS, $tester->execute(['--dry-run' => true]));

        self::assertStringContainsString(\sprintf('Order #%d: reminder at 24h (would be applied)', $order->getId()), $tester->getDisplay());
        self::assertSame([], $this->followupHistoryOf($order));
    }

    /**
     * The count reads in bulk what the follow-up reads order by order: they have to agree on
     * every order a run would leave aside.
     */
    public function testTheForecastCountsEveryDueOrderAndNoneThatIsSetAside(): void
    {
        $this->schedule('[{"delay_hours": 24, "type": "reminder", "message": "order_unpaid_reminder"}, {"delay_hours": 72, "type": "cancel"}]');
        $before = $this->followup()->forecast(new \DateTimeImmutable());
        $unpaidBefore = $this->followup()->countUnpaid(new \DateTimeImmutable());

        $this->unpaidOrder(hoursAgo: 25);
        $this->unpaidOrder(hoursAgo: 80);
        $this->unpaidOrder(hoursAgo: 25)->setOutstanding(1)->save($this->getPropelConnection());
        $this->pendingAuthorizationOf($this->unpaidOrder(hoursAgo: 25));
        $cart = $this->factory->cart();
        $this->unpaidOrder(hoursAgo: 26, statusCode: OrderStatus::CODE_PAID)->setCartId($cart->getId())->save($this->getPropelConnection());
        $this->unpaidOrder(hoursAgo: 25)->setCartId($cart->getId())->save($this->getPropelConnection());

        $after = $this->followup()->forecast(new \DateTimeImmutable());

        self::assertSame([1, 1], [$after->reminders - $before->reminders, $after->cancellations - $before->cancellations]);
        self::assertSame(\count($this->followup()->dueFollowups(new \DateTimeImmutable(), \PHP_INT_MAX)), $after->total());
        // The young order paid by another one of its cart is not reminded, but would be cancelled.
        self::assertSame(3, $this->followup()->countUnpaid(new \DateTimeImmutable()) - $unpaidBefore);
    }

    public function testTheDryRunCountsPastItsLimitAndSaysHowManyRunsAreNeeded(): void
    {
        $this->unpaidOrder(hoursAgo: 25);
        $this->unpaidOrder(hoursAgo: 25);
        $this->unpaidOrder(hoursAgo: 25);
        $total = $this->followup()->forecast(new \DateTimeImmutable())->total();
        $tester = new CommandTester((new Application(self::$kernel))->find('order:unpaid-followup'));

        self::assertSame(Command::SUCCESS, $tester->execute(['--dry-run' => true, '--limit' => '2']));

        self::assertSame(2, substr_count($tester->getDisplay(), '(would be applied)'));
        self::assertStringContainsString(\sprintf('%d step(s) due: %d reminder(s), 0 cancellation(s).', $total, $total), $tester->getDisplay());
        self::assertStringContainsString(\sprintf('A run follows up 2 orders at most: %d runs are needed.', (int) ceil($total / 2)), $tester->getDisplay());
    }

    public function testTheCommandDoesNothingWithoutASchedule(): void
    {
        $this->schedule('');
        $order = $this->unpaidOrder(hoursAgo: 400);
        $tester = new CommandTester((new Application(self::$kernel))->find('order:unpaid-followup'));

        self::assertSame(Command::SUCCESS, $tester->execute([]));

        self::assertStringContainsString('no step is due', $tester->getDisplay());
        self::assertSame([], $this->followupHistoryOf($order));
    }

    /**
     * A console process has no request: nothing built the URL service the reminder template
     * needs, so the command has to.
     */
    public function testTheCommandSendsTheReminderFromAConsoleWithoutRequest(): void
    {
        $order = $this->unpaidOrder(hoursAgo: 25);
        $this->takeTheRequestsAway();
        $this->reminderBodyLinksToTheAccount();
        ConfigQuery::write('store_email', 'shop@example.com');
        // As in a console process, nothing has built the URL service yet: the container of
        // the test kernel already holds one, so the command runs in a kernel of its own.
        $urlInstance = new \ReflectionProperty(URL::class, 'instance');
        $previousUrl = $urlInstance->getValue();
        $urlInstance->setValue(null, null);
        $consoleKernel = new Kernel('test', false);
        $consoleKernel->boot();

        try {
            $tester = new CommandTester((new Application($consoleKernel))->find('order:unpaid-followup'));

            self::assertSame(Command::SUCCESS, $tester->execute(['--limit' => '1000']));
        } finally {
            $urlInstance->setValue(null, $previousUrl);
        }

        self::assertStringContainsString(\sprintf('Order #%d: reminder at 24h, reminded', $order->getId()), $tester->getDisplay());
        self::assertSame([['step' => 'reminder', 'delay_hours' => 24, 'message_code' => self::REMINDER]], $this->followupHistoryOf($order));
    }

    public function testARunStartedWhileAnotherHoldsTheLockDoesNothing(): void
    {
        $order = $this->unpaidOrder(hoursAgo: 25);
        $lock = $this->getService(LockFactory::class)->createLock('thelia.order_unpaid_followup');
        self::assertTrue($lock->acquire());

        try {
            $tester = new CommandTester((new Application(self::$kernel))->find('order:unpaid-followup'));

            self::assertSame(Command::SUCCESS, $tester->execute([]));
        } finally {
            $lock->release();
        }

        self::assertStringContainsString('another run is in progress, nothing done', $tester->getDisplay());
        self::assertSame([], $this->followupHistoryOf($order));
    }

    /**
     * @return list<UnpaidFollowupOutcome> the outcome of every step applied to the orders of this test
     */
    private function followUpTheOrdersOfThisTest(): array
    {
        $outcomes = [];

        foreach ($this->followup()->dueFollowups(new \DateTimeImmutable(), 1000) as $followup) {
            if (\in_array($followup->orderId, $this->ordersOfThisTest, true)) {
                $outcomes[] = $this->followup()->apply($followup);
            }
        }

        return $outcomes;
    }

    /** @var list<int> */
    private array $ordersOfThisTest = [];

    /**
     * @param list<DueUnpaidFollowup> $due
     *
     * @return list<DueUnpaidFollowup>
     */
    private function dueFor(Order $order, array $due): array
    {
        return array_values(array_filter($due, static fn (DueUnpaidFollowup $followup): bool => $followup->orderId === (int) $order->getId()));
    }

    private function firstReminderOf(Order $order): DueUnpaidFollowup
    {
        return new DueUnpaidFollowup((int) $order->getId(), $this->getService(UnpaidFollowupSettings::class)->schedule()->stepDue(25, null) ?? throw new \LogicException('A step is due.'));
    }

    private function pendingAuthorizationOf(Order $order): void
    {
        (new OrderPaymentTransaction())
            ->setOrderId($order->getId())
            ->setType(PaymentTransactionType::AUTHORIZATION->value)
            ->setState(PaymentTransactionState::PENDING->value)
            ->setAmount('10.00')
            ->setCurrencyId($order->getCurrencyId())
            ->setPspReference(uniqid('authorization', false))
            ->setActorType('customer')
            ->save($this->getPropelConnection());
    }

    private function runTheCommand(int $limit, int $expectedExitCode = Command::SUCCESS): string
    {
        $command = new OrderUnpaidFollowupCommand($this->followup(), new NativeClock(), $this->getService(LockFactory::class));
        $command->setContainer(static::getContainer());
        $tester = new CommandTester($command);

        self::assertSame($expectedExitCode, $tester->execute(['--limit' => (string) $limit]));

        return $tester->getDisplay();
    }

    /**
     * @param list<int> $orderIds
     */
    private function mailerFailingFor(array $orderIds): RecordingMailerFactory
    {
        $mailer = new class($this->getService(TemplateHelperInterface::class), $this->getService(ParserResolver::class), $this->getService(MailerInterface::class)) extends RecordingMailerFactory {
            /** @var list<int> */
            public array $failingOrderIds = [];

            public function sendEmailToCustomerOrFail(string $messageCode, \Thelia\Model\Customer $customer, array $messageParameters = []): void
            {
                if (\in_array($messageParameters['order_id'], $this->failingOrderIds, true)) {
                    throw new EmailNotSentException('invalid address');
                }

                parent::sendEmailToCustomerOrFail($messageCode, $customer, $messageParameters);
            }
        };
        $mailer->failingOrderIds = $orderIds;

        return $mailer;
    }

    private function followup(): UnpaidOrderFollowup
    {
        return new UnpaidOrderFollowup(
            $this->getService(UnpaidFollowupSettings::class),
            $this->getService(UnpaidOrderPaymentLinkGenerator::class),
            $this->getService(OrderHistoryRecorder::class),
            $this->mailer,
            $this->getService(EventDispatcherInterface::class),
        );
    }

    private function unpaidOrder(int $hoursAgo, string $statusCode = OrderStatus::CODE_NOT_PAID, ?ProductSaleElements $pse = null): Order
    {
        $order = $this->factory->order(null, ['statusCode' => $statusCode]);

        if (null !== $pse) {
            $this->factory->orderProduct($order, ['productSaleElementsId' => $pse->getId(), 'productSaleElementsRef' => $pse->getRef(), 'quantity' => 2.0]);
            $order->clearOrderProducts();
        }

        $this->age($order, $hoursAgo);
        $this->ordersOfThisTest[] = (int) $order->getId();

        return $order;
    }

    private function age(Order $order, int $hoursAgo): void
    {
        OrderQuery::create()
            ->filterById($order->getId())
            ->update(['CreatedAt' => (new \DateTimeImmutable())->modify(\sprintf('-%d hours', $hoursAgo))->format('Y-m-d H:i:s')], $this->getPropelConnection());
        OrderTableMap::clearInstancePool();
    }

    private function schedule(string $json): void
    {
        ConfigQuery::write(UnpaidFollowupSettings::SCHEDULE_CONFIG_KEY, $json);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function followupHistoryOf(Order $order): array
    {
        $payloads = [];

        foreach (OrderHistoryQuery::create()->filterByOrderId($order->getId())->filterByEventType(OrderHistoryEventType::UNPAID_FOLLOWUP->value)->orderById()->find() as $entry) {
            $payloads[] = $entry->getDecodedPayload();
        }

        return $payloads;
    }

    private function stockOf(ProductSaleElements $pse): float
    {
        \Thelia\Model\Map\ProductSaleElementsTableMap::clearInstancePool();

        return (float) ProductSaleElementsQuery::create()->findPk($pse->getId())?->getQuantity();
    }

    private function recordingMailer(): RecordingMailerFactory
    {
        return new RecordingMailerFactory(
            $this->getService(TemplateHelperInterface::class),
            $this->getService(ParserResolver::class),
            $this->getService(MailerInterface::class),
        );
    }

    /**
     * Whatever the mail theme installed carries, the reminder is rendered from a body that
     * builds a link to the shop, as the reminder of the default mail theme does.
     */
    private function reminderBodyLinksToTheAccount(): void
    {
        $message = MessageQuery::create()->findOneByName(self::REMINDER);
        self::assertNotNull($message);

        MessageQuery::create()->filterById($message->getId())->update(['HtmlTemplateFileName' => null, 'TextTemplateFileName' => null], $this->getPropelConnection());
        MessageI18nQuery::create()->filterById($message->getId())->update([
            'HtmlMessage' => '<a href="{{ thelia_url(\'/account\') }}">account</a>',
            'TextMessage' => "{{ thelia_url('/account') }}",
        ], $this->getPropelConnection());
        MessageTableMap::clearInstancePool();
        MessageI18nTableMap::clearInstancePool();
    }

    private function takeTheRequestsAway(): void
    {
        $requestStack = $this->getService(RequestStack::class);

        while (null !== $request = $requestStack->pop()) {
            $this->requestsTakenAway[] = $request;
        }
    }
}
