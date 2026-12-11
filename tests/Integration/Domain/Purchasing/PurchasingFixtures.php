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

use Thelia\Model\Currency;
use Thelia\Model\ProductSaleElements;
use Thelia\Model\ProductSaleElementsSupplier;
use Thelia\Model\Supplier;
use Thelia\Model\SupplierClosure;
use Thelia\Test\FixtureFactory;

/**
 * Suppliers, links and closures for the purchasing tests, written straight to the
 * database the way the services will.
 */
trait PurchasingFixtures
{
    /**
     * @param array<string, mixed> $values
     */
    private function supplier(array $values = []): Supplier
    {
        $supplier = new Supplier();
        $supplier
            ->setName($values['name'] ?? 'Supplier '.uniqid('', false))
            ->setActive($values['active'] ?? 1)
            ->setCurrencyId($values['currencyId'] ?? Currency::getDefaultCurrency()->getId())
            ->setLeadTimeDays($values['leadTimeDays'] ?? null)
            ->save($this->getPropelConnection());

        return $supplier;
    }

    /**
     * @param array<string, mixed> $values
     */
    private function link(Supplier $supplier, ProductSaleElements $saleElements, array $values = []): ProductSaleElementsSupplier
    {
        $link = new ProductSaleElementsSupplier();
        $link
            ->setSupplierId($supplier->getId())
            ->setProductSaleElementsId($saleElements->getId())
            ->setPrice($values['price'] ?? null)
            ->setLeadTimeDays($values['leadTimeDays'] ?? null)
            ->setIsMain($values['isMain'] ?? 0)
            ->setDoNotReorder($values['doNotReorder'] ?? 0)
            ->setPosition($values['position'] ?? 0)
            ->save($this->getPropelConnection());

        return $link;
    }

    private function closure(Supplier $supplier, string $startsOn, string $endsOn): SupplierClosure
    {
        $closure = new SupplierClosure();
        $closure
            ->setSupplierId($supplier->getId())
            ->setStartsOn($startsOn)
            ->setEndsOn($endsOn)
            ->save($this->getPropelConnection());

        return $closure;
    }

    private function saleElements(FixtureFactory $factory, int $count = 1): array
    {
        $product = $factory->product($factory->category(), $factory->taxRule(), Currency::getDefaultCurrency());
        $saleElements = [$product->getDefaultSaleElements()];

        for ($i = 1; $i < $count; ++$i) {
            $saleElements[] = $factory->productSaleElement($product);
        }

        return $saleElements;
    }
}
