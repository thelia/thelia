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

namespace Thelia\Tests\Api\Purchasing;

use Thelia\Domain\Purchasing\Enum\SupplierOrderAlert;
use Thelia\Domain\Purchasing\SupplierOrder\SupplierOrderService;
use Thelia\Test\ApiTestCase;
use Thelia\Tests\Integration\Domain\Purchasing\PurchasingFixtures;

/**
 * The supplier orders of a customer order, and those the shop must look at, on the admin API.
 */
final class SaleTriggeredSupplierOrderApiTest extends ApiTestCase
{
    use PurchasingFixtures;

    public function testTheOrdersOfACustomerOrderAndTheFlaggedOnesAreListed(): void
    {
        $factory = $this->createFixtureFactory();
        $customerOrder = $factory->order();
        $service = static::getContainer()->get(SupplierOrderService::class);
        $linked = $service->createDraft((int) $this->supplier()->getId(), (int) $customerOrder->getId());
        $linked->setAlert(SupplierOrderAlert::SendFailed->value)->save();
        $unflagged = $service->createDraft((int) $this->supplier()->getId());
        $token = $this->authenticateAsAdmin();

        $byOrder = $this->jsonRequest('GET', '/api/admin/supplier_orders?orderId='.$customerOrder->getId(), token: $token, format: 'json');
        $flagged = $this->jsonRequest('GET', '/api/admin/supplier_orders?alert=send_failed', token: $token, format: 'json');

        self::assertSame(200, $byOrder->getStatusCode());
        $read = json_decode((string) $byOrder->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame([(int) $linked->getId()], array_column($read, 'id'));
        self::assertSame((int) $customerOrder->getId(), $read[0]['orderId']);
        self::assertSame('send_failed', $read[0]['alert']);
        $flaggedIds = array_column(json_decode((string) $flagged->getContent(), true, flags: \JSON_THROW_ON_ERROR), 'id');
        self::assertContains((int) $linked->getId(), $flaggedIds);
        self::assertNotContains((int) $unflagged->getId(), $flaggedIds);
    }
}
