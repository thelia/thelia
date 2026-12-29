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

use Thelia\Domain\Credit\Service\SettlementService;
use Thelia\Domain\Customer\Service\CustomerAnonymizer;
use Thelia\Domain\Customer\Service\CustomerPersonalDataExporter;
use Thelia\Model\Order;
use Thelia\Model\OrderSettlement;
use Thelia\Model\OrderSettlementQuery;

/**
 * The payments recorded on the orders of a customer are part of their personal data: they are
 * exported with it, and an anonymization keeps the payment without what was written about it.
 */
final class OrderSettlementPersonalDataTest extends CreditTestCase
{
    public function testTheExportListsThePaymentsOfTheOrdersOfTheCustomerOnly(): void
    {
        $customer = $this->customer();
        $order = $this->orderOf($customer, '800');
        $this->settle($order, '300', 'VIR-42', 'Paid by Zoe Martin');
        $other = $this->customer();
        $this->settle($this->orderOf($other, '100'), '50', 'VIR-43', null);

        $settlements = $this->getService(CustomerPersonalDataExporter::class)->export($customer)['order_settlements'] ?? [];

        self::assertSame([[
            'order_reference' => $order->getRef(),
            'amount' => '300.000000',
            'currency' => $order->getCurrency()?->getCode(),
            'paid_at' => '2026-06-10',
            'method' => 'transfer',
            'reference' => 'VIR-42',
            'note' => 'Paid by Zoe Martin',
            'cancelled_at' => null,
            'cancel_reason' => null,
        ]], $settlements);
    }

    public function testAnAnonymizationKeepsThePaymentWithoutItsNotes(): void
    {
        $customer = $this->customer();
        $order = $this->orderOf($customer, '800');
        $settlement = $this->settle($order, '300', 'VIR-42', 'Paid by Zoe Martin');
        $this->getService(SettlementService::class)->cancel($settlement, 'Zoe Martin called', $this->fixtures->admin());
        $ofAnother = $this->settle($this->orderOf($this->customer(), '100'), '50', 'VIR-43', 'Paid by Ana Diaz');

        $this->getService(CustomerAnonymizer::class)->anonymize($customer);

        $stored = OrderSettlementQuery::create()->findPk($settlement->getId());
        self::assertNull($stored?->getNote());
        self::assertNull($stored->getCancelReason());
        self::assertSame(['300.000000', 'VIR-42'], [$stored->getAmount(), $stored->getReference()], 'The accounting keeps the payment.');
        self::assertNotNull($stored->getCancelledAt());
        self::assertSame('Paid by Ana Diaz', OrderSettlementQuery::create()->findPk($ofAnother->getId())?->getNote());
    }

    private function settle(Order $order, string $amount, string $reference, ?string $note): OrderSettlement
    {
        return $this->getService(SettlementService::class)->record($order, $amount, new \DateTimeImmutable('2026-06-10'), 'transfer', $reference, $note, $this->fixtures->admin());
    }
}
