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

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Thelia\Domain\Admin\Service\AdminLogPurger;

#[AsCommand(name: 'admin-log:purge', description: 'Delete the entries of the administration log older than a number of days.')]
class AdminLogPurgeCommand extends ContainerAwareCommand
{
    public function __construct(private readonly AdminLogPurger $purger)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->setHelp(
                "The administration log grows with every back-office action and is never emptied on its own.\n"
                .'This deletes the entries older than --older-than days, a batch at a time so the back office '
                .'keeps writing to the log meanwhile. maintenance:purge does the same with the period of the '
                .'purification_admin_logs_days setting; this command purges the log alone. Use --dry-run to count first.',
            )
            ->addOption('older-than', null, InputOption::VALUE_REQUIRED, 'Age in days from which an entry is deleted')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Count the entries that would be deleted, and delete nothing')
            ->addOption('batch-size', null, InputOption::VALUE_REQUIRED, 'How many entries are deleted at a time', (string) AdminLogPurger::BATCH_SIZE);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $days = $input->getOption('older-than');

        // Required rather than defaulted: what is deleted cannot be brought back. Zero would
        // delete the entries of this very minute, and a figure past ten years is a typing mistake.
        if (!\is_string($days) || !ctype_digit($days) || (int) $days < 1 || (int) $days > 3650) {
            $output->writeln('<error>--older-than takes a whole number of days, from 1 to 3650.</error>');

            return self::INVALID;
        }

        $batchSize = $input->getOption('batch-size');

        if (!\is_string($batchSize) || !ctype_digit($batchSize) || (int) $batchSize < 1) {
            $output->writeln('<error>--batch-size takes a whole number greater than zero.</error>');

            return self::INVALID;
        }

        $dryRun = (bool) $input->getOption('dry-run');
        $count = $dryRun
            ? $this->purger->countAdminLogs((int) $days)
            : $this->purger->purgeAdminLogs((int) $days, (int) $batchSize);

        $output->writeln(\sprintf(
            $dryRun ? '<info>%d administration log entries older than %d day(s) would be deleted.</info>' : '<info>%d administration log entries older than %d day(s) deleted.</info>',
            $count,
            (int) $days,
        ));

        return self::SUCCESS;
    }
}
