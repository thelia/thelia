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

use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Model\ProductSaleElementsQuery;
use Thelia\Test\ApiTestCase;
use Thelia\Test\FixtureFactory;
use Thelia\Tests\Integration\Domain\Purchasing\PurchasingFixtures;

final class SupplierOrderApiTest extends ApiTestCase
{
    use PurchasingFixtures;

    private FixtureFactory $factory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->factory = $this->createFixtureFactory();
    }

    public function testAnOrderIsPreparedSentConfirmedReceivedAndItsReceptionCancelled(): void
    {
        $token = $this->authenticateAsAdmin();
        [$first, $second] = $this->saleElements($this->factory, 2);
        $first->setQuantity(1.0)->save($this->getPropelConnection());
        $supplier = $this->supplier(['leadTimeDays' => 5]);
        $this->link($supplier, $first, ['price' => '4.5'])->setPackQuantity(6.0)->save($this->getPropelConnection());

        $created = $this->jsonRequest('POST', '/api/admin/supplier_orders', ['supplierId' => $supplier->getId()], $token, 'json');
        self::assertSame(201, $created->getStatusCode(), (string) $created->getContent());
        $order = json_decode((string) $created->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame('draft', $order['state'] ?? null, (string) $created->getContent());
        $orderId = $order['id'];

        $line = $this->jsonRequest('POST', '/api/admin/supplier_order_lines', ['supplierOrderId' => $orderId, 'productSaleElementsId' => $first->getId(), 'quantity' => 5], $token, 'json');
        self::assertSame(201, $line->getStatusCode(), (string) $line->getContent());
        $firstLine = json_decode((string) $line->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame(6.0, (float) $firstLine['quantity']);
        self::assertSame('4.500000', $firstLine['unitPrice']);

        $other = json_decode((string) $this->jsonRequest('POST', '/api/admin/supplier_order_lines', ['supplierOrderId' => $orderId, 'productSaleElementsId' => $second->getId()], $token, 'json')->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame(204, $this->jsonRequest('DELETE', '/api/admin/supplier_order_lines/'.$other['id'], token: $token)->getStatusCode());

        $patched = $this->jsonRequest('PATCH', '/api/admin/supplier_order_lines/'.$firstLine['id'], ['quantity' => 8, 'unitPrice' => '4.25'], $token, 'merge-patch+json');
        self::assertSame(200, $patched->getStatusCode(), (string) $patched->getContent());

        $sent = $this->jsonRequest('POST', '/api/admin/supplier_orders/'.$orderId.'/mark-sent', token: $token, format: 'json');
        self::assertSame(200, $sent->getStatusCode(), (string) $sent->getContent());
        self::assertSame('sent', json_decode((string) $sent->getContent(), true, flags: \JSON_THROW_ON_ERROR)['state']);

        $confirmed = $this->jsonRequest('POST', '/api/admin/supplier_orders/'.$orderId.'/confirm', ['acknowledgedOn' => '2026-12-12', 'acknowledgementRef' => 'AR-1', 'lines' => [['lineId' => $firstLine['id'], 'confirmedQuantity' => 7, 'confirmedOn' => '2027-01-05']]], $token, 'json');
        self::assertSame(200, $confirmed->getStatusCode(), (string) $confirmed->getContent());

        $reception = ['lines' => [['lineId' => $firstLine['id'], 'quantity' => 2.5, 'receivedQuantity' => 0]]];
        $received = $this->jsonRequest('POST', '/api/admin/supplier_orders/'.$orderId.'/receive', $reception, $token, 'json');
        self::assertSame(200, $received->getStatusCode(), (string) $received->getContent());
        self::assertSame('partially_received', json_decode((string) $received->getContent(), true, flags: \JSON_THROW_ON_ERROR)['state']);
        self::assertSame(3.5, $this->stock($first->getId()));

        $twice = $this->jsonRequest('POST', '/api/admin/supplier_orders/'.$orderId.'/receive', $reception, $token, 'json');
        self::assertSame(409, $twice->getStatusCode(), 'the same reception sent again: '.$twice->getContent());
        self::assertStringContainsString('reception_changed', (string) $twice->getContent());
        self::assertSame(3.5, $this->stock($first->getId()), 'nothing received twice');

        $unseen = $this->jsonRequest('POST', '/api/admin/supplier_orders/'.$orderId.'/receive', ['lines' => [['lineId' => $firstLine['id'], 'quantity' => 1]]], $token, 'json');
        self::assertSame(422, $unseen->getStatusCode(), 'a line says what it saw received: '.$unseen->getContent());

        $back = $this->jsonRequest('POST', '/api/admin/supplier_orders/'.$orderId.'/cancel-last-reception', token: $token, format: 'json');
        self::assertSame('sent', json_decode((string) $back->getContent(), true, flags: \JSON_THROW_ON_ERROR)['state']);
        self::assertSame(1.0, $this->stock($first->getId()));

        $all = $this->jsonRequest('POST', '/api/admin/supplier_orders/'.$orderId.'/receive', ['all' => true], $token, 'json');
        self::assertSame('received', json_decode((string) $all->getContent(), true, flags: \JSON_THROW_ON_ERROR)['state']);
        self::assertSame(8.0, $this->stock($first->getId()), 'the seven confirmed');

        $read = $this->jsonRequest('GET', '/api/admin/supplier_orders/'.$orderId, token: $token, format: 'json');
        $single = json_decode((string) $read->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertCount(1, $single['lines']);
        self::assertSame('34.000000', $single['totalExcludingTaxes'], 'what was ordered, eight at 4.25');
        self::assertSame('AR-1', $single['acknowledgementRef']);
        self::assertFalse($single['late']);

        $list = $this->jsonRequest('GET', '/api/admin/supplier_orders?supplierId='.$supplier->getId(), token: $token, format: 'json');
        self::assertSame(200, $list->getStatusCode());
        self::assertSame([$orderId], array_column(json_decode((string) $list->getContent(), true, flags: \JSON_THROW_ON_ERROR), 'id'));
    }

    public function testWhatTheStateDoesNotAllowIsAConflict(): void
    {
        $token = $this->authenticateAsAdmin();
        $order = json_decode((string) $this->jsonRequest('POST', '/api/admin/supplier_orders', ['supplierId' => $this->supplier()->getId()], $token, 'json')->getContent(), true, flags: \JSON_THROW_ON_ERROR);

        self::assertSame(409, $this->jsonRequest('POST', '/api/admin/supplier_orders/'.$order['id'].'/close', token: $token, format: 'json')->getStatusCode());
        self::assertSame(422, $this->jsonRequest('POST', '/api/admin/supplier_orders/'.$order['id'].'/mark-sent', token: $token, format: 'json')->getStatusCode(), 'an empty order');
        self::assertSame(404, $this->jsonRequest('POST', '/api/admin/supplier_orders/999999/cancel', token: $token, format: 'json')->getStatusCode());
        self::assertSame(422, $this->jsonRequest('POST', '/api/admin/supplier_orders', ['supplierId' => '1'], $token, 'json')->getStatusCode());
    }

    public function testWithoutTheRightNothingIsReadNorWritten(): void
    {
        $order = json_decode((string) $this->jsonRequest('POST', '/api/admin/supplier_orders', ['supplierId' => $this->supplier()->getId()], $this->authenticateAsAdmin(), 'json')->getContent(), true, flags: \JSON_THROW_ON_ERROR);

        $stranger = $this->authenticateAsAdmin($this->factory->restrictedAdmin([AdminResources::PRODUCT => [AccessManager::VIEW]]));
        self::assertSame(403, $this->jsonRequest('GET', '/api/admin/supplier_orders', token: $stranger)->getStatusCode());
        self::assertSame(403, $this->jsonRequest('GET', '/api/admin/supplier_orders/'.$order['id'], token: $stranger)->getStatusCode());
        self::assertSame(403, $this->jsonRequest('POST', '/api/admin/supplier_orders', ['supplierId' => 1], $stranger, 'json')->getStatusCode());

        $reader = $this->authenticateAsAdmin($this->factory->restrictedAdmin([AdminResources::SUPPLIER_ORDER => [AccessManager::VIEW]]));
        self::assertSame(200, $this->jsonRequest('GET', '/api/admin/supplier_orders/'.$order['id'], token: $reader)->getStatusCode());
        self::assertSame(403, $this->jsonRequest('POST', '/api/admin/supplier_orders/'.$order['id'].'/cancel', token: $reader, format: 'json')->getStatusCode(), 'reading is not changing');
    }

    private function stock(int $productSaleElementsId): float
    {
        return (float) ProductSaleElementsQuery::create()->findPk($productSaleElementsId)?->getQuantity();
    }
}
