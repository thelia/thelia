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

namespace Thelia\Tests\Integration\Domain\Pricing\PriceList\Import;

use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Thelia\Domain\Pricing\PriceList\Import\PriceListImportException;
use Thelia\Domain\Pricing\PriceList\Import\PriceListImportLineError;
use Thelia\Domain\Pricing\PriceList\Import\PriceListLineImport;
use Thelia\Model\Event\PriceListItemEvent;
use Thelia\Model\PriceList;
use Thelia\Model\PriceListItem;
use Thelia\Model\PriceListItemQuery;
use Thelia\Model\Product;
use Thelia\Model\ProductSaleElementsQuery;

final class PriceListProductLineImportTest extends PriceListImportTestCase
{
    public function testAProductLineExpandsToEverySaleElementAndUpdatesTheExistingLine(): void
    {
        $priceList = $this->priceList();
        [$product, $ids] = $this->productWithSaleElements(3);
        $this->existing($priceList, $ids[1], 10, '99.000000');

        $report = $this->service()->apply($priceList, $this->file(['product_ref;min_quantity;price;discount_percent', $product->getRef().';10;85;']));

        self::assertSame([2, 1, 0], [$report->created, $report->updated, $report->errorCount]);
        self::assertSame(3, PriceListItemQuery::create()->filterByPriceListId($priceList->getId())->count());

        foreach ($ids as $id) {
            self::assertSame('85.000000', $this->line($priceList, $id, 10)->getPrice());
        }
    }

    public function testAProductLineInPercentGivesThreePercentLines(): void
    {
        $priceList = $this->priceList();
        [$product, $ids] = $this->productWithSaleElements(3);

        $report = $this->service()->apply($priceList, $this->file(['product_ref;min_quantity;price;discount_percent', strtolower($product->getRef()).';5;;10']));

        self::assertSame([3, 0], [$report->created, $report->updated]);

        foreach ($ids as $id) {
            self::assertSame('10.000000', $this->line($priceList, $id, 5)->getDiscountPercent());
            self::assertNull($this->line($priceList, $id, 5)->getPrice());
        }
    }

    public function testThePreviewCountsTheExpansionAndWritesNothing(): void
    {
        $priceList = $this->priceList();
        [$product] = $this->productWithSaleElements(3);

        $report = $this->service()->preview($priceList, $this->file(['product_ref;price', $product->getRef().';85']));

        self::assertSame(3, $report->created);
        self::assertSame(0, PriceListItemQuery::create()->filterByPriceListId($priceList->getId())->count());
    }

    public function testAProductReferenceExcludesTheSaleElementColumns(): void
    {
        $priceList = $this->priceList();
        [$product, $ids] = $this->productWithSaleElements(2);

        $report = $this->service()->apply($priceList, $this->file([
            'product_ref;pse_id;price',
            $product->getRef().';'.$ids[0].';85',
            ';;85',
        ]));

        self::assertSame([2 => PriceListImportLineError::PRODUCT_AND_SALE_ELEMENT, 3 => PriceListImportLineError::NO_SALE_ELEMENT], $this->reasons($report));
        self::assertSame(0, $report->created);
    }

    public function testAnUnknownProductAndAProductWithoutSaleElementAreLineErrors(): void
    {
        $priceList = $this->priceList();
        [$empty] = $this->productWithSaleElements(1);
        ProductSaleElementsQuery::create()->filterByProductId($empty->getId())->delete();

        $report = $this->service()->apply($priceList, $this->file(['product_ref;price', 'NO-SUCH-PRODUCT;85', $empty->getRef().';85']));

        self::assertSame([2 => PriceListImportLineError::UNKNOWN_PRODUCT_REFERENCE, 3 => PriceListImportLineError::PRODUCT_WITHOUT_SALE_ELEMENT], $this->reasons($report));
        self::assertSame('NO-SUCH-PRODUCT', $this->detail($report, 2));
    }

    public function testTwoLinesThatTargetTheSameSaleElementAndQuantityAfterExpansionAreADuplicate(): void
    {
        $priceList = $this->priceList();
        [$product, $ids] = $this->productWithSaleElements(3);

        $report = $this->service()->apply($priceList, $this->file([
            'product_ref;pse_id;min_quantity;price',
            $product->getRef().';;10;85',
            ';'.$ids[0].';10;70',
            $product->getRef().';;10;60',
            ';'.$ids[0].';20;70',
        ]));

        self::assertSame([3 => PriceListImportLineError::DUPLICATE_IN_FILE, 4 => PriceListImportLineError::DUPLICATE_IN_FILE], $this->reasons($report));
        self::assertSame('2', $this->detail($report, 3));
        self::assertSame('2', $this->detail($report, 4));
        self::assertSame(4, $report->created);
        self::assertSame('85.000000', $this->line($priceList, $ids[0], 10)->getPrice());
    }

    public function testAProductLineIsNeverCutBetweenTwoBatches(): void
    {
        $priceList = $this->priceList();
        $single = $this->saleElement();
        [$product, $ids] = $this->productWithSaleElements(3);
        $lines = ['product_ref;pse_id;min_quantity;price'];

        for ($quantity = 1; $quantity < PriceListLineImport::BATCH_SIZE; ++$quantity) {
            $lines[] = ';'.$single->getId().';'.$quantity.';'.$quantity;
        }

        // The last line of the first batch stands for three lines to write; the next line opens the second batch.
        $lines[] = $product->getRef().';;1;50';
        $lines[] = ';'.$single->getId().';'.PriceListLineImport::BATCH_SIZE.';7';

        $dispatcher = $this->getService(EventDispatcherInterface::class);
        $refuseTheSecondBatch = static function (PriceListItemEvent $event): void {
            if (PriceListLineImport::BATCH_SIZE === $event->getModel()->getMinQuantity()) {
                throw new \RuntimeException('The database refuses the line of the second batch.');
            }
        };
        $dispatcher->addListener(PriceListItemEvent::POST_SAVE, $refuseTheSecondBatch);

        try {
            $this->service()->apply($priceList, $this->file($lines));
            self::fail('The second batch was meant to fail.');
        } catch (PriceListImportException $exception) {
            self::assertStringContainsString(\sprintf('lines %d to %d', PriceListLineImport::BATCH_SIZE + 2, PriceListLineImport::BATCH_SIZE + 2), $exception->getMessage(), 'the second batch holds the last line of the file only');
            self::assertStringContainsString('1 earlier batch(es)', $exception->getMessage());
        } finally {
            $dispatcher->removeListener(PriceListItemEvent::POST_SAVE, $refuseTheSecondBatch);
        }

        foreach ($ids as $id) {
            self::assertSame('50.000000', $this->line($priceList, $id, 1)->getPrice(), 'the three sale elements of the product line were written together');
        }
    }

    public function testTheHeaderNeedsASaleElementColumnOrProductRef(): void
    {
        $this->expectException(PriceListImportException::class);
        $this->expectExceptionMessage('The header needs pse_ref, pse_id or product_ref.');

        $this->service()->preview($this->priceList(), $this->file(['min_quantity;price', '1;5']));
    }

    /**
     * @return array{Product, list<int>}
     */
    private function productWithSaleElements(int $count): array
    {
        $factory = $this->createFixtureFactory();
        $product = $factory->product($factory->category(), $factory->taxRule(), $factory->currency());

        for ($index = 1; $index < $count; ++$index) {
            $factory->productSaleElement($product);
        }

        /** @var list<int> $ids */
        $ids = array_map(intval(...), ProductSaleElementsQuery::create()->filterByProductId($product->getId())->orderById()->select('Id')->find()->toArray());

        return [$product, $ids];
    }

    private function existing(PriceList $priceList, int $saleElementId, int $minimumQuantity, string $price): PriceListItem
    {
        return $this->item($priceList, ProductSaleElementsQuery::create()->findPk($saleElementId) ?? throw new \LogicException('Missing sale element.'), $minimumQuantity, $price);
    }

    private function line(PriceList $priceList, int $saleElementId, int $minimumQuantity): PriceListItem
    {
        return PriceListItemQuery::create()
            ->filterByPriceListId($priceList->getId())
            ->filterByProductSaleElementsId($saleElementId)
            ->filterByMinQuantity($minimumQuantity)
            ->findOne() ?? throw new \LogicException('Missing line.');
    }

    private function service(): PriceListLineImport
    {
        return $this->getService(PriceListLineImport::class);
    }
}
