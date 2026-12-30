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

namespace Thelia\Tests\Integration\Domain\Reporting\Mailing;

use Thelia\Core\Serializer\SerializerManager;
use Thelia\Domain\Catalog\Stock\OutOfStockPolicy;
use Thelia\Domain\DataTransfer\ExportHandler;
use Thelia\Domain\Reporting\Mailing\ReportDeliveryMode;
use Thelia\Domain\Reporting\Mailing\ReportDownloadLinkGenerator;
use Thelia\Domain\Reporting\Mailing\ReportMailer;
use Thelia\Domain\Reporting\Mailing\ReportMailingAuthorGuard;
use Thelia\Domain\Reporting\Mailing\ReportMailingSettings;
use Thelia\Domain\SaleUnit\Access\AdminSaleUnitScope;
use Thelia\Model\ConfigQuery;
use Thelia\Model\OrderProduct;
use Thelia\Model\OrderStatus;
use Thelia\Test\FixtureFactory;
use Thelia\Tests\Integration\Domain\Purchasing\PurchasingFixtures;

/**
 * The overstock report scheduled by e-mail is the alert of the merchant: the list arrives with
 * the figures of the e-mail, and no cost, as no administrator stands behind a schedule.
 */
final class OverstockReportMailingTest extends ReportMailingTestCase
{
    use PurchasingFixtures;

    public function testTheScheduledReportMailsTheListWithoutTheCosts(): void
    {
        ConfigQuery::write('replenishment_forecast_days', '90');
        ConfigQuery::write('sales_forecast_mode', 'simple');
        ConfigQuery::write('overstock_coverage_days', '180');
        $factory = new FixtureFactory($this->getPropelConnection());
        [$item] = $this->saleElements($factory);
        $item->setQuantity(400.0)->setOutOfStockPolicy(OutOfStockPolicy::Refuse->value)->save($this->getPropelConnection());
        $order = $factory->order(null, ['statusCode' => OrderStatus::CODE_PAID]);
        $order->setCreatedAt(new \DateTimeImmutable('-10 days'))->save($this->getPropelConnection());
        $factory->orderProduct($order, ['productSaleElementsId' => $item->getId(), 'quantity' => 90.0, 'lineType' => OrderProduct::LINE_TYPE_PRODUCT]);
        $this->link($this->supplier(), $item, ['isMain' => 1, 'price' => '2.500000']);

        $result = (new ReportMailer(
            $this->getService(ExportHandler::class),
            $this->getService(SerializerManager::class),
            $this->mailerFactory(),
            new ReportMailingSettings(),
            $this->getService(ReportDownloadLinkGenerator::class),
            new ReportMailingAuthorGuard($this->getService(AdminSaleUnitScope::class)),
        ))->send($this->mailing(['boss@example.com'], 'thelia.export.overstock', 'en_US', 'last_7_days'), $this->yesterday());

        self::assertFalse($result->empty);
        self::assertSame(ReportDeliveryMode::Attached, $result->delivery);
        self::assertSame(['boss@example.com'], $result->delivered);
        self::assertEmailCount(1);

        $body = $this->mailerFactory()->attachedBodies[0];
        self::assertStringContainsString($item->getRef(), $body, 'the list arrives');
        self::assertStringContainsString('Surplus quantity', $body);
        self::assertStringContainsString('220', $body);
        self::assertStringNotContainsString('Unit cost', $body);
        self::assertStringNotContainsString('Value of the surplus', $body);
        self::assertStringNotContainsString('550', $body);
        self::assertFalse($this->renderedWith()[0]['has_period'], 'a report about the stock of today has no period to tell');
        self::assertSame(['Items in overstock', 'Days of coverage allowed'], array_column($this->renderedWith()[0]['summary'], 'label'));
        self::assertSame('180', $this->renderedWith()[0]['summary'][1]['value']);
    }

    public function testAReportWithADateRangeTellsItsPeriod(): void
    {
        $this->orderYesterday();

        $this->mailer()->send($this->mailing(), $this->yesterday());

        self::assertTrue($this->renderedWith()[0]['has_period']);
    }

    private function mailer(): ReportMailer
    {
        return new ReportMailer(
            $this->getService(ExportHandler::class),
            $this->getService(SerializerManager::class),
            $this->mailerFactory(),
            new ReportMailingSettings(),
            $this->getService(ReportDownloadLinkGenerator::class),
            new ReportMailingAuthorGuard($this->getService(AdminSaleUnitScope::class)),
        );
    }
}
