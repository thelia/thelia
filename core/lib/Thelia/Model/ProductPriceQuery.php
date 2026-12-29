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

namespace Thelia\Model;

use Thelia\Model\Base\ProductPriceQuery as BaseProductPriceQuery;

/**
 * Skeleton subclass for performing query and update operations on the 'product_price' table.
 *
 * You should add additional methods to this class to meet the
 * application requirements.  This class will only be generated as
 * long as it does not already exist in the output directory.
 */
class ProductPriceQuery extends BaseProductPriceQuery
{
    /**
     * The price of a combination a single price stands for: the one in the default currency,
     * whatever the order the currencies were created in, or else any of its prices.
     */
    public static function findReferencePrice(int $productSaleElementsId): ?ProductPrice
    {
        return self::create()
            ->filterByProductSaleElementsId($productSaleElementsId)
            ->filterByCurrencyId(Currency::getDefaultCurrency()->getId())
            ->findOne()
            ?? self::create()->findOneByProductSaleElementsId($productSaleElementsId);
    }
}

// ProductPriceQuery
