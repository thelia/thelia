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

namespace Thelia\Tests\Integration\Domain\DataTransfer;

use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Domain\DataTransfer\Export\ResourceRestrictedExportInterface;
use Thelia\Domain\DataTransfer\Export\Type\DuePaymentsExport;
use Thelia\Model\LangQuery;
use Thelia\Model\OrderSettlement;
use Thelia\Tests\Integration\Credit\CreditTestCase;

final class DuePaymentsExportTest extends CreditTestCase
{
    public function testTheExportIsRegisteredAndAsksForTheCreditResource(): void
    {
        $declared = (string) file_get_contents(THELIA_LIB.'Config/Resources/export.xml');

        self::assertStringContainsString('id="thelia.export.due_payments" class="Thelia\\Domain\\DataTransfer\\Export\\Type\\DuePaymentsExport" category_id="thelia.export.orders"', $declared, 'The export is registered like the others.');
        self::assertInstanceOf(ResourceRestrictedExportInterface::class, new DuePaymentsExport());
        self::assertSame(AdminResources::CUSTOMER_CREDIT, (new DuePaymentsExport())->requiredResource());
    }

    public function testAnOrderStillDueIsOneRowWithItsExactAmounts(): void
    {
        $customer = $this->fixtures->customer($this->fixtures->customerTitle(), ['firstname' => '=HYPERLINK("x")', 'lastname' => 'Payer']);
        $order = $this->orderOf($customer, '800.12');
        $order->setDueDate(new \DateTimeImmutable('2026-03-01'))->save($this->getPropelConnection());
        (new OrderSettlement())
            ->setOrderId((int) $order->getId())->setAmount('300')->setCurrencyId((int) $order->getCurrencyId())
            ->setPaidAt(new \DateTimeImmutable('2026-06-01'))->setMethod('transfer')->setAdminId(1)->setAdminLogin('admin')
            ->save($this->getPropelConnection());
        $settled = $this->orderOf($customer, '50');
        (new OrderSettlement())
            ->setOrderId((int) $settled->getId())->setAmount('50')->setCurrencyId((int) $settled->getCurrencyId())
            ->setPaidAt(new \DateTimeImmutable('2026-06-01'))->setMethod('transfer')->setAdminId(1)->setAdminLogin('admin')
            ->save($this->getPropelConnection());

        $export = new DuePaymentsExport();
        $export->setLang(LangQuery::create()->findOneByLocale('en_US'));
        $rows = [];
        foreach ($export as $row) {
            if (($row['order_ref'] ?? null) === $order->getRef()) {
                $rows[] = $export->applyOrderAndAliases($export->beforeSerialize($row));
            }
            self::assertNotSame($settled->getRef(), $row['order_ref'] ?? null, 'A settled order is not due.');
        }

        self::assertCount(1, $rows);
        self::assertSame('2026-03-01', $rows[0]['due_date']);
        self::assertSame('800.12', $rows[0]['total']);
        self::assertSame('300.00', $rows[0]['settled']);
        self::assertSame('500.12', $rows[0]['balance']);
        self::assertSame('500.12', $rows[0]['remaining_default_currency']);
        self::assertStringStartsNotWith('=', (string) $rows[0]['customer'], 'A name that looks like a formula is neutralized.');
        self::assertGreaterThan(0, $rows[0]['days_overdue']);
    }
}
