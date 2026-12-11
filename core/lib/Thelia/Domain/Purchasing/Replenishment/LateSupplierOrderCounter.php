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

use Propel\Runtime\ActiveQuery\Criteria;
use Thelia\Domain\Purchasing\Enum\SupplierOrderState;
use Thelia\Domain\Purchasing\SupplierOrder\ExpectedQuantityReader;
use Thelia\Model\SupplierOrderQuery;

/**
 * The supplier orders that should have arrived: sent or partially received, with at least one line
 * still expected whose date, the confirmed one else the planned one, is before today. The same
 * rule as the "late" filter of the supplier order list and of the API.
 */
final readonly class LateSupplierOrderCounter
{
    public function count(\DateTimeImmutable $today): int
    {
        return SupplierOrderQuery::create()
            ->filterByState([SupplierOrderState::Sent->value, SupplierOrderState::PartiallyReceived->value], Criteria::IN)
            ->where(\sprintf(
                'EXISTS (SELECT 1 FROM `supplier_order_line` `late_line`'
                .' WHERE `late_line`.`supplier_order_id` = `supplier_order`.`id`'
                ." AND COALESCE(`late_line`.`confirmed_on`, `late_line`.`expected_on`) < '%s'"
                .' AND COALESCE(`late_line`.`confirmed_quantity`, `late_line`.`quantity`) - `late_line`.`received_quantity` > %F)',
                $today->format('Y-m-d'),
                ExpectedQuantityReader::NOTHING,
            ))
            ->count();
    }
}
