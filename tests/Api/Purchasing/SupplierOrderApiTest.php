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

use PHPUnit\Framework\Attributes\DataProvider;
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Domain\Purchasing\SupplierOrder\SupplierOrderService;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Currency;
use Thelia\Model\ProductSaleElementsQuery;
use Thelia\Model\SupplierOrderLineQuery;
use Thelia\Model\SupplierOrderQuery;
use Thelia\Test\ApiTestCase;
use Thelia\Test\FixtureFactory;
use Thelia\Test\Trait\ForgetsPooledModels;
use Thelia\Test\Trait\RecordsSqlQueries;
use Thelia\Tests\Integration\Domain\Purchasing\PurchasingFixtures;

final class SupplierOrderApiTest extends ApiTestCase
{
    use ForgetsPooledModels;
    use PurchasingFixtures;
    use RecordsSqlQueries;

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
        self::assertEquals(12, json_decode((string) $patched->getContent(), true, flags: \JSON_THROW_ON_ERROR)['quantity'], 'eight on packs of six becomes twelve');

        $sent = $this->jsonRequest('POST', '/api/admin/supplier_orders/'.$orderId.'/mark-sent', token: $token, format: 'json');
        self::assertSame(200, $sent->getStatusCode(), (string) $sent->getContent());
        self::assertSame('sent', json_decode((string) $sent->getContent(), true, flags: \JSON_THROW_ON_ERROR)['state']);

        $confirmed = $this->jsonRequest('POST', '/api/admin/supplier_orders/'.$orderId.'/confirm', ['acknowledgedOn' => '2026-12-12', 'acknowledgementRef' => 'AR-1', 'lines' => [['lineId' => $firstLine['id'], 'confirmedQuantity' => 7, 'confirmedOn' => '2027-01-05']]], $token, 'json');
        self::assertSame(200, $confirmed->getStatusCode(), (string) $confirmed->getContent());

        $half = $this->jsonRequest('POST', '/api/admin/supplier_orders/'.$orderId.'/receive', ['lines' => [['lineId' => $firstLine['id'], 'quantity' => 2.5, 'receivedQuantity' => 0]]], $token, 'json');
        self::assertSame(422, $half->getStatusCode(), 'two and a half of an article sold by the piece: '.$half->getContent());
        self::assertStringContainsString('The quantity must be a whole number.', (string) $half->getContent());
        self::assertSame(1.0, $this->stock($first->getId()));

        $reception = ['lines' => [['lineId' => $firstLine['id'], 'quantity' => 2, 'receivedQuantity' => 0]]];
        $received = $this->jsonRequest('POST', '/api/admin/supplier_orders/'.$orderId.'/receive', $reception, $token, 'json');
        self::assertSame(200, $received->getStatusCode(), (string) $received->getContent());
        self::assertSame('partially_received', json_decode((string) $received->getContent(), true, flags: \JSON_THROW_ON_ERROR)['state']);
        self::assertSame(3.0, $this->stock($first->getId()));

        $twice = $this->jsonRequest('POST', '/api/admin/supplier_orders/'.$orderId.'/receive', $reception, $token, 'json');
        self::assertSame(409, $twice->getStatusCode(), 'the same reception sent again: '.$twice->getContent());
        self::assertStringContainsString('reception_changed', (string) $twice->getContent());
        self::assertSame(3.0, $this->stock($first->getId()), 'nothing received twice');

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
        self::assertSame('51.000000', $single['totalExcludingTaxes'], 'what was ordered, twelve at 4.25');
        self::assertSame('AR-1', $single['acknowledgementRef']);
        self::assertFalse($single['late']);

        $list = $this->jsonRequest('GET', '/api/admin/supplier_orders?supplierId='.$supplier->getId(), token: $token, format: 'json');
        self::assertSame(200, $list->getStatusCode());
        self::assertSame([$orderId], array_column(json_decode((string) $list->getContent(), true, flags: \JSON_THROW_ON_ERROR), 'id'));
    }

    public function testTheListReadsTotalsAndDelaysWithTheOrdersWhateverTheirNumber(): void
    {
        $token = $this->authenticateAsAdmin();
        $supplier = $this->supplier(['leadTimeDays' => 2]);
        $service = $this->getService(SupplierOrderService::class);
        $expected = [];

        foreach ([['1.5', 3.0, '2020-01-06'], ['0.333333', 3.0, null], [null, 2.0, '2020-01-06']] as [$price, $quantity, $sentOn]) {
            [$saleElements] = $this->saleElements($this->factory);
            $this->link($supplier, $saleElements, null === $price ? [] : ['price' => $price]);
            $order = $service->createDraft($supplier->getId());
            $service->addLine($order->getId(), $saleElements->getId(), $quantity, 'en_US');

            if (null !== $sentOn) {
                $service->markSent($order->getId(), new \DateTimeImmutable($sentOn));
            }

            $expected[(int) $order->getId()] = [
                null === $price ? '0.000000' : \sprintf('%.6f', round((float) $price * $quantity, 6)),
                null !== $sentOn,
            ];
        }

        $response = null;
        $statements = $this->recordSqlQueriesWithoutPooledModels(function () use (&$response, $token, $supplier): void {
            $response = $this->jsonRequest('GET', '/api/admin/supplier_orders?supplierId='.$supplier->getId(), token: $token, format: 'json');
        });

        self::assertSame(200, $response?->getStatusCode());
        $read = [];

        foreach (json_decode((string) $response->getContent(), true, flags: \JSON_THROW_ON_ERROR) as $member) {
            $read[(int) $member['id']] = [$member['totalExcludingTaxes'], $member['late']];
            self::assertSame(Currency::getDefaultCurrency()->getCode(), $member['currencyCode']);
        }

        ksort($expected);
        ksort($read);
        self::assertSame($expected, $read, 'the total of each order, and the sent ones are late since 2020');
        $readOrderByOrder = array_filter($statements, static fn (string $statement): bool => str_starts_with($statement, 'SELECT `supplier_order_line`.'));
        self::assertSame([], array_values($readOrderByOrder), 'the lines are summed with the orders, not read order by order');
    }

    public function testALineReceivedInPartsThatAddUpToItsQuantityIsNotLate(): void
    {
        $this->client->disableReboot();
        $token = $this->authenticateAsAdmin();
        [$saleElements, $other] = $this->saleElements($this->factory, 2);
        $saleElements->setQuantityDecimals(1)->save($this->getPropelConnection());
        $supplier = $this->supplier();
        $service = $this->getService(SupplierOrderService::class);
        $order = $service->createDraft($supplier->getId());
        $line = $service->addLine($order->getId(), $saleElements->getId(), 0.9, 'en_US');
        $awaited = $service->addLine($order->getId(), $other->getId(), 1.0, 'en_US');
        $service->markSent($order->getId(), new \DateTimeImmutable('2020-01-06'));
        // The other line is awaited later: the order still waits for goods, without being late for them.
        $confirmed = $this->jsonRequest('POST', '/api/admin/supplier_orders/'.$order->getId().'/confirm', ['lines' => [['lineId' => $awaited->getId(), 'confirmedOn' => (new \DateTimeImmutable('+1 month'))->format('Y-m-d')]]], $token, 'json');
        self::assertSame(200, $confirmed->getStatusCode(), (string) $confirmed->getContent());

        foreach ([0.3, 0.6] as $quantity) {
            self::forgetPooledModels();
            $received = (float) SupplierOrderLineQuery::create()->findPk($line->getId())?->getReceivedQuantity();
            $response = $this->jsonRequest('POST', '/api/admin/supplier_orders/'.$order->getId().'/receive', ['lines' => [['lineId' => $line->getId(), 'quantity' => $quantity, 'receivedQuantity' => $received]]], $token, 'json');
            self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        }

        self::forgetPooledModels();
        $stored = SupplierOrderLineQuery::create()->findPk($line->getId());
        self::assertNotSame(0.0, (float) $stored?->getQuantity() - (float) $stored?->getReceivedQuantity(), 'a double column leaves a crumb: the case under test');
        self::assertSame('partially_received', SupplierOrderQuery::create()->findPk($order->getId())?->getState());

        $list = $this->jsonRequest('GET', '/api/admin/supplier_orders?supplierId='.$supplier->getId(), token: $token, format: 'json');
        self::assertSame([false], array_column(json_decode((string) $list->getContent(), true, flags: \JSON_THROW_ON_ERROR), 'late'), 'the list');
        $single = $this->jsonRequest('GET', '/api/admin/supplier_orders/'.$order->getId(), token: $token, format: 'json');
        self::assertFalse(json_decode((string) $single->getContent(), true, flags: \JSON_THROW_ON_ERROR)['late'], 'the order read alone');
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

    /**
     * @return array{0: int, 1: list<int>} the id of a sent order, and the lines of it
     */
    private function sentOrderToReceive(): array
    {
        [$saleElements] = $this->saleElements($this->factory, 1);
        $service = $this->getService(SupplierOrderService::class);
        $order = $service->createDraft($this->supplier()->getId());
        $line = $service->addLine($order->getId(), $saleElements->getId(), 2.0, 'en_US');
        SupplierOrderLineQuery::create()->filterById($line->getId())->update(['UnitPrice' => '4.5']);
        $service->markSent($order->getId(), new \DateTimeImmutable('2026-12-01'));

        return [$order->getId(), [$line->getId()], $saleElements->getId()];
    }

    private function purchasePrice(int $productSaleElementsId): ?string
    {
        self::forgetPooledModels();

        return ProductSaleElementsQuery::create()->findPk($productSaleElementsId)?->getPurchasePrice();
    }

    /**
     * @return array<string, mixed>
     */
    private function receptionAsksForThePurchasePrice(bool $explicit): array
    {
        return $explicit ? ['all' => true, 'updatePurchasePrice' => true] : ['all' => true];
    }

    public function testABuyerWithoutTheRightOnPurchasePricesReadsNoPriceNorTotal(): void
    {
        $this->client->disableReboot();
        [$orderId, [$lineId]] = $this->sentOrderToReceive();
        $supplierId = (int) SupplierOrderQuery::create()->findPk($orderId)?->getSupplierId();
        $buyer = $this->authenticateAsAdmin($this->factory->restrictedAdmin([AdminResources::SUPPLIER_ORDER => [AccessManager::VIEW, AccessManager::UPDATE]]));

        $line = $this->jsonRequest('GET', '/api/admin/supplier_order_lines/'.$lineId, token: $buyer);
        self::assertSame(200, $line->getStatusCode(), (string) $line->getContent());
        self::assertArrayNotHasKey('unitPrice', json_decode((string) $line->getContent(), true, flags: \JSON_THROW_ON_ERROR), 'only the right on purchase prices shows them');

        $single = $this->jsonRequest('GET', '/api/admin/supplier_orders/'.$orderId, token: $buyer, format: 'json');
        self::assertSame(200, $single->getStatusCode(), (string) $single->getContent());
        $order = json_decode((string) $single->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertArrayNotHasKey('totalExcludingTaxes', $order);
        self::assertCount(1, $order['lines']);
        self::assertArrayNotHasKey('unitPrice', $order['lines'][0]);
        self::assertSame(2.0, (float) $order['lines'][0]['quantity'], 'the rest of the line is still read');

        $list = $this->jsonRequest('GET', '/api/admin/supplier_orders?supplierId='.$supplierId, token: $buyer, format: 'json');
        self::assertSame(200, $list->getStatusCode(), (string) $list->getContent());
        $members = json_decode((string) $list->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame([$orderId], array_column($members, 'id'));
        self::assertArrayNotHasKey('totalExcludingTaxes', $members[0]);
        self::assertStringNotContainsString('4.5', (string) $list->getContent().$single->getContent().$line->getContent());
    }

    public function testABuyerWithoutTheRightOnPurchasePricesCannotWriteThePriceOfALine(): void
    {
        $this->client->disableReboot();
        $buyer = $this->authenticateAsAdmin($this->factory->restrictedAdmin([AdminResources::SUPPLIER_ORDER => [AccessManager::VIEW, AccessManager::UPDATE]]));
        $service = $this->getService(SupplierOrderService::class);
        [$saleElements] = $this->saleElements($this->factory, 1);
        $supplier = $this->supplier();
        $this->link($supplier, $saleElements, ['price' => '4.5']);
        $order = $service->createDraft($supplier->getId());
        $lineId = (int) $service->addLine($order->getId(), $saleElements->getId(), 2.0, 'en_US')->getId();

        $priced = $this->jsonRequest('PATCH', '/api/admin/supplier_order_lines/'.$lineId, ['quantity' => 3, 'unitPrice' => '1.00'], $buyer, 'merge-patch+json');
        self::assertSame(403, $priced->getStatusCode(), (string) $priced->getContent());
        self::forgetPooledModels();
        $stored = SupplierOrderLineQuery::create()->findPk($lineId);
        self::assertSame('4.500000', $stored?->getUnitPrice(), 'the price is left as it was');
        self::assertSame(2.0, (float) $stored?->getQuantity(), 'nothing of the refused request is written');

        $quantity = $this->jsonRequest('PATCH', '/api/admin/supplier_order_lines/'.$lineId, ['quantity' => 3], $buyer, 'merge-patch+json');
        self::assertSame(200, $quantity->getStatusCode(), (string) $quantity->getContent());
        self::assertArrayNotHasKey('unitPrice', json_decode((string) $quantity->getContent(), true, flags: \JSON_THROW_ON_ERROR));
        self::forgetPooledModels();
        self::assertSame('4.500000', SupplierOrderLineQuery::create()->findPk($lineId)?->getUnitPrice(), 'a quantity alone keeps the price');
    }

    public function testABuyerWithTheRightOnPurchasePricesReadsAndWritesThem(): void
    {
        $this->client->disableReboot();
        [$orderId, [$lineId]] = $this->sentOrderToReceive();
        $manager = $this->authenticateAsAdmin($this->factory->restrictedAdmin([
            AdminResources::SUPPLIER_ORDER => [AccessManager::VIEW, AccessManager::UPDATE],
            AdminResources::PURCHASE_PRICE => [AccessManager::VIEW, AccessManager::UPDATE],
        ]));

        $order = json_decode((string) $this->jsonRequest('GET', '/api/admin/supplier_orders/'.$orderId, token: $manager, format: 'json')->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame('9.000000', $order['totalExcludingTaxes']);
        self::assertSame('4.500000', $order['lines'][0]['unitPrice']);
        $line = json_decode((string) $this->jsonRequest('GET', '/api/admin/supplier_order_lines/'.$lineId, token: $manager)->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame('4.500000', $line['unitPrice']);
    }

    public function testTheOrderIsCopiedToTheAddressOfTheShopAndNoOtherOne(): void
    {
        $this->client->disableReboot();
        $storeEmail = ConfigQuery::getStoreEmail();
        ConfigQuery::write('store_email', 'shop@acme.example');
        ConfigQuery::resetCache();

        try {
            [$saleElements] = $this->saleElements($this->factory, 1);
            $supplier = $this->supplier();
            $supplier->setOrderEmail('orders@supplier.example')->save($this->getPropelConnection());
            $service = $this->getService(SupplierOrderService::class);
            $order = $service->createDraft($supplier->getId());
            $service->addLine($order->getId(), $saleElements->getId(), 2.0, 'en_US');
            $token = $this->authenticateAsAdmin();

            foreach ([['someone@elsewhere.example'], ['shop@acme.example', 'someone@elsewhere.example']] as $copyTo) {
                $sent = $this->jsonRequest('POST', '/api/admin/supplier_orders/'.$order->getId().'/send', ['message' => 'Hello', 'copyTo' => $copyTo], $token, 'json');

                self::assertSame(422, $sent->getStatusCode(), (string) $sent->getContent());
                self::assertStringContainsString('copyTo', (string) $sent->getContent(), 'refused for the copy, not for another reason');
                self::forgetPooledModels();
                self::assertSame('draft', SupplierOrderQuery::create()->findPk($order->getId())?->getState(), 'nothing left the shop');
            }

            $sent = $this->jsonRequest('POST', '/api/admin/supplier_orders/'.$order->getId().'/send', ['copyTo' => [' shop@acme.example ']], $token, 'json');
            self::assertSame(200, $sent->getStatusCode(), (string) $sent->getContent());
            self::assertSame('sent', json_decode((string) $sent->getContent(), true, flags: \JSON_THROW_ON_ERROR)['state'], 'the shop may keep a copy');
        } finally {
            ConfigQuery::write('store_email', (string) $storeEmail);
            ConfigQuery::resetCache();
        }
    }

    public function testAConfirmationThatLeavesTheAcknowledgementOutKeepsIt(): void
    {
        $this->client->disableReboot();
        [$orderId, [$lineId]] = $this->sentOrderToReceive();
        $token = $this->authenticateAsAdmin();
        $url = '/api/admin/supplier_orders/'.$orderId.'/confirm';

        self::assertSame(200, $this->jsonRequest('POST', $url, ['acknowledgedOn' => '2026-12-12', 'acknowledgementRef' => 'AR-1'], $token, 'json')->getStatusCode());
        $confirmed = $this->jsonRequest('POST', $url, ['lines' => [['lineId' => $lineId, 'confirmedQuantity' => 1]]], $token, 'json');
        self::assertSame(200, $confirmed->getStatusCode(), (string) $confirmed->getContent());
        self::forgetPooledModels();
        $stored = SupplierOrderQuery::create()->findPk($orderId);
        self::assertSame('AR-1', $stored?->getAcknowledgementRef());
        self::assertSame('2026-12-12', $stored?->getAcknowledgedOn()?->format('Y-m-d'));

        self::assertSame(200, $this->jsonRequest('POST', $url, ['acknowledgedOn' => null, 'acknowledgementRef' => null], $token, 'json')->getStatusCode());
        self::forgetPooledModels();
        $stored = SupplierOrderQuery::create()->findPk($orderId);
        self::assertNull($stored?->getAcknowledgementRef(), 'a null given takes it off');
        self::assertNull($stored?->getAcknowledgedOn());
    }

    public function testADayIsReadAsItIsWritten(): void
    {
        $this->client->disableReboot();
        [$orderId, [$lineId]] = $this->sentOrderToReceive();
        $token = $this->authenticateAsAdmin();
        $this->jsonRequest('POST', '/api/admin/supplier_orders/'.$orderId.'/confirm', ['acknowledgedOn' => '2026-12-12', 'lines' => [['lineId' => $lineId, 'confirmedOn' => '2027-01-05']]], $token, 'json');

        $order = json_decode((string) $this->jsonRequest('GET', '/api/admin/supplier_orders/'.$orderId, token: $token, format: 'json')->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        $line = json_decode((string) $this->jsonRequest('GET', '/api/admin/supplier_order_lines/'.$lineId, token: $token, format: 'json')->getContent(), true, flags: \JSON_THROW_ON_ERROR);

        self::assertSame(['2027-01-05', '2026-12-12'], [$order['expectedOn'], $order['acknowledgedOn']]);
        self::assertSame([$order['lines'][0]['expectedOn'], '2027-01-05'], [$line['expectedOn'], $line['confirmedOn']], 'the line alone says what the order says');
        $patched = $this->jsonRequest('PATCH', '/api/admin/supplier_orders/'.$orderId, ['expectedOn' => $order['expectedOn']], $token, 'merge-patch+json');
        self::assertSame(200, $patched->getStatusCode(), (string) $patched->getContent());
    }

    public function testARefusalCarriesItsReasonApartFromItsMessage(): void
    {
        $token = $this->authenticateAsAdmin();
        $order = json_decode((string) $this->jsonRequest('POST', '/api/admin/supplier_orders', ['supplierId' => $this->supplier()->getId()], $token, 'json')->getContent(), true, flags: \JSON_THROW_ON_ERROR);

        foreach (['mark-sent' => 'empty_order', 'close' => 'transition_refused', 'send' => 'empty_order'] as $action => $reason) {
            $refusal = json_decode((string) $this->jsonRequest('POST', '/api/admin/supplier_orders/'.$order['id'].'/'.$action, token: $token, format: 'json')->getContent(), true, flags: \JSON_THROW_ON_ERROR);

            self::assertSame($reason, $refusal['reason'] ?? null, $action);
            self::assertStringNotContainsString($reason, $refusal['detail'], $action);
        }
    }

    #[DataProvider('theWaysToAskForThePurchasePrice')]
    public function testAReceptionWithoutTheRightOnPurchasePricesNeverWritesThem(bool $explicit): void
    {
        $this->client->disableReboot();
        [$orderId, , $saleElementsId] = $this->sentOrderToReceive();
        self::assertNull($this->purchasePrice($saleElementsId));
        $buyer = $this->authenticateAsAdmin($this->factory->restrictedAdmin([AdminResources::SUPPLIER_ORDER => [AccessManager::VIEW, AccessManager::UPDATE]]));

        $received = $this->jsonRequest('POST', '/api/admin/supplier_orders/'.$orderId.'/receive', $this->receptionAsksForThePurchasePrice($explicit), $buyer, 'json');

        self::assertSame(200, $received->getStatusCode(), (string) $received->getContent());
        self::assertSame('received', json_decode((string) $received->getContent(), true, flags: \JSON_THROW_ON_ERROR)['state']);
        self::assertNull($this->purchasePrice($saleElementsId), 'The reception leaves the purchase price alone.');
    }

    public function testAReceptionWithTheRightOnPurchasePricesWritesThem(): void
    {
        $this->client->disableReboot();
        [$orderId, , $saleElementsId] = $this->sentOrderToReceive();
        self::assertNull($this->purchasePrice($saleElementsId));
        $manager = $this->authenticateAsAdmin($this->factory->restrictedAdmin([
            AdminResources::SUPPLIER_ORDER => [AccessManager::VIEW, AccessManager::UPDATE],
            AdminResources::PURCHASE_PRICE => [AccessManager::VIEW, AccessManager::UPDATE],
        ]));

        $received = $this->jsonRequest('POST', '/api/admin/supplier_orders/'.$orderId.'/receive', ['all' => true], $manager, 'json');

        self::assertSame(200, $received->getStatusCode(), (string) $received->getContent());
        self::assertEqualsWithDelta(4.5, (float) $this->purchasePrice($saleElementsId), 0.000001, 'The purchase price takes the unit price of the line.');
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function theWaysToAskForThePurchasePrice(): iterable
    {
        yield 'by default' => [false];
        yield 'explicitly' => [true];
    }

    private function stock(int $productSaleElementsId): float
    {
        return (float) ProductSaleElementsQuery::create()->findPk($productSaleElementsId)?->getQuantity();
    }
}
