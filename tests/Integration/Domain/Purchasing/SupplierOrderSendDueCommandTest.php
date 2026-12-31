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

use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Lock\LockFactory;
use Thelia\Core\Template\TemplateHelperInterface;
use Thelia\Domain\Purchasing\Enum\SupplierOrderState;
use Thelia\Domain\Purchasing\Enum\SupplierSendingMode;
use Thelia\Domain\Purchasing\SupplierOrder\SupplierOrderService;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Map\SupplierOrderTableMap;
use Thelia\Model\SupplierOrder;
use Thelia\Model\SupplierOrderQuery;
use Thelia\Test\FixtureFactory;
use Thelia\Test\IntegrationTestCase;

/**
 * The command a crontab or the scheduler of the shop runs, not only the service behind it.
 */
final class SupplierOrderSendDueCommandTest extends IntegrationTestCase
{
    use PurchasingFixtures;

    private FixtureFactory $factory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->factory = $this->createFixtureFactory();
        ConfigQuery::write('store_name', 'Acme Shop');
        ConfigQuery::write('store_email', 'shop@acme.example');
        ConfigQuery::resetCache();
    }

    protected function tearDown(): void
    {
        ConfigQuery::resetCache();

        parent::tearDown();
    }

    public function testTheDraftWhoseHourHasComeIsSentAndTheOneOfTheManualModeStays(): void
    {
        $this->skipWithoutTheTemplates();
        $due = $this->draftOpenedTwoDaysAgo(SupplierSendingMode::Automatic);
        $manual = $this->draftOpenedTwoDaysAgo(SupplierSendingMode::Manual);

        $tester = $this->runTheCommand();

        self::assertSame(0, $tester->getStatusCode());
        self::assertStringContainsString('1 sent', $tester->getDisplay());
        self::assertSame(SupplierOrderState::Sent->value, $this->stateOf($due));
        self::assertSame(SupplierOrderState::Draft->value, $this->stateOf($manual));

        self::assertStringContainsString('0 sent', $this->runTheCommand()->getDisplay(), 'The next run, five minutes later, sends nothing twice.');
    }

    public function testARunLeavesTheDraftsToTheOneInProgress(): void
    {
        $due = $this->draftOpenedTwoDaysAgo(SupplierSendingMode::Automatic);
        $inProgress = $this->getService(LockFactory::class)->createLock('thelia.supplier_order_send_due');
        self::assertTrue($inProgress->acquire());

        try {
            $tester = $this->runTheCommand();
        } finally {
            $inProgress->release();
        }

        self::assertSame(0, $tester->getStatusCode());
        self::assertStringContainsString('another run is in progress', $tester->getDisplay());
        self::assertSame(SupplierOrderState::Draft->value, $this->stateOf($due));
    }

    private function runTheCommand(): CommandTester
    {
        $tester = new CommandTester((new Application(self::$kernel))->find('supplier-order:send-due'));
        $tester->execute([]);

        return $tester;
    }

    private function draftOpenedTwoDaysAgo(SupplierSendingMode $mode): SupplierOrder
    {
        $supplier = $this->supplier();
        $supplier->setSendingMode($mode->value)->setOrderEmail('achats@martin.example')->save();
        $saleElements = $this->saleElements($this->factory)[0];
        $this->link($supplier, $saleElements, ['isMain' => 1]);
        $draft = $this->getService(SupplierOrderService::class)->addSaleToDraft(
            (int) $supplier->getId(),
            (int) $this->factory->order()->getId(),
            static fn (): array => [(int) $saleElements->getId() => 1.0],
            'en_US',
        );
        self::assertNotNull($draft);
        $draft->setCreatedAt(new \DateTimeImmutable('-2 days'))->keepUpdateDateUnchanged()->save();

        return $draft;
    }

    private function stateOf(SupplierOrder $supplierOrder): string
    {
        SupplierOrderTableMap::clearInstancePool();

        return (string) SupplierOrderQuery::create()->findPk($supplierOrder->getId())?->getState();
    }

    private function skipWithoutTheTemplates(): void
    {
        $helper = $this->getService(TemplateHelperInterface::class);

        if (!is_file($helper->getActivePdfTemplate()->getAbsolutePath().\DIRECTORY_SEPARATOR.'supplier_order.html.twig')
            || !is_file($helper->getActiveMailTemplate()->getAbsolutePath().\DIRECTORY_SEPARATOR.'supplier_order.html.twig')) {
            self::markTestSkipped('The installed PDF and e-mail templates have no purchase order yet.');
        }
    }
}
