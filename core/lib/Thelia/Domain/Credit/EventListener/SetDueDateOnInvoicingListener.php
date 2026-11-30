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

namespace Thelia\Domain\Credit\EventListener;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Thelia\Core\Event\Order\OrderEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Domain\TradeTerms\TradeTermsResolver;
use Thelia\Model\Customer;

/**
 * Gives an order counted in the outstanding its due date when it is invoiced.
 *
 * The invoice date is the one the order takes when it becomes paid, processing or sent, the
 * transition on which the invoice reference is numbered (priority 64 of ORDER_UPDATE_STATUS,
 * after Thelia\Action\Order::updateStatus has written the status and the date): the due date
 * is calculated from it, a moment later, and the allocation of the reference is left as it is.
 * It does not depend on the allocation being turned on: it reads the date, not the reference.
 *
 * The terms are the ones that apply to the customer at that moment, and the due date is
 * written once: changing the terms later does not move an invoice already due. An order of a
 * customer with no terms, or that is not counted in the outstanding, gets none.
 */
final readonly class SetDueDateOnInvoicingListener
{
    public function __construct(private TradeTermsResolver $tradeTermsResolver)
    {
    }

    #[AsEventListener(event: TheliaEvents::ORDER_UPDATE_STATUS, priority: 63)]
    public function onOrderStatusUpdate(OrderEvent $event): void
    {
        $order = $event->getOrder();
        $invoiceDate = $order->getInvoiceDate();

        if (1 !== (int) $order->getOutstanding() || null !== $order->getDueDate() || null === $invoiceDate) {
            return;
        }

        $customer = $order->getCustomer();

        if (!$customer instanceof Customer) {
            return;
        }

        $applicable = $this->tradeTermsResolver->for($customer);

        if (null === $applicable) {
            return;
        }

        $order
            ->setDueDate($applicable->terms->paymentDelayStart()->dueDate($invoiceDate, (int) $applicable->terms->getPaymentDelayDays()))
            ->setDisableVersioning(true)
            ->save();
    }
}
