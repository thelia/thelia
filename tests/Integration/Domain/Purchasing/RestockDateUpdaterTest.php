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

use Thelia\Domain\Purchasing\SupplierOrder\RestockDateUpdater;
use Thelia\Domain\Purchasing\SupplierOrder\SupplierOrderReceiver;
use Thelia\Domain\Purchasing\SupplierOrder\SupplierOrderService;
use Thelia\Model\SupplierOrderLineQuery;
use Thelia\Test\FixtureFactory;
use Thelia\Test\IntegrationTestCase;

final class RestockDateUpdaterTest extends IntegrationTestCase
{
    use PurchasingFixtures;
    use SupplierOrderFixtures;

    private FixtureFactory $factory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->factory = $this->createFixtureFactory();
    }

    public function testADraftAloneDoesNotSetTheRestockDate(): void
    {
        [$item] = $this->saleElements($this->factory);
        $this->preorderable($item, '2027-03-01');
        $service = $this->getService(SupplierOrderService::class);
        $draft = $service->createDraft($this->supplier(['leadTimeDays' => 5])->getId());
        $service->addLine($draft->getId(), $item->getId(), 6.0, 'en_US');

        $this->getService(RestockDateUpdater::class)->refresh([$item->getId()]);

        self::assertSame('2027-03-01', $this->restockDateOf($item), 'the entered date stays');
    }

    public function testTheDateRestsOnThePartiallyReceivedOrderThatStillExpectsTheItem(): void
    {
        [$item] = $this->saleElements($this->factory);
        $this->preorderable($item, '2027-03-01');
        $service = $this->getService(SupplierOrderService::class);
        $receiver = $this->getService(SupplierOrderReceiver::class);

        $complete = $service->createDraft($this->supplier(['leadTimeDays' => 1])->getId());
        $service->addLine($complete->getId(), $item->getId(), 3.0, 'en_US');
        $service->markSent($complete->getId(), new \DateTimeImmutable('today'));
        $receiver->receiveAll($complete->getId(), null);

        $partial = $service->createDraft($this->supplier(['leadTimeDays' => 20])->getId());
        $service->addLine($partial->getId(), $item->getId(), 10.0, 'en_US');
        $service->markSent($partial->getId(), new \DateTimeImmutable('today'));
        $line = SupplierOrderLineQuery::create()->filterBySupplierOrderId($partial->getId())->findOne();
        $receiver->receive($partial->getId(), [$line?->getId() => 6.0], null);

        $this->getService(RestockDateUpdater::class)->refresh([$item->getId()]);

        $expectedOn = $this->freshLine($line?->getId() ?? 0)->getExpectedOn('Y-m-d');
        self::assertNotNull($expectedOn);
        self::assertSame($expectedOn, $this->restockDateOf($item));
    }
}
