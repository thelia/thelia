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

namespace Thelia\Domain\Sale;

use Propel\Runtime\ActiveQuery\Criteria;
use Symfony\Contracts\Service\ResetInterface;
use Thelia\Model\SaleQuery;

/**
 * The "Display initial product prices" option of the running operation that covers a product.
 *
 * A public operation prices its products through their own promo price, so the price the
 * visitor pays says nothing of that option: it is read off the operation, the way the product
 * loop reads it (the running operations the visitor is part of).
 */
final class SaleInitialPriceDisplay implements ResetInterface
{
    /** Beyond it, reading every product of the operations costs more than one query per product shown. */
    private const int MAX_PRODUCTS_READ_AT_ONCE = 2000;

    /** @var array<int, array<int, bool>|null> the option by product id, for each customer; null past the limit */
    private array $optionsByCustomer = [];

    /** @var array<int, array<int, bool|null>> the options read one product at a time, for each customer */
    private array $optionsReadAlone = [];

    public function __construct(
        private readonly ReservedSaleVisibility $reservedSaleVisibility,
        private readonly CurrentCustomerProvider $currentCustomerProvider,
    ) {
    }

    /**
     * @return bool|null null when no running operation the visitor is part of covers the product
     */
    public function forProduct(int $productId): ?bool
    {
        $customerId = (int) $this->currentCustomerProvider->getCurrentCustomer()?->getId();

        // A listing asks for each of its products: the running operations are read once.
        if (!\array_key_exists($customerId, $this->optionsByCustomer)) {
            $this->optionsByCustomer[$customerId] = $this->runningOptions();
        }

        if (null !== $this->optionsByCustomer[$customerId]) {
            return $this->optionsByCustomer[$customerId][$productId] ?? null;
        }

        if (!\array_key_exists($productId, $this->optionsReadAlone[$customerId] ?? [])) {
            $this->optionsReadAlone[$customerId][$productId] = $this->runningOptions($productId)[$productId] ?? null;
        }

        return $this->optionsReadAlone[$customerId][$productId];
    }

    public function reset(): void
    {
        $this->optionsByCustomer = [];
        $this->optionsReadAlone = [];
    }

    /**
     * @return array<int, bool>|null by product id, from the first operation that covers it; null when
     *                               the operations hold too many products to be read at once
     */
    private function runningOptions(?int $productId = null): ?array
    {
        $query = SaleQuery::create()->filterByActive(true);
        $this->reservedSaleVisibility->applyToSales($query);

        $saleProducts = $query->useSaleProductQuery(null, Criteria::INNER_JOIN);

        if (null !== $productId) {
            $saleProducts->filterByProductId($productId);
        }

        $saleProducts->endUse();

        $rows = $query
            ->orderById()
            ->select(['SaleProduct.ProductId', 'DisplayInitialPrice'])
            ->limit(null === $productId ? self::MAX_PRODUCTS_READ_AT_ONCE + 1 : 1)
            ->find();

        if (\count($rows) > self::MAX_PRODUCTS_READ_AT_ONCE) {
            return null;
        }

        $options = [];

        foreach ($rows as $row) {
            $options[(int) $row['SaleProduct.ProductId']] ??= (bool) $row['DisplayInitialPrice'];
        }

        return $options;
    }
}
