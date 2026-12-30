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

use Propel\Runtime\Connection\ConnectionInterface;
use Thelia\Model\Base\SaleUnitProductPrice as BaseSaleUnitProductPrice;

class SaleUnitProductPrice extends BaseSaleUnitProductPrice
{
    /**
     * A new price that names no promo price, or 0 for want of one, promotes at its price: an
     * article on sale would be sold at 0.
     */
    public function preInsert(?ConnectionInterface $con = null): bool
    {
        if (0.0 === (float) $this->getPromoPrice()) {
            $this->setPromoPrice($this->getPrice());
        }

        return parent::preInsert($con);
    }
}
