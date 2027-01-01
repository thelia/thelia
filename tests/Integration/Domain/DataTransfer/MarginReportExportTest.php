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

namespace Thelia\Tests\Integration\Domain\DataTransfer;

use PHPUnit\Framework\Attributes\DataProvider;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Core\Serializer\SerializerManager;
use Thelia\Domain\DataTransfer\Export\MailableReportInterface;
use Thelia\Domain\DataTransfer\Export\ResourceRestrictedExportInterface;
use Thelia\Domain\DataTransfer\Export\SaleUnitScopedExportInterface;
use Thelia\Domain\DataTransfer\Export\Type\MarginByProductExport;
use Thelia\Domain\DataTransfer\ExportHandler;
use Thelia\Model\ExportQuery;
use Thelia\Model\LangQuery;
use Thelia\Model\OrderStatus;
use Thelia\Test\IntegrationTestCase;
use Thelia\Tests\Support\Order\RecordsStatements;

/**
 * The margin reports sit with the sales reports: exported, mailed and scheduled like them, and
 * only by the administrators who hold the right on the purchase prices and margins.
 */
final class MarginReportExportTest extends IntegrationTestCase
{
    use RecordsStatements;

    /** @var list<string> */
    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }

        parent::tearDown();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function marginExports(): iterable
    {
        yield 'by product' => ['thelia.export.margin_by_product'];
        yield 'by category' => ['thelia.export.margin_by_category'];
        yield 'by supplier' => ['thelia.export.margin_by_supplier'];
    }

    #[DataProvider('marginExports')]
    public function testTheMarginReportIsAReportRestrictedToThePurchasePriceRight(string $ref): void
    {
        $export = ExportQuery::create()->findOneByRef($ref) ?? self::fail("The export $ref is not in the catalogue.");
        $handler = $export->getHandleClassInstance();

        self::assertSame('thelia.export.reports', $export->getExportCategory()?->getRef());
        self::assertInstanceOf(MailableReportInterface::class, $handler);
        self::assertInstanceOf(SaleUnitScopedExportInterface::class, $handler);
        self::assertInstanceOf(ResourceRestrictedExportInterface::class, $handler);
        self::assertSame(AdminResources::PURCHASE_PRICE, $handler->requiredResource());
    }

    public function testTheFileListsTheMarginAndTheRevenueWithoutCost(): void
    {
        $factory = $this->createFixtureFactory();
        $order = $factory->order(null, ['statusCode' => OrderStatus::CODE_PAID]);
        $order->setCreatedAt(new \DateTime('2001-06-15 12:00:00'))->save($this->getPropelConnection());
        $factory->orderProduct($order, ['productRef' => 'COSTED', 'title' => 'Costed', 'price' => '25.000000', 'promoPrice' => '25.000000'])
            ->setUnitCost('10.000000')->save($this->getPropelConnection());
        $factory->orderProduct($order, ['productRef' => 'UNCOSTED', 'title' => 'Uncosted', 'price' => '20.000000', 'promoPrice' => '20.000000']);

        $event = $this->getService(ExportHandler::class)->export(
            ExportQuery::create()->findOneByRef('thelia.export.margin_by_product') ?? self::fail('No margin export.'),
            $this->getService(SerializerManager::class)->get('thelia.csv'),
            null,
            LangQuery::create()->findOneByLocale('en_US'),
            false,
            false,
            ['start' => new \DateTime('2001-06-01 00:00:00'), 'end' => new \DateTime('2001-06-30 23:59:59')],
        );
        $this->files[] = $event->getFilePath();
        $rows = $this->csvOf($event->getFilePath());

        self::assertSame(['COSTED', 'UNCOSTED', ''], array_column($rows, 'Reference'));
        self::assertSame('15', $rows[0]['Margin']);
        self::assertSame('60', $rows[0]['Markup rate (%)']);
        self::assertSame('', $rows[1]['Margin'], 'A product without cost has no margin, not a margin of zero.');
        self::assertSame('20', $rows[1]['Revenue excl. tax without cost']);
        self::assertSame('15', $rows[2]['Margin']);
        self::assertSame('44.44', $rows[2]['Share of the revenue without cost (%)']);
    }

    public function testAFormulaInTheReferenceOrTheLabelIsNeutralizedBeforeTheSerializer(): void
    {
        // The CSV serializer neutralizes every cell itself; a serializer of a module that writes a spreadsheet may not.
        $line = (new MarginByProductExport())->beforeSerialize(['reference' => '=SUM(1+1)', 'label' => '@HYPERLINK("http://example.org")', 'quantity' => 3, 'margin' => -5.5]);

        self::assertSame("'=SUM(1+1)", $line['reference']);
        self::assertSame("'@HYPERLINK(\"http://example.org\")", $line['label']);
        self::assertSame(3, $line['quantity']);
        self::assertSame(-5.5, $line['margin'], 'A figure is not text.');
    }

    public function testTheFileAndTheSummaryOfAnEmailedReportShareOneComputation(): void
    {
        $factory = $this->createFixtureFactory();
        $order = $factory->order(null, ['statusCode' => OrderStatus::CODE_PAID]);
        $order->setCreatedAt(new \DateTime('2001-06-15 12:00:00'))->save($this->getPropelConnection());
        $factory->orderProduct($order, ['productRef' => 'ONCE', 'price' => '25.000000', 'promoPrice' => '25.000000'])->setUnitCost('10.000000')->save($this->getPropelConnection());

        $export = new MarginByProductExport();
        $export->setLang(LangQuery::create()->findOneByLocale('en_US'));
        $export->setRangeDate(['start' => new \DateTime('2001-06-01 00:00:00'), 'end' => new \DateTime('2001-06-30 23:59:59')]);

        $rows = [];
        $computing = $this->statementsDuring(static function () use ($export, &$rows): void {
            $rows = (new \ReflectionMethod($export, 'getData'))->invoke($export);
        });
        $summarizing = $this->statementsDuring(static fn (): array => $export->summarize());

        $readsTheLines = static fn (array $statements): array => array_values(array_filter($statements, static fn (string $sql): bool => str_contains($sql, 'order_product')));

        self::assertNotSame([], $readsTheLines($computing), 'the file computes the report');
        self::assertSame([], $readsTheLines($summarizing), 'the summary reads the rows of the file');
        self::assertSame('ONCE', $rows[0]['reference']);
    }

    /**
     * @return list<array<string, string>>
     */
    private function csvOf(string $file): array
    {
        $handle = fopen($file, 'r');
        $headers = fgetcsv($handle, null, ',', '"', '');
        $rows = [];

        while (false !== ($row = fgetcsv($handle, null, ',', '"', ''))) {
            $rows[] = array_combine($headers, $row);
        }

        fclose($handle);

        return $rows;
    }
}
