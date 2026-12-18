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
use Thelia\Domain\OrderReturn\Service\UnansweredRequestExpirer;

#[AsCommand(name: 'order-return:expire-unanswered', description: 'Expire the return requests the merchant left unanswered longer than the delay of the shop, so their quantity can be returned again.')]
class OrderReturnExpireUnansweredCommand extends ContainerAwareCommand
{
    public function __construct(
        protected UnansweredRequestExpirer $expirer,
        protected ClockInterface $clock,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->setHelp(
                'Run it once a day from the scheduler of the server, or let the scheduler of the shop run it. '
                .'The delay is the order_return_unanswered_request_days setting, counted from the last change '
                .'made to the return; 0 leaves every request open. Each expired request sends the status e-mail.',
            )
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'List the overdue requests, without expiring any');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $dryRun = (bool) $input->getOption('dry-run');
        $ids = $this->expirer->overdueRequestIds($this->clock->now());

        if ([] === $ids) {
            $output->writeln('<info>Unanswered return requests</info>: none is overdue.');

            return self::SUCCESS;
        }

        // A console run has no request: the status e-mail builds links to the shop.
        $this->initRequest();

        $expired = 0;

        foreach ($ids as $id) {
            if ($dryRun) {
                $output->writeln(\sprintf('  Return #%d (would expire)', $id));

                continue;
            }

            if ($this->expirer->expire($id)) {
                ++$expired;
                $output->writeln(\sprintf('  Return #%d expired', $id));
            } else {
                $output->writeln(\sprintf('  Return #%d left as it is: answered in the meantime', $id));
            }
        }

        $output->writeln($dryRun
            ? \sprintf('<info>Unanswered return requests</info>: %d overdue.', \count($ids))
            : \sprintf('<info>Unanswered return requests</info>: %d expired.', $expired));

        return self::SUCCESS;
    }
}
