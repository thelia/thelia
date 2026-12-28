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

namespace Thelia\Domain\Catalog\Quantity;

use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\Connection\ConnectionInterface;
use Thelia\Model\ProductSaleElementsQuery;

/**
 * The decimals the combinations are sold with, for a line that froze none of its own (a line of a
 * quote or of a supplier order): one query for all of them, read as plain values.
 */
final class SaleElementsDecimals
{
    /**
     * @param list<int> $productSaleElementsIds
     *
     * @return array<int, int> by sale element id; one that no longer exists is left out
     */
    public static function of(array $productSaleElementsIds, ?ConnectionInterface $connection = null): array
    {
        if ([] === $productSaleElementsIds) {
            return [];
        }

        $rows = ProductSaleElementsQuery::create()
            ->filterById(array_values(array_unique($productSaleElementsIds)), Criteria::IN)
            ->select(['Id', 'QuantityDecimals'])
            ->find($connection);
        $decimals = [];

        foreach ($rows as $row) {
            $decimals[(int) $row['Id']] = (int) $row['QuantityDecimals'];
        }

        return $decimals;
    }
}
