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

namespace Thelia\Domain\SaleUnit\Exception;

/**
 * A sale unit that still has promotions of its own cannot be deleted: they would
 * have to become national, and apply on every other unit, or go without a word.
 * Delete them, or move them to another unit or to the national scope first.
 */
class SaleUnitHoldsPromotionsException extends \RuntimeException
{
    public function __construct(int $saleUnitId, int $promotionCount)
    {
        parent::__construct(\sprintf(
            'The sale unit %d cannot be deleted: %d promotion(s) belong to it. Delete them, or move them to another unit or to the national scope first.',
            $saleUnitId,
            $promotionCount,
        ));
    }
}
