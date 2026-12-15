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

use ApiPlatform\Metadata\Get;
use Thelia\Api\Resource\ReplenishmentLine;
use Thelia\Api\State\Provider\ReplenishmentLineProvider;
use Thelia\Domain\Catalog\Stock\OutOfStockPolicy;
use Thelia\Domain\Purchasing\Replenishment\OverstockCalculator;
use Thelia\Domain\Purchasing\Replenishment\ReplenishmentCalculator;
use Thelia\Domain\Purchasing\Replenishment\ReplenishmentPlanCache;
use Thelia\Domain\Purchasing\SupplierOrder\SupplierOrderReceiver;
use Thelia\Domain\Purchasing\SupplierOrder\SupplierOrderService;
use Thelia\Model\ConfigQuery;
use Thelia\Model\OrderProduct;
use Thelia\Model\OrderStatus;
use Thelia\Model\ProductSaleElements;
use Thelia\Model\SupplierOrderLineQuery;
use Thelia\Test\FixtureFactory;
use Thelia\Test\IntegrationTestCase;

/**
 * SC-001, SC-002, FR-002: the same states of supplier orders give the same ordered and in-draft
 * quantities in the replenishment plan, the overstock report and the API.
 */
final class ExpectedQuantityConsistencyTest extends IntegrationTestCase
{
    use PurchasingFixtures;

    private FixtureFactory $factory;

    private \DateTimeImmutable $today;

    protected function setUp(): void
    {
        parent::setUp();
        $this->factory = $this->createFixtureFactory();
        $this->today = new \DateTimeImmutable('today');
        ConfigQuery::write('low_stock_threshold', '5');
        ConfigQuery::write('replenishment_forecast_days', '90');
        ConfigQuery::write('replenishment_coverage_days', '30');
        ConfigQuery::write('sales_forecast_mode', 'simple');
    }

    protected function tearDown(): void
    {
        ConfigQuery::resetCache();

        parent::tearDown();
    }

    public function testEveryConsumerReadsTheSameQuantitiesForTheSameOrders(): void
    {
        $service = $this->getService(SupplierOrderService::class);
        $supplier = $this->supplier();

        $draftOnly = $this->item();
        $service->addLine($service->createDraft($supplier->getId())->getId(), $draftOnly->getId(), 4.0, 'en_US');

        $orderedOnly = $this->item();
        $this->sent($orderedOnly, 3.0);

        $both = $this->item();
        $this->sent($both, 3.0);
        $service->addLine($service->createDraft($supplier->getId())->getId(), $both->getId(), 4.0, 'en_US');

        $partlyReceived = $this->item();
        $order = $this->sent($partlyReceived, 4.0);
        $line = SupplierOrderLineQuery::create()->filterBySupplierOrderId($order)->findOne();
        $this->getService(SupplierOrderReceiver::class)->receive($order, [$line?->getId() => 1.0], null);

        $cases = [
            'draft only' => [$draftOnly, 0.0, 4.0],
            'ordered only' => [$orderedOnly, 3.0, 0.0],
            'both' => [$both, 3.0, 4.0],
            'partly received' => [$partlyReceived, 3.0, 0.0],
        ];

        $plan = $this->getService(ReplenishmentCalculator::class)->compute($this->today);
        $overstock = [];
        foreach ($this->getService(OverstockCalculator::class)->compute(1, null, 'en_US', $this->today) as $row) {
            $overstock[$row->productSaleElementsId] = $row;
        }
        $this->getService(ReplenishmentPlanCache::class)->refresh($this->today);
        $provider = $this->getService(ReplenishmentLineProvider::class);

        foreach ($cases as $name => [$item, $ordered, $inDraft]) {
            $planned = $plan->item($item->getId());
            self::assertNotNull($planned, $name.': still to order, so listed');
            self::assertSame($ordered, $planned->expected->ordered(), $name.': plan, ordered');
            self::assertSame($inDraft, $planned->expected->inDraft, $name.': plan, in draft');

            $line = $provider->provide(new Get(), ['id' => $item->getId()]);
            self::assertInstanceOf(ReplenishmentLine::class, $line, $name);
            self::assertSame($ordered, $line->expectedQuantity, $name.': API, ordered');
            self::assertSame($inDraft, $line->expectedInDraft, $name.': API, in draft');

            $row = $overstock[$item->getId()] ?? null;
            if (0.0 === $ordered) {
                self::assertNull($row, $name.': nothing ordered, no stock: not an overstock');
                continue;
            }
            self::assertNotNull($row, $name.': ordered, so listed');
            self::assertSame($ordered, $row->expected, $name.': overstock, ordered');
            self::assertSame($inDraft, $row->inDraft, $name.': overstock, in draft');
        }
    }

    private function item(): ProductSaleElements
    {
        [$item] = $this->saleElements($this->factory);
        $item->setQuantity(0.0)->setLowStockThreshold(null)->setOutOfStockPolicy(OutOfStockPolicy::Refuse->value)->save($this->getPropelConnection());
        $this->link($this->supplier(), $item, ['isMain' => 1]);
        $order = $this->factory->order(null, ['statusCode' => OrderStatus::CODE_PAID]);
        $order->setCreatedAt($this->today->modify('-10 days'))->save($this->getPropelConnection());
        $this->factory->orderProduct($order, ['productSaleElementsId' => $item->getId(), 'quantity' => 90.0, 'lineType' => OrderProduct::LINE_TYPE_PRODUCT]);

        return $item;
    }

    private function sent(ProductSaleElements $item, float $quantity): int
    {
        $service = $this->getService(SupplierOrderService::class);
        $order = $service->createDraft($this->supplier()->getId());
        $service->addLine($order->getId(), $item->getId(), $quantity, 'en_US');

        return $service->markSent($order->getId(), $this->today)->getId();
    }
}
