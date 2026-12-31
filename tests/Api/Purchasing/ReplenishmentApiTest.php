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
use Thelia\Domain\Catalog\Stock\OutOfStockPolicy;
use Thelia\Domain\Purchasing\Replenishment\ReplenishmentSettings;
use Thelia\Domain\Purchasing\SupplierOrder\SupplierOrderService;
use Thelia\Model\ConfigQuery;
use Thelia\Model\SupplierOrderLineQuery;
use Thelia\Test\ApiTestCase;
use Thelia\Test\FixtureFactory;
use Thelia\Tests\Integration\Domain\Purchasing\PurchasingFixtures;

final class ReplenishmentApiTest extends ApiTestCase
{
    use PurchasingFixtures;

    private FixtureFactory $factory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->factory = $this->createFixtureFactory();
    }

    public function testTheLinesToOrderAreReadAndTurnedIntoOneDraftPerSupplier(): void
    {
        $token = $this->authenticateAsAdmin();
        [$first, $second] = $this->saleElements($this->factory, 2);
        foreach ([$first, $second] as $item) {
            $item->setQuantity(0.0)->setLowStockThreshold(2.0)->setOutOfStockPolicy(OutOfStockPolicy::Refuse->value)->save($this->getPropelConnection());
        }
        $second->setQuantityDecimals(1)->save($this->getPropelConnection());
        $firstSupplier = $this->supplier(['leadTimeDays' => 3]);
        $secondSupplier = $this->supplier();
        $this->link($firstSupplier, $first, ['isMain' => 1, 'price' => '4.5'])->setPackQuantity(6.0)->save($this->getPropelConnection());
        $this->link($secondSupplier, $second, ['isMain' => 1]);

        $list = $this->jsonRequest('GET', '/api/admin/replenishment_lines?supplierId='.$firstSupplier->getId(), token: $token, format: 'json');
        self::assertSame(200, $list->getStatusCode(), (string) $list->getContent());
        $lines = json_decode((string) $list->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame([$first->getId()], array_column($lines, 'id'));
        self::assertSame(6.0, (float) $lines[0]['proposedQuantity'], '3 to go above the threshold, by the pack of 6');
        self::assertSame(3, $lines[0]['leadTimeDays']);
        self::assertFalse($lines[0]['leadTimeEstimated']);
        self::assertSame('4.500000', $lines[0]['unitPrice']);
        self::assertSame($firstSupplier->getId(), $lines[0]['supplierId']);

        $single = $this->jsonRequest('GET', '/api/admin/replenishment_lines/'.$second->getId(), token: $token, format: 'json');
        self::assertSame(200, $single->getStatusCode(), (string) $single->getContent());
        $estimated = json_decode((string) $single->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame(7, $estimated['leadTimeDays'] ?? null, 'no lead time on the link nor on the supplier: the default of the shop');
        self::assertTrue($estimated['leadTimeEstimated'] ?? null);

        $created = $this->jsonRequest('POST', '/api/admin/replenishment_lines/create-orders', ['orders' => [
            ['supplierId' => $firstSupplier->getId(), 'lines' => [['productSaleElementsId' => $first->getId(), 'quantity' => 6]]],
            ['supplierId' => $secondSupplier->getId(), 'lines' => [['productSaleElementsId' => $second->getId(), 'quantity' => 2.5]]],
        ]], $token, 'json');
        self::assertSame(201, $created->getStatusCode(), (string) $created->getContent());
        $orders = json_decode((string) $created->getContent(), true, flags: \JSON_THROW_ON_ERROR)['supplierOrders'];
        self::assertSame([$firstSupplier->getId(), $secondSupplier->getId()], array_column($orders, 'supplierId'));
        self::assertSame(2.5, SupplierOrderLineQuery::create()->filterBySupplierOrderId($orders[1]['id'])->findOne()?->getQuantity());

        $after = json_decode((string) $this->jsonRequest('GET', '/api/admin/replenishment_lines/'.$first->getId(), token: $token, format: 'json')->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame(6.0, (float) $after['expectedInDraft'], 'still listed, its draft shown');

        self::assertSame(422, $this->jsonRequest('POST', '/api/admin/replenishment_lines/create-orders', ['orders' => [['supplierId' => $firstSupplier->getId(), 'lines' => [['productSaleElementsId' => $first->getId(), 'quantity' => 0]]]]], $token, 'json')->getStatusCode());
        $refused = $this->jsonRequest('POST', '/api/admin/replenishment_lines/create-orders', ['orders' => [['supplierId' => $secondSupplier->getId(), 'lines' => [['productSaleElementsId' => $first->getId(), 'quantity' => 1]]]]], $token, 'json');
        self::assertSame(422, $refused->getStatusCode(), 'a supplier the article is not ordered from');
        self::assertStringContainsString('not replenished from supplier', (string) $refused->getContent());
        self::assertSame(422, $this->jsonRequest('POST', '/api/admin/replenishment_lines/create-orders', ['orders' => [['supplierId' => 999999, 'lines' => [['productSaleElementsId' => $first->getId(), 'quantity' => 1]]]]], $token, 'json')->getStatusCode());
    }

    public function testTheExpectedQuantityIsWhatIsOrderedAndTheDraftIsShownApart(): void
    {
        $token = $this->authenticateAsAdmin();
        [$item] = $this->saleElements($this->factory);
        $item->setQuantity(0.0)->setLowStockThreshold(20.0)->setOutOfStockPolicy(OutOfStockPolicy::Refuse->value)->save($this->getPropelConnection());
        $supplier = $this->supplier();
        $this->link($supplier, $item, ['isMain' => 1]);
        $service = $this->getService(SupplierOrderService::class);
        $sent = $service->createDraft($supplier->getId());
        $service->addLine($sent->getId(), $item->getId(), 10.0, 'en_US');
        $service->markSent($sent->getId(), new \DateTimeImmutable('today'));
        $draft = $service->createDraft($supplier->getId());
        $service->addLine($draft->getId(), $item->getId(), 6.0, 'en_US');

        $response = $this->jsonRequest('GET', '/api/admin/replenishment_lines/'.$item->getId(), token: $token, format: 'json');
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $line = json_decode((string) $response->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame(10.0, (float) $line['expectedQuantity'], 'on order, without the draft');
        self::assertSame(6.0, (float) $line['expectedInDraft']);
    }

    public function testSafetyDaysRetainedAreGivenOnEachLine(): void
    {
        $token = $this->authenticateAsAdmin();
        [$own, $shop] = $this->saleElements($this->factory, 2);
        foreach ([$own, $shop] as $item) {
            $item->setQuantity(0.0)->setLowStockThreshold(2.0)->setOutOfStockPolicy(OutOfStockPolicy::Refuse->value)->save($this->getPropelConnection());
        }
        $withMargin = $this->supplier();
        $withMargin->setSafetyDays(4)->save($this->getPropelConnection());
        $this->link($withMargin, $own, ['isMain' => 1]);
        $this->link($this->supplier(), $shop, ['isMain' => 1]);
        ConfigQuery::write(ReplenishmentSettings::SAFETY_DAYS, '2');

        try {
            $list = $this->jsonRequest('GET', '/api/admin/replenishment_lines', token: $token, format: 'json');
            self::assertSame(200, $list->getStatusCode(), (string) $list->getContent());
            $lines = array_column(json_decode((string) $list->getContent(), true, flags: \JSON_THROW_ON_ERROR), null, 'id');
            foreach ([$own->getId() => 4, $shop->getId() => 2] as $id => $expected) {
                self::assertArrayHasKey($id, $lines);
                self::assertArrayHasKey('safetyDays', $lines[$id]);
                self::assertSame($expected, $lines[$id]['safetyDays']);
            }

            $single = $this->jsonRequest('GET', '/api/admin/replenishment_lines/'.$own->getId(), token: $token, format: 'json');
            self::assertSame(200, $single->getStatusCode(), (string) $single->getContent());
            $line = json_decode((string) $single->getContent(), true, flags: \JSON_THROW_ON_ERROR);
            self::assertArrayHasKey('safetyDays', $line);
            self::assertSame(4, $line['safetyDays']);
        } finally {
            ConfigQuery::resetCache();
        }
    }

    public function testWithoutTheRightOnTheSupplierOrdersNothingIsReadNorCreated(): void
    {
        $stranger = $this->authenticateAsAdmin($this->factory->restrictedAdmin([AdminResources::PRODUCT => [AccessManager::VIEW]]));
        self::assertSame(403, $this->jsonRequest('GET', '/api/admin/replenishment_lines', token: $stranger)->getStatusCode());
        self::assertSame(403, $this->jsonRequest('POST', '/api/admin/replenishment_lines/create-orders', ['orders' => []], $stranger, 'json')->getStatusCode());

        $reader = $this->authenticateAsAdmin($this->factory->restrictedAdmin([AdminResources::SUPPLIER_ORDER => [AccessManager::VIEW]]));
        self::assertSame(200, $this->jsonRequest('GET', '/api/admin/replenishment_lines', token: $reader, format: 'json')->getStatusCode());
        self::assertSame(403, $this->jsonRequest('POST', '/api/admin/replenishment_lines/create-orders', ['orders' => []], $reader, 'json')->getStatusCode(), 'reading is not creating');
    }
}
