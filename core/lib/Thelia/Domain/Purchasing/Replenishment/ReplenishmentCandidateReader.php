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

namespace Thelia\Domain\Purchasing\Replenishment;

use Propel\Runtime\Propel;
use Thelia\Domain\Catalog\Stock\LowStockThreshold;
use Thelia\Domain\Catalog\Stock\OutOfStockPolicy;
use Thelia\Domain\Catalog\Stock\StockSettings;
use Thelia\Model\Map\ProductSaleElementsTableMap;

/**
 * The product sale elements the replenishment looks at, in one query: those of the products on
 * line, neither bundles (their stock is the one of their components) nor virtual, and not ordered
 * from the supplier at each sale (their stock below zero is expected).
 *
 * The stock read is the general stock of the sale element; the own stocks of the sale units and
 * their thresholds are not part of it.
 */
final readonly class ReplenishmentCandidateReader
{
    public function __construct(private StockSettings $stockSettings)
    {
    }

    /**
     * @param list<int>|null $productSaleElementsIds only these ones; null: all of them
     *
     * @return list<ReplenishmentCandidate> by id
     */
    public function candidates(?array $productSaleElementsIds = null): array
    {
        if ([] === $productSaleElementsIds) {
            return [];
        }

        $only = null === $productSaleElementsIds
            ? ''
            : \sprintf(' AND `pse`.`id` IN (%s)', implode(', ', array_map(intval(...), $productSaleElementsIds)));

        $connection = Propel::getServiceContainer()->getReadConnection(ProductSaleElementsTableMap::DATABASE_NAME);
        $statement = $connection->prepare(\sprintf(
            'SELECT `pse`.`id`, `pse`.`product_id`, `pse`.`ref`, `pse`.`quantity`, `pse`.`low_stock_threshold`, `pse`.`quantity_decimals`,
                EXISTS (SELECT 1 FROM `product_sale_elements_supplier` `link`
                    WHERE `link`.`product_sale_elements_id` = `pse`.`id` AND `link`.`do_not_reorder` = 1)
            FROM `product_sale_elements` `pse`
            INNER JOIN `product` ON `product`.`id` = `pse`.`product_id`
            WHERE `product`.`visible` = 1 AND `product`.`is_bundle` = 0 AND `product`.`virtual` = 0
                AND `pse`.`out_of_stock_policy` <> %d%s
            ORDER BY `pse`.`id`',
            OutOfStockPolicy::OrderFromSupplier->value,
            $only,
        ));
        $statement->execute();

        $shopThreshold = $this->stockSettings->lowStockThreshold();
        $candidates = [];

        /** @var array{0: int|string, 1: int|string, 2: string, 3: float|string, 4: float|string|null, 5: int|string|null, 6: int|string} $row */
        foreach ($statement->fetchAll(\PDO::FETCH_NUM) as $row) {
            $candidates[] = new ReplenishmentCandidate(
                (int) $row[0],
                (int) $row[1],
                (string) $row[2],
                (float) $row[3],
                LowStockThreshold::ownOf($row[4]) ?? $shopThreshold,
                1 === (int) $row[6],
                max(0, (int) $row[5]),
            );
        }

        return $candidates;
    }
}
