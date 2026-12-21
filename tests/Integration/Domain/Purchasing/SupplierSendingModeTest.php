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

namespace Thelia\Tests\Integration\Domain\Purchasing;

use Thelia\Domain\Purchasing\Enum\SupplierSendingMode;
use Thelia\Domain\Purchasing\Exception\InvalidSupplierDataException;
use Thelia\Domain\Purchasing\Supplier\SupplierData;
use Thelia\Domain\Purchasing\Supplier\SupplierService;
use Thelia\Test\IntegrationTestCase;

/**
 * The automatic sending mode of a supplier needs an address to send to, and sends at the hour of
 * the supplier.
 */
final class SupplierSendingModeTest extends IntegrationTestCase
{
    public function testTheAutomaticModeIsRefusedWithoutAnOrderAddressAndKeptWithOne(): void
    {
        $service = $this->getService(SupplierService::class);

        foreach ([null, '  '] as $address) {
            try {
                $service->create(new SupplierData('Martin', orderEmail: $address, sendingMode: SupplierSendingMode::Automatic));
                self::fail('Nobody to send to.');
            } catch (InvalidSupplierDataException $refusal) {
                self::assertSame('sendingMode', $refusal->getField());
            }
        }

        $supplier = $service->create(new SupplierData('Martin', orderEmail: 'achats@martin.example', sendingMode: SupplierSendingMode::Automatic));

        self::assertSame(SupplierSendingMode::Automatic->value, $supplier->getSendingMode());
    }

    public function testTheSendingHourIsFiveInTheAfternoonUntilChangedAndKeptWhenNotGiven(): void
    {
        $service = $this->getService(SupplierService::class);
        $supplier = $service->create(new SupplierData('Martin', orderEmail: 'achats@martin.example', sendingMode: SupplierSendingMode::Automatic));

        self::assertSame('17:00:00', $supplier->getSendingTime('H:i:s'));

        $service->update((int) $supplier->getId(), new SupplierData('Martin', orderEmail: 'achats@martin.example', sendingMode: SupplierSendingMode::Automatic, sendingTime: '09:30'));
        $supplier->reload();
        self::assertSame('09:30:00', $supplier->getSendingTime('H:i:s'));

        $service->update((int) $supplier->getId(), new SupplierData('Martin', orderEmail: 'achats@martin.example', sendingMode: SupplierSendingMode::Automatic));
        $supplier->reload();
        self::assertSame('09:30:00', $supplier->getSendingTime('H:i:s'), 'A save that does not give the hour keeps it.');
    }

    public function testASendingHourThatIsNoTimeOfTheDayIsRefused(): void
    {
        $service = $this->getService(SupplierService::class);

        foreach (['24:00', '9h30', '17:60', ''] as $hour) {
            try {
                $service->create(new SupplierData('Martin', sendingTime: $hour));
                self::fail($hour.' is no time of the day.');
            } catch (InvalidSupplierDataException $refusal) {
                self::assertSame('sendingTime', $refusal->getField());
            }
        }
    }
}
