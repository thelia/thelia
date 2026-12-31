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

    public function testEachLineGivesTheCustomerOrdersThatAskedForItAndTheFlaggedOnesAreListed(): void
    {
        $factory = $this->createFixtureFactory();
        $first = $factory->order();
        $second = $factory->order();
        $supplier = $this->supplier();
        $saleElements = $this->saleElements($factory)[0];
        $this->link($supplier, $saleElements, ['isMain' => 1]);
        $service = static::getContainer()->get(SupplierOrderService::class);
        $draft = $service->addSaleToDraft((int) $supplier->getId(), (int) $first->getId(), static fn (): array => [(int) $saleElements->getId() => 1.0], 'en_US', SupplierOrderAlert::SendFailed->value);
        $service->addSaleToDraft((int) $supplier->getId(), (int) $second->getId(), static fn (): array => [(int) $saleElements->getId() => 2.0], 'en_US');
        $unflagged = $service->createDraft((int) $this->supplier()->getId());
        $token = $this->authenticateAsAdmin();

        $single = $this->jsonRequest('GET', '/api/admin/supplier_orders/'.$draft?->getId(), token: $token, format: 'json');
        $flagged = $this->jsonRequest('GET', '/api/admin/supplier_orders?alert=send_failed', token: $token, format: 'json');

        self::assertSame(200, $single->getStatusCode());
        $read = json_decode((string) $single->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertTrue($read['saleTriggered']);
        self::assertSame((int) $first->getId(), $read['orderId'], 'Deprecated: the customer order that opened the draft.');
        self::assertSame(3.0, (float) $read['lines'][0]['quantity'], 'One line for the two sales.');
        self::assertSame([
            ['orderId' => (int) $first->getId(), 'orderRef' => (string) $first->getRef(), 'quantity' => 1.0],
            ['orderId' => (int) $second->getId(), 'orderRef' => (string) $second->getRef(), 'quantity' => 2.0],
        ], array_map(static fn (array $asked): array => array_merge($asked, ['quantity' => (float) $asked['quantity']]), $read['lines'][0]['customerOrders']));
        $flaggedIds = array_column(json_decode((string) $flagged->getContent(), true, flags: \JSON_THROW_ON_ERROR), 'id');
        self::assertContains((int) $draft?->getId(), $flaggedIds);
        self::assertNotContains((int) $unflagged->getId(), $flaggedIds);

        $byOrder = $this->jsonRequest('GET', '/api/admin/supplier_orders?orderId='.$first->getId(), token: $token, format: 'json');
        self::assertSame([(int) $draft?->getId()], array_column(json_decode((string) $byOrder->getContent(), true, flags: \JSON_THROW_ON_ERROR), 'id'));
    }

    public function testTheSingleCustomerOrderIsDocumentedAsDeprecated(): void
    {
        $this->client->request('GET', '/api/docs.jsonopenapi', server: ['HTTP_ACCEPT' => 'application/vnd.openapi+json']);
        $response = $this->client->getResponse();

        self::assertSame(200, $response->getStatusCode());
        $documentation = json_decode((string) $response->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        $deprecated = array_column(
            array_filter($documentation['paths']['/api/admin/supplier_orders']['get']['parameters'], static fn (array $parameter): bool => $parameter['deprecated'] ?? false),
            'name',
        );
        self::assertSame(['orderId', 'orderId[]'], array_values($deprecated));
    }
}
