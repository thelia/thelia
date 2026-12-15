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

use Thelia\Domain\Purchasing\SupplierOrder\ExpectedQuantityReader;
use Thelia\Domain\Purchasing\SupplierOrder\SupplierOrderReceiver;
use Thelia\Domain\Purchasing\SupplierOrder\SupplierOrderService;
use Thelia\Model\SupplierOrderLineQuery;
use Thelia\Test\FixtureFactory;
use Thelia\Test\IntegrationTestCase;

final class ExpectedQuantityReaderTest extends IntegrationTestCase
{
    use PurchasingFixtures;

    private FixtureFactory $factory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->factory = $this->createFixtureFactory();
    }

    public function testOrderedIsZeroWhenTheWholeExpectedQuantityIsInDraft(): void
    {
        [$item] = $this->saleElements($this->factory);
        $service = $this->getService(SupplierOrderService::class);
        $draft = $service->createDraft($this->supplier()->getId());
        $service->addLine($draft->getId(), $item->getId(), 6.0, 'en_US');

        $expected = $this->getService(ExpectedQuantityReader::class)->forSaleElements([$item->getId()])[$item->getId()];

        self::assertEqualsWithDelta(6.0, $expected->total, 0.0001);
        self::assertEqualsWithDelta(6.0, $expected->inDraft, 0.0001);
        self::assertEqualsWithDelta(0.0, $expected->ordered(), 0.0001);
    }

    public function testOrderedIsWhatRemainsToReceiveOnASentOrderPartiallyReceived(): void
    {
        [$item] = $this->saleElements($this->factory);
        $service = $this->getService(SupplierOrderService::class);
        $order = $service->createDraft($this->supplier()->getId());
        $service->addLine($order->getId(), $item->getId(), 10.0, 'en_US');
        $service->markSent($order->getId(), new \DateTimeImmutable('today'));
        $line = SupplierOrderLineQuery::create()->filterBySupplierOrderId($order->getId())->findOne();
        $this->getService(SupplierOrderReceiver::class)->receive($order->getId(), [$line?->getId() => 6.0], null);

        $expected = $this->getService(ExpectedQuantityReader::class)->forSaleElements([$item->getId()])[$item->getId()];

        self::assertEqualsWithDelta(4.0, $expected->ordered(), 0.0001, '10 ordered, 6 received: 4 remain');
        self::assertEqualsWithDelta(0.0, $expected->inDraft, 0.0001);
    }
}
