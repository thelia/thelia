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
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Lock\LockFactory;
use Thelia\Domain\Purchasing\SupplierOrder\SaleTriggeredSupplierOrders;

#[AsCommand(name: 'supplier-order:send-due', description: 'Send the drafts the sales opened to the suppliers in the automatic mode whose sending hour has come.')]
class SupplierOrderSendDueCommand extends ContainerAwareCommand
{
    private const float LOCK_TTL_SECONDS = 3600.0;

    public function __construct(
        protected SaleTriggeredSupplierOrders $orders,
        protected LockFactory $lockFactory,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setHelp(
            'Run it every few minutes from the scheduler of the server, or let the scheduler of the shop run it. '
            .'A draft opened by the sales leaves once the sending hour of its supplier has come after it was opened: '
            .'a sale made after that hour waits for the next day. A flagged draft waits for the merchant.',
        );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        // Held for the whole run: the default life of a lock, five minutes, is the period of the
        // schedule, and a run that sends many drafts may last longer.
        $lock = $this->lockFactory->createLock('thelia.supplier_order_send_due', self::LOCK_TTL_SECONDS);

        if (!$lock->acquire()) {
            $output->writeln('<comment>Supplier orders</comment>: another run is in progress, nothing sent.');

            return self::SUCCESS;
        }

        try {
            // A console run has no request: the e-mail and its PDF build links to the shop.
            $this->initRequest();
            $sent = $this->orders->sendDue();
        } finally {
            $lock->release();
        }

        $output->writeln(\sprintf('<info>Supplier orders</info>: %d sent.', \count($sent)));

        return self::SUCCESS;
    }
}
