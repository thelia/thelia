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

namespace Thelia\Tests\Integration\Domain\Purchasing;

use Thelia\Domain\Catalog\Stock\OutOfStockPolicy;
use Thelia\Model\ProductSaleElements;
use Thelia\Model\ProductSaleElementsQuery;
use Thelia\Model\SupplierOrder;
use Thelia\Model\SupplierOrderLine;
use Thelia\Model\SupplierOrderLineQuery;
use Thelia\Model\SupplierOrderQuery;

/**
 * Reads the supplier orders back from the database and sets the sale elements up for them.
 */
trait SupplierOrderFixtures
{
    private function preorderable(ProductSaleElements $saleElements, ?string $enteredRestockDate, float $quantity = 0.0): ProductSaleElements
    {
        $saleElements
            ->setOutOfStockPolicy(OutOfStockPolicy::Limited->value)
            ->setPreorderLimit(100.0)
            ->setQuantity($quantity)
            ->setRestockDate($enteredRestockDate)
            ->save($this->getPropelConnection());

        return $saleElements;
    }

    private function freshOrder(SupplierOrder|int $order): SupplierOrder
    {
        $id = $order instanceof SupplierOrder ? (int) $order->getId() : $order;

        return SupplierOrderQuery::create()->findPk($id) ?? self::fail('The supplier order is gone.');
    }

    private function freshLine(SupplierOrderLine|int $line): SupplierOrderLine
    {
        $id = $line instanceof SupplierOrderLine ? (int) $line->getId() : $line;

        return SupplierOrderLineQuery::create()->findPk($id) ?? self::fail('The supplier order line is gone.');
    }

    private function freshSaleElements(ProductSaleElements $saleElements): ProductSaleElements
    {
        return ProductSaleElementsQuery::create()->findPk($saleElements->getId()) ?? self::fail('The sale element is gone.');
    }

    private function restockDateOf(ProductSaleElements $saleElements): ?string
    {
        $date = $this->freshSaleElements($saleElements)->getRestockDate();

        return $date instanceof \DateTimeInterface ? $date->format('Y-m-d') : null;
    }

    private function enteredRestockDateOf(ProductSaleElements $saleElements): ?string
    {
        $date = $this->freshSaleElements($saleElements)->getEnteredRestockDate();

        return $date instanceof \DateTimeInterface ? $date->format('Y-m-d') : null;
    }

    private function stockOf(ProductSaleElements $saleElements): float
    {
        return (float) $this->freshSaleElements($saleElements)->getQuantity();
    }
}
