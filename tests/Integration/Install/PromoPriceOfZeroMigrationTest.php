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

namespace Thelia\Tests\Integration\Install;

use Thelia\Model\Currency;
use Thelia\Test\IntegrationTestCase;

/**
 * The statements 3.5.0.sql runs on the promo prices of 0 left by a price written without one: the
 * article would be sold at 0 as soon as it is put on sale. One already on sale is left alone, an
 * operation at 100 % off stores that amount.
 */
final class PromoPriceOfZeroMigrationTest extends IntegrationTestCase
{
    public function testOnlyThePromoPricesOfZeroOfWhatIsNotOnSaleTakeThePrice(): void
    {
        $factory = $this->createFixtureFactory();
        $currency = Currency::getDefaultCurrency();
        $product = $factory->product($factory->category(), $factory->taxRule(), $currency);
        $saleUnit = $factory->saleUnit();
        $expected = $ids = [];

        foreach ([[0, '0.000000', '12.000000'], [0, '8.000000', '8.000000'], [1, '0.000000', '0.000000']] as $case => [$onSale, $stored, $after]) {
            $combination = $factory->productSaleElement($product);
            $combination->setPromo($onSale)->save();
            $ids[$case] = (int) $combination->getId();
            $factory->productPrice($combination, $currency, ['price' => '12.000000'])->setPromoPrice($stored)->save();
            $factory->saleUnitProductPrice($saleUnit, $combination, $currency, 12.0)->setPromoPrice($stored)->save();
            $expected[$case] = [$after, $after];
        }

        self::assertNotSame($expected, $this->promoPricesOf($ids));

        $this->runTheStatements();
        $this->runTheStatements();

        self::assertSame($expected, $this->promoPricesOf($ids));
    }

    private function runTheStatements(): void
    {
        $script = (string) file_get_contents(THELIA_SETUP_DIRECTORY.'update'.\DIRECTORY_SEPARATOR.'sql'.\DIRECTORY_SEPARATOR.'3.5.0.sql');
        $statements = [];

        foreach (explode(";\n", $script) as $chunk) {
            $sql = trim(preg_replace('/^\s*--.*$/m', '', $chunk) ?? '');

            if (str_contains($sql, '`promo_price` = ')) {
                $statements[] = $sql;
            }
        }

        self::assertCount(2, $statements, 'The 3.5.0 script does not write the promo prices of 0.');

        foreach ($statements as $statement) {
            $this->getPropelConnection()->exec($statement);
        }
    }

    /**
     * @param array<int, int> $productSaleElementsIds
     *
     * @return array<int, array{string, string}> the catalog promo price and the one of the sale unit
     */
    private function promoPricesOf(array $productSaleElementsIds): array
    {
        return array_map(fn (int $id): array => array_map(
            fn (string $table): string => (string) $this->getPropelConnection()->query('SELECT `promo_price` FROM `'.$table.'` WHERE `product_sale_elements_id` = '.$id)->fetchColumn(),
            ['product_price', 'sale_unit_product_price'],
        ), $productSaleElementsIds);
    }
}
