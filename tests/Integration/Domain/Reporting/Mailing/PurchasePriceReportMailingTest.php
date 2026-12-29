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

use PHPUnit\Framework\Attributes\DataProvider;
use Thelia\Core\Serializer\SerializerManager;
use Thelia\Domain\DataTransfer\ExportHandler;
use Thelia\Domain\Reporting\Mailing\ReportDownloadLinkGenerator;
use Thelia\Domain\Reporting\Mailing\ReportMailer;
use Thelia\Domain\Reporting\Mailing\ReportMailingAuthorGuard;
use Thelia\Domain\Reporting\Mailing\ReportMailingSettings;
use Thelia\Domain\SaleUnit\Access\AdminSaleUnitScope;
use Thelia\Log\Tlog;
use Thelia\Model\ConfigQuery;
use Thelia\Tests\Support\Log\CollectingTlogDestination;

/**
 * A report that holds costs and margins is never mailed: its recipients are not checked for the
 * right on the purchase prices, and an address outside the shop has none.
 */
final class PurchasePriceReportMailingTest extends ReportMailingTestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function reportsHoldingPurchasePrices(): iterable
    {
        yield 'margin by product' => ['thelia.export.margin_by_product'];
        yield 'margin by category' => ['thelia.export.margin_by_category'];
        yield 'margin by supplier' => ['thelia.export.margin_by_supplier'];
        yield 'supplier references' => ['thelia.export.supplier_links'];
    }

    #[DataProvider('reportsHoldingPurchasePrices')]
    public function testAReportHoldingPurchasePricesIsNotMailedAndTheRefusalIsLogged(string $exportRef): void
    {
        $this->orderYesterday();
        $mailing = $this->mailing(['outside@example.com'], $exportRef);

        ConfigQuery::initCache([Tlog::VAR_DESTINATIONS => CollectingTlogDestination::class, Tlog::VAR_LEVEL => (string) Tlog::DEFAULT_LEVEL]);
        (new \ReflectionProperty(Tlog::class, 'instance'))->setValue(null, null);
        CollectingTlogDestination::$lines = [];

        try {
            $result = $this->mailer()->send($mailing, $this->yesterday());
            $lines = CollectingTlogDestination::$lines;
        } finally {
            ConfigQuery::resetCache();
            (new \ReflectionProperty(Tlog::class, 'instance'))->setValue(null, null);
            CollectingTlogDestination::$lines = [];
        }

        self::assertSame([], $result->delivered);
        self::assertSame([], $result->failed);
        self::assertSame([], $result->rejected);
        self::assertEmailCount(0);
        self::assertCount(1, array_filter($lines, static fn (string $line): bool => str_contains($line, \sprintf('Report mailing #%d not sent', $mailing->getId())) && str_contains($line, $exportRef)), implode("\n", $lines));
        self::assertStringNotContainsString('outside@example.com', implode("\n", $lines), 'an address stays out of the logs');
    }

    public function testAReportWithoutPurchasePricesIsStillMailed(): void
    {
        $this->orderYesterday();

        $result = $this->mailer()->send($this->mailing(['one@example.com']), $this->yesterday());

        self::assertSame(['one@example.com'], $result->delivered);
        self::assertEmailCount(1);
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
