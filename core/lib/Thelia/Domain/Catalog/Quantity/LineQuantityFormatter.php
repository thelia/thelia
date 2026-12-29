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

use Thelia\Model\ProductSaleElements;
use Thelia\Model\ProductSaleElementsQuery;

/**
 * Writes the quantity of a line that names its sale element, a quote or an order to approve, with the
 * decimals and the unit the product is sold in. Such a line outlives its product: the quantity of one
 * that is gone is written with the decimals it has.
 */
final readonly class LineQuantityFormatter
{
    public function __construct(
        private QuantityFormatter $quantityFormatter = new QuantityFormatter(),
    ) {
    }

    public function format(float $quantity, ?ProductSaleElements $saleElements, string $locale): string
    {
        $written = rtrim(number_format($quantity, QuantityScale::MAXIMUM_DECIMALS, '.', ''), '0');
        $decimals = \strlen($written) - 1 - (int) strpos($written, '.');

        return $this->quantityFormatter->format(
            $quantity,
            // Sold with fewer decimals since the line was written: what the line holds is never rounded.
            max($decimals, (int) $saleElements?->getQuantityDecimals()),
            UnitCode::tryFrom((string) $saleElements?->getUnitCode()),
            $locale,
        );
    }

    /**
     * @param list<int|null> $ids
     *
     * @return array<int, ProductSaleElements> by id, without those that are gone
     */
    public function saleElementsOf(array $ids): array
    {
        $ids = array_values(array_filter($ids));
        $saleElements = [];

        foreach ([] === $ids ? [] : ProductSaleElementsQuery::create()->filterById($ids)->find() as $found) {
            $saleElements[(int) $found->getId()] = $found;
        }

        return $saleElements;
    }
}
