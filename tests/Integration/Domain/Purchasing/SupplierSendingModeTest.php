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
 * The automatic sending mode of a supplier needs an address to send to.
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
}
