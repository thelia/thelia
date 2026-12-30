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

namespace Thelia\Command;

use Psr\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Lock\LockFactory;
use Thelia\Domain\Order\UnpaidFollowup\DueUnpaidFollowup;
use Thelia\Domain\Order\UnpaidFollowup\UnpaidFollowupForecast;
use Thelia\Domain\Order\UnpaidFollowup\UnpaidFollowupOutcome;
use Thelia\Domain\Order\UnpaidFollowup\UnpaidOrderFollowup;

#[AsCommand(name: 'order:unpaid-followup', description: 'Remind the customers of unpaid orders, then cancel the orders, as the follow-up schedule of the shop says.')]
class OrderUnpaidFollowupCommand extends ContainerAwareCommand
{
    public function __construct(
        protected UnpaidOrderFollowup $followup,
        protected ClockInterface $clock,
        protected LockFactory $lockFactory,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->setHelp(
                'Run it every hour from the scheduler of the server, or let the scheduler of the shop run it. '
                .'The steps are the unpaid_order_followup_schedule setting, counted in hours from the creation of the order; '
                .'an empty setting does nothing. Each step is applied once per order, however often the command runs, '
                .'and one step at most per order and per run.',
            )
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'The most orders followed up in one run', (string) UnpaidOrderFollowup::ORDERS_PER_RUN)
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Count the steps that are due and list the first ones, without sending or cancelling anything');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $limit = (int) $input->getOption('limit');

        if ($limit <= 0) {
            $output->writeln('<error>--limit must be a positive number of orders.</error>');

            return self::INVALID;
        }

        $dryRun = (bool) $input->getOption('dry-run');
        $lock = $this->lockFactory->createLock('thelia.order_unpaid_followup');

        if (!$dryRun && !$lock->acquire()) {
            $output->writeln('<comment>Unpaid orders</comment>: another run is in progress, nothing done.');

            return self::SUCCESS;
        }

        try {
            // A console run has no request: the reminder templates build links to the shop.
            $this->initRequest();

            return $this->followUp($output, $limit, $dryRun);
        } finally {
            if (!$dryRun) {
                $lock->release();
            }
        }
    }

    private function followUp(OutputInterface $output, int $limit, bool $dryRun): int
    {
        $now = $this->clock->now();
        $due = $this->followup->dueFollowups($now, $limit);

        if ([] === $due) {
            $output->writeln('<info>Unpaid orders</info>: no step is due.');

            return self::SUCCESS;
        }

        if ($dryRun) {
            foreach ($due as $followup) {
                $output->writeln(\sprintf('  Order #%d: %s (would be applied)', $followup->orderId, $this->stepOf($followup)));
            }

            $this->announce($output, $this->followup->forecast($now), $limit);

            return self::SUCCESS;
        }

        $counts = array_fill_keys(array_map(static fn (UnpaidFollowupOutcome $outcome): string => $outcome->value, UnpaidFollowupOutcome::cases()), 0);
        $applied = 0;
        $failuresInARow = 0;

        // A step that fails stays due on every run: it takes no place in the limit, or the first
        // orders whose reminder cannot leave would keep the ones after them from their turn.
        while ([] !== $due) {
            foreach ($due as $followup) {
                $outcome = $this->followup->apply($followup);
                ++$counts[$outcome->value];
                $output->writeln(\sprintf('  Order #%d: %s, %s', $followup->orderId, $this->stepOf($followup), $outcome->value));

                if (UnpaidFollowupOutcome::FAILED === $outcome) {
                    ++$failuresInARow;
                } elseif (UnpaidFollowupOutcome::SKIPPED !== $outcome) {
                    ++$applied;
                    $failuresInARow = 0;
                }

                if ($failuresInARow >= $limit) {
                    $output->writeln(\sprintf('<comment>Unpaid orders</comment>: %d steps failed in a row, the run stops.', $failuresInARow));

                    break 2;
                }
            }

            $due = $this->followup->dueFollowups($now, $limit - $applied, $followup->orderId);
        }

        $output->writeln(\sprintf(
            '<info>Unpaid orders</info>: %d reminded, %d cancelled, %d skipped, %d failed.',
            $counts[UnpaidFollowupOutcome::REMINDED->value],
            $counts[UnpaidFollowupOutcome::CANCELLED->value],
            $counts[UnpaidFollowupOutcome::SKIPPED->value],
            $counts[UnpaidFollowupOutcome::FAILED->value],
        ));

        // The step stays due and is tried again, but the scheduler has to say that it failed.
        return $counts[UnpaidFollowupOutcome::FAILED->value] > 0 ? self::FAILURE : self::SUCCESS;
    }

    private function announce(OutputInterface $output, UnpaidFollowupForecast $forecast, int $limit): void
    {
        $output->writeln(\sprintf(
            '<info>Unpaid orders</info>: %d step(s) due: %d reminder(s), %d cancellation(s).',
            $forecast->total(),
            $forecast->reminders,
            $forecast->cancellations,
        ));

        if ($forecast->total() > $limit) {
            $output->writeln(\sprintf(
                'Only the first %d are listed. A run follows up %d orders at most: %d runs are needed.',
                $limit,
                $limit,
                $forecast->runsNeeded($limit),
            ));
        }
    }

    private function stepOf(DueUnpaidFollowup $followup): string
    {
        return \sprintf('%s at %dh', $followup->step->kind->value, $followup->step->delayHours);
    }
}
