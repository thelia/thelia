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

namespace Thelia\Tests\Unit\Scheduler;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Console\Messenger\RunCommandMessage;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Scheduler\RecurringMessage;
use Thelia\Scheduler\TheliaSchedule;

final class TheliaScheduleTest extends TestCase
{
    public function testTheTasksOfTheCoreAreScheduledWithTheirExpression(): void
    {
        $schedule = $this->schedule(saleCheck: '* * * * *', maintenancePurge: '30 3 * * *', failedJobsPurge: '0 4 * * *', currencyRates: '', contentPublication: '*/5 * * * *', stockReservationPurge: '*/10 * * * *');

        self::assertSame(
            ['sale:check-activation' => '* * * * *', 'maintenance:purge' => '30 3 * * *', 'thelia:messenger:purge-failed' => '0 4 * * *', 'content:publish-scheduled' => '*/5 * * * *', 'stock:reservation:purge' => '*/10 * * * *'],
            self::commands($schedule->getRecurringMessages()),
        );
    }

    /**
     * Left out by default: the update overwrites every rate, those a merchant set by
     * hand included.
     */
    public function testTheCurrencyRatesRunOnlyOnceAnExpressionIsGiven(): void
    {
        $schedule = $this->schedule(saleCheck: '', maintenancePurge: '', failedJobsPurge: '', currencyRates: '0 6 * * *', contentPublication: '');

        self::assertSame(['currency:update-rates' => '0 6 * * *'], self::commands($schedule->getRecurringMessages()));
    }

    public function testTheReportMailsAreSentWhenTheirExpressionSays(): void
    {
        $schedule = $this->schedule(saleCheck: '', maintenancePurge: '', failedJobsPurge: '', currencyRates: '', contentPublication: '', reportMails: '*/15 * * * *');

        self::assertSame(['report:send-due' => '*/15 * * * *'], self::commands($schedule->getRecurringMessages()));
    }

    public function testTheInstallmentsOfTheSubscriptionsAreBilledWhenTheirExpressionSays(): void
    {
        $schedule = $this->schedule(saleCheck: '', maintenancePurge: '', failedJobsPurge: '', currencyRates: '', contentPublication: '', subscriptionBilling: '*/15 * * * *');

        self::assertSame(['subscription:bill-due' => '*/15 * * * *'], self::commands($schedule->getRecurringMessages()));
    }

    public function testTheUnpaidOrdersAreFollowedUpWhenTheirExpressionSays(): void
    {
        $schedule = $this->schedule(saleCheck: '', maintenancePurge: '', failedJobsPurge: '', currencyRates: '', contentPublication: '', orderUnpaidFollowup: '20 * * * *');

        self::assertSame(['order:unpaid-followup' => '20 * * * *'], self::commands($schedule->getRecurringMessages()));
    }

    public function testTheUnansweredReturnRequestsExpireWhenTheirExpressionSays(): void
    {
        $schedule = $this->schedule(saleCheck: '', maintenancePurge: '', failedJobsPurge: '', currencyRates: '', contentPublication: '', orderReturnExpiry: '45 3 * * *');

        self::assertSame(['order-return:expire-unanswered' => '45 3 * * *'], self::commands($schedule->getRecurringMessages()));
    }

    public function testTheDraftsOfTheSalesAreSentWhenTheirExpressionSays(): void
    {
        $schedule = $this->schedule(saleCheck: '', maintenancePurge: '', failedJobsPurge: '', currencyRates: '', contentPublication: '', supplierOrderSending: '*/5 * * * *');

        self::assertSame(['supplier-order:send-due' => '*/5 * * * *'], self::commands($schedule->getRecurringMessages()));
    }

    public function testAnEmptyExpressionLeavesTheTaskOut(): void
    {
        $schedule = $this->schedule(saleCheck: '  ', maintenancePurge: '', failedJobsPurge: '', currencyRates: '', contentPublication: '');

        self::assertSame([], $schedule->getRecurringMessages());
    }

    /**
     * Two workers consuming the schedule build it each on the same lock store (LOCK_DSN):
     * while one holds the lock, the other cannot take it, so no task runs twice.
     */
    public function testTwoWorkersCannotHoldTheScheduleAtOnce(): void
    {
        $store = new InMemoryStore();
        $first = (new TheliaSchedule(new ArrayAdapter(), new LockFactory($store), '* * * * *', '', '', '', '', '', ''))->getSchedule();
        $second = (new TheliaSchedule(new ArrayAdapter(), new LockFactory($store), '* * * * *', '', '', '', '', '', ''))->getSchedule();

        self::assertTrue($first->getLock()?->acquire());
        self::assertFalse($second->getLock()?->acquire(), 'The second worker must wait for the first.');

        $first->getLock()?->release();
        self::assertTrue($second->getLock()?->acquire());
    }

    /**
     * A worker coming back after a stop catches up the last missed run only, not every
     * minute it missed.
     */
    public function testAWorkerComingBackCatchesUpTheLastMissedRunOnly(): void
    {
        $schedule = $this->schedule(saleCheck: '* * * * *', maintenancePurge: '', failedJobsPurge: '', currencyRates: '', contentPublication: '');

        self::assertNotNull($schedule->getState());
        self::assertTrue($schedule->shouldProcessOnlyLastMissedRun());
    }

    private function schedule(string $saleCheck, string $maintenancePurge, string $failedJobsPurge, string $currencyRates, string $contentPublication, string $stockReservationPurge = '', string $reportMails = '', string $subscriptionBilling = '', string $orderUnpaidFollowup = '', string $orderReturnExpiry = '', string $supplierOrderSending = ''): \Symfony\Component\Scheduler\Schedule
    {
        return (new TheliaSchedule(new ArrayAdapter(), new LockFactory(new InMemoryStore()), $saleCheck, $maintenancePurge, $failedJobsPurge, $currencyRates, $contentPublication, $stockReservationPurge, $reportMails, $subscriptionBilling, $orderUnpaidFollowup, $orderReturnExpiry, supplierOrderSending: $supplierOrderSending))->getSchedule();
    }

    /**
     * @param array<RecurringMessage> $recurringMessages
     *
     * @return array<string, string> command => cron expression
     */
    private static function commands(array $recurringMessages): array
    {
        $commands = [];

        foreach ($recurringMessages as $recurringMessage) {
            foreach ($recurringMessage->getMessages(new \Symfony\Component\Scheduler\Generator\MessageContext('thelia', 'id', $recurringMessage->getTrigger(), new \DateTimeImmutable())) as $message) {
                \assert($message instanceof RunCommandMessage);
                $commands[$message->input] = (string) $recurringMessage->getTrigger();
            }
        }

        return $commands;
    }
}
