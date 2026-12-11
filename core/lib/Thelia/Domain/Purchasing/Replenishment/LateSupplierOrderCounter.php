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
use Thelia\Model\SupplierOrderQuery;

/**
 * The supplier orders that should have arrived: sent, not fully received, and expected before
 * today.
 */
final readonly class LateSupplierOrderCounter
{
    public function count(\DateTimeImmutable $today): int
    {
        return SupplierOrderQuery::create()
            ->filterByState([SupplierOrderState::Sent->value, SupplierOrderState::PartiallyReceived->value], Criteria::IN)
            ->filterByExpectedOn($today->format('Y-m-d'), Criteria::LESS_THAN)
            ->count();
    }
}
