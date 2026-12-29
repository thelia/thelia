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
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Thelia\Domain\OrderApproval\Service\OrderApprovalMaintenance;

/**
 * To schedule, every hour for instance: it expires the order approval requests past their delay
 * and reminds the approvers of the ones about to expire. Running it again changes nothing.
 */
#[AsCommand(name: 'order-approval:process', description: 'Expire the order approval requests past their delay and remind the approvers of the ones about to expire.')]
final class OrderApprovalProcessCommand extends ContainerAwareCommand
{
    public function __construct(private readonly OrderApprovalMaintenance $maintenance)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('batch-size', null, InputOption::VALUE_REQUIRED, 'Requests read per statement', (string) OrderApprovalMaintenance::DEFAULT_BATCH_SIZE);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $batchSize = $input->getOption('batch-size');

        if (!\is_string($batchSize) || !ctype_digit($batchSize) || (int) $batchSize < 1) {
            $output->writeln('<error>The batch size must be a whole number above zero.</error>');

            return Command::INVALID;
        }

        // A console run has no request: the e-mails show the logo at the address of the shop.
        $this->initRequest();

        $expired = $this->maintenance->expireDue((int) $batchSize);
        $reminded = $this->maintenance->remindDue((int) $batchSize);

        $output->writeln(\sprintf('<info>%d order approval request(s) expired, %d reminded</info>', $expired, $reminded));

        return Command::SUCCESS;
    }
}
