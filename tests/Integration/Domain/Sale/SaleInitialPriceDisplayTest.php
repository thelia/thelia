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

namespace Thelia\Tests\Integration\Domain\Sale;

use Propel\Runtime\Propel;
use Thelia\Domain\Sale\SaleInitialPriceDisplay;
use Thelia\Model\Product;
use Thelia\Model\Sale;
use Thelia\Test\IntegrationTestCase;
use Thelia\Tests\Support\Order\RecordsStatements;

final class SaleInitialPriceDisplayTest extends IntegrationTestCase
{
    use RecordsStatements;

    public function testAListingOfDiscountedProductsReadsTheRunningOperationsOnce(): void
    {
        $factory = $this->createFixtureFactory();
        $currency = $factory->currency();
        $category = $factory->category();
        $taxRule = $factory->taxRule();
        $products = array_map(static fn (): Product => $factory->product($category, $taxRule, $currency), range(1, 4));

        $hiding = $factory->sale(['active' => true, 'displayInitialPrice' => false]);
        $showing = $factory->sale(['active' => true, 'displayInitialPrice' => true]);
        $factory->saleProduct($hiding, $products[0]);
        $factory->saleProduct($hiding, $products[1]);
        // The first operation that covers a product says it.
        $factory->saleProduct($showing, $products[1]);
        $factory->saleProduct($showing, $products[2]);

        $display = $this->getService(SaleInitialPriceDisplay::class);
        $display->reset();
        $read = [];

        $statements = $this->statementsDuring(static function () use ($display, $products, &$read): void {
            foreach ($products as $product) {
                $read[] = $display->forProduct((int) $product->getId());
            }
        });

        self::assertSame([false, false, true, null], $read);
        self::assertCount(1, array_filter($statements, static fn (string $statement): bool => str_contains($statement, 'FROM `sale` INNER JOIN `sale_product`')), implode("\n", $statements));
    }

    public function testAnOperationOnTheWholeCatalogIsNotReadForOneProduct(): void
    {
        $factory = $this->createFixtureFactory();
        $category = $factory->category();
        $taxRule = $factory->taxRule();
        $covered = $factory->product($category, $taxRule, $factory->currency());
        $left = $factory->product($category, $taxRule, $factory->currency());
        $everything = $factory->sale(['active' => true, 'displayInitialPrice' => false]);
        $factory->saleProduct($everything, $covered);
        $this->fill($everything, 2001);

        $display = $this->getService(SaleInitialPriceDisplay::class);
        $display->reset();

        self::assertFalse($display->forProduct((int) $covered->getId()));
        self::assertCount(1, $this->statementsDuring(static fn (): ?bool => $display->forProduct((int) $left->getId())), 'the product alone is read');
        self::assertNull($display->forProduct((int) $left->getId()));
        self::assertCount(0, $this->statementsDuring(static fn (): ?bool => $display->forProduct((int) $covered->getId())), 'read once');
    }

    /**
     * Rows of products that do not exist: only how many the operation holds matters here.
     */
    private function fill(Sale $sale, int $products): void
    {
        $connection = Propel::getConnection();
        $connection->exec('SET FOREIGN_KEY_CHECKS = 0');

        try {
            $rows = array_map(static fn (int $index): string => \sprintf('(%d, %d)', $sale->getId(), 1000000 + $index), range(1, $products));
            $connection->exec('INSERT INTO `sale_product` (`sale_id`, `product_id`) VALUES '.implode(', ', $rows));
        } finally {
            $connection->exec('SET FOREIGN_KEY_CHECKS = 1');
        }
    }
}
