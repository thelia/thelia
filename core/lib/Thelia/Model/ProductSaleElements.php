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

use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\Collection\ObjectCollection;
use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Exception\PropelException;
use Propel\Runtime\Propel;
use Thelia\Domain\Catalog\Bundle\BundleCatalogState;
use Thelia\Domain\Catalog\Bundle\Exception\BundleDefinitionException;
use Thelia\Domain\Catalog\Product\Identifier\Gtin;
use Thelia\Domain\Catalog\Product\Identifier\InvalidGtinException;
use Thelia\Domain\Catalog\Product\Identifier\InvalidMpnException;
use Thelia\Domain\Pricing\CurrencyConverter;
use Thelia\Domain\Taxation\TaxEngine\TaxCalculatorResolverTrait;
use Thelia\Model\Base\ProductSaleElements as BaseProductSaleElements;
use Thelia\Model\Map\ProductSaleElementsTableMap;
use Thelia\Model\Tools\PositionManagementTrait;
use Thelia\Model\Tools\ProductPriceTools;

class ProductSaleElements extends BaseProductSaleElements
{
    use PositionManagementTrait;
    use TaxCalculatorResolverTrait;

    /**
     * @throws PropelException
     */
    public function getPrice(string $virtualColumnName = 'price_PRICE', float $discount = 0.0): float
    {
        try {
            $amount = $this->getVirtualColumn($virtualColumnName);

            if ($discount > 0) {
                $amount *= (1 - ($discount / 100));
            }
        } catch (PropelException) {
            throw new PropelException(\sprintf('Virtual column `%s` does not exist in ProductSaleElements::getPrice', $virtualColumnName));
        }

        return (float) $amount;
    }

    /**
     * @throws PropelException
     */
    public function getPromoPrice(string $virtualColumnName = 'price_PROMO_PRICE', float $discount = 0.0): float
    {
        try {
            $amount = $this->getVirtualColumn($virtualColumnName);

            if ($discount > 0) {
                $amount *= (1 - ($discount / 100));
            }
        } catch (PropelException) {
            throw new PropelException(\sprintf('Virtual column `%s` does not exist in ProductSaleElements::getPromoPrice', $virtualColumnName));
        }

        return (float) $amount;
    }

    /**
     * @throws PropelException
     */
    public function getTaxedPrice(Country $country, string $virtualColumnName = 'price_PRICE', float $discount = 0.0, ?Currency $currency = null, ?State $state = null): float
    {
        return $this->createTaxCalculator($currency)->load($this->getProduct(), $country, $state)->getTaxedPrice($this->getPrice($virtualColumnName, $discount));
    }

    /**
     * @throws PropelException
     */
    public function getTaxedPromoPrice(Country $country, string $virtualColumnName = 'price_PROMO_PRICE', float $discount = 0.0, ?Currency $currency = null, ?State $state = null): float
    {
        return $this->createTaxCalculator($currency)->load($this->getProduct(), $country, $state)->getTaxedPrice($this->getPromoPrice($virtualColumnName, $discount));
    }

    /**
     * Get product prices for a specific currency.
     *
     * When the currency is not the default currency, the product prices for this currency is :
     * - calculated according to the product price of the default currency. It happens when no product price exists for
     *      the currency or when the `from_default_currency` flag is set to `true`
     * - set directly in the product price when `from_default_currency` is set to `false`
     *
     * @param float $discount @deprecated since 3.3, the argument only (the method is not): a percentage
     *                        taken off both prices. What a customer pays - the discount of the customer and of
     *                        the group, the price of the group, the price rules and the reserved operations - is
     *                        resolved by CustomerPriceContextInterface::resolve(); read the catalog price here
     *                        and let the context apply the rest. Kept, with its signature, for the callers
     *                        outside the core
     *
     * @throws \RuntimeException
     * @throws PropelException
     */
    public function getPricesByCurrency(Currency $currency, float $discount = 0.0): ProductPriceTools
    {
        $defaultCurrency = Currency::getDefaultCurrency();

        $productPrice = ProductPriceQuery::create()
            ->filterByProductSaleElementsId($this->getId())
            ->filterByCurrencyId($currency->getId())
            ->findOne();

        if (null === $productPrice || $productPrice->getFromDefaultCurrency()) {
            // need to calculate the prices based on the product prices for the default currency
            $productPrice = ProductPriceQuery::create()
                ->filterByProductSaleElementsId($this->getId())
                ->filterByCurrencyId($defaultCurrency->getId())
                ->findOne();

            $currencyConverter = new CurrencyConverter();
            $price = null === $productPrice ? null : $currencyConverter->fromDefaultCurrency((float) $productPrice->getPrice(), $currency);
            $promoPrice = null === $productPrice ? null : $currencyConverter->fromDefaultCurrency((float) $productPrice->getPromoPrice(), $currency);

            if (null === $price || null === $promoPrice) {
                throw new \RuntimeException('Cannot find product prices for currency id: `'.$currency->getId().'`');
            }
        } else {
            $price = $productPrice->getPrice();
            $promoPrice = $productPrice->getPromoPrice();
        }

        if ($discount > 0) {
            $price *= (1 - ($discount / 100));
            $promoPrice *= (1 - ($discount / 100));
        }

        return new ProductPriceTools((float) $price, (float) $promoPrice);
    }

    /**
     * The documents a customer buying this sale element is entitled to download.
     *
     * @return ObjectCollection<ProductDocument>
     */
    public function getVirtualDocuments(): ObjectCollection
    {
        return ProductDocumentQuery::create()
            ->useProductSaleElementsVirtualDocumentQuery()
                ->filterByProductSaleElementsId($this->getId())
                ->orderByPosition()
            ->endUse()
            ->find();
    }

    /**
     * The single document a sale element currently holds.
     */
    public function getVirtualDocument(): ?ProductDocument
    {
        return ProductDocumentQuery::create()
            ->useProductSaleElementsVirtualDocumentQuery()
                ->filterByProductSaleElementsId($this->getId())
                ->orderByPosition()
            ->endUse()
            ->findOne();
    }

    /**
     * Set the document this sale element is downloaded from, or remove the association
     * when given null.
     *
     * The table holds several rows per sale element so that offering more than one file
     * stays a matter of allowing a second row. Until that product decision is taken, a
     * sale element is downloaded from a single document, and this is where the rule is
     * enforced.
     */
    public function setVirtualDocument(?int $documentId): void
    {
        ProductSaleElementsVirtualDocumentQuery::create()
            ->filterByProductSaleElementsId($this->getId())
            ->delete();

        if (null === $documentId) {
            return;
        }

        (new ProductSaleElementsVirtualDocument())
            ->setProductSaleElementsId($this->getId())
            ->setProductDocumentId($documentId)
            ->setPosition(1)
            ->save();
    }

    protected function addCriteriaToPositionQuery($query): void
    {
        /* @var $query ProductSaleElementsQuery */
        $query->filterByProductId($this->getProductId());
    }

    /**
     * Every writer of a combination ends here — the back office, the API, the imports and
     * the modules that save the model themselves — so this is where the codes are checked.
     *
     * Only a code that changes is checked: a value stored before the check existed, valid
     * or not, does not stop an edit that leaves it alone.
     *
     * @throws InvalidGtinException
     * @throws InvalidMpnException
     */
    public function preSave(?ConnectionInterface $con = null): bool
    {
        $this->assertIdentifiersAreValid();

        // A restock date written through the model (the back office, the API, an import, a
        // clone) is one the merchant entered: it is kept apart, so that the date the supplier
        // orders set on restock_date can fall back on it. The supplier orders write restock_date
        // in SQL, never through here.
        if ($this->isColumnModified(ProductSaleElementsTableMap::COL_RESTOCK_DATE)
            && !$this->isColumnModified(ProductSaleElementsTableMap::COL_ENTERED_RESTOCK_DATE)) {
            $this->setEnteredRestockDate($this->getRestockDate());
        }

        return parent::preSave($con);
    }

    /**
     * Checks, and normalizes, the GTIN and the part number about to be saved, as
     * save() does. A caller that refuses a single row of a batch checks first: a
     * refusal thrown by save() rolls back a transaction nested in the batch's, and
     * leaves the whole batch unable to commit.
     *
     * @throws InvalidGtinException
     * @throws InvalidMpnException
     */
    public function assertIdentifiersAreValid(): void
    {
        if ($this->isColumnModified(ProductSaleElementsTableMap::COL_EAN_CODE) && null !== $this->ean_code) {
            $violation = Gtin::violationOfTypedCode($this->ean_code);

            if (null !== $violation) {
                throw new InvalidGtinException($this->ean_code, $violation, $this->getRef());
            }

            $this->ean_code = Gtin::normalize($this->ean_code);
        }

        if ($this->isColumnModified(ProductSaleElementsTableMap::COL_MPN) && null !== $this->mpn) {
            $mpn = trim($this->mpn);

            if (mb_strlen($mpn) > InvalidMpnException::MAXIMUM_LENGTH) {
                throw new InvalidMpnException($mpn, $this->getRef());
            }

            $this->mpn = '' === $mpn ? null : $mpn;
        }
    }

    /**
     * The brand that makes the combination: its own when it has one, the product's
     * otherwise, which is what most catalogues mean.
     */
    public function getEffectiveManufacturerBrandId(): ?int
    {
        return $this->getManufacturerBrandId() ?? $this->getProduct()?->getBrandId();
    }

    /**
     * The product row is locked before the sale elements of the product are looked at: two
     * writers adding a sale element to the same bundle meet on that row, and the second one
     * sees what the first committed (verrous d'abord, an index on product_id would lock a range).
     *
     * @throws BundleDefinitionException a second sale element for a bundle, whoever writes it (the API, an action, a module)
     */
    private function assertABundleKeepsOneSaleElement(?ConnectionInterface $con): void
    {
        // A shop without a bundle needs no read of the product: none can be one.
        if (null === $this->getProductId() || !(new BundleCatalogState())->hasBundles()) {
            return;
        }

        $con ??= Propel::getWriteConnection(ProductSaleElementsTableMap::DATABASE_NAME);
        $statement = $con->prepare('SELECT `is_bundle` FROM `product` WHERE `id` = :id FOR UPDATE');
        $statement->bindValue(':id', $this->getProductId(), \PDO::PARAM_INT);
        $statement->execute();
        $isBundle = $statement->fetchColumn();
        $statement->closeCursor();

        if (1 !== (int) $isBundle) {
            return;
        }

        $otherSaleElements = ProductSaleElementsQuery::create()->filterByProductId($this->getProductId());

        if (!$this->isNew()) {
            $otherSaleElements->filterById($this->getId(), Criteria::NOT_EQUAL);
        }

        if ($otherSaleElements->exists($con)) {
            throw BundleDefinitionException::bundleHasOneSaleElement((int) $this->getProductId());
        }
    }

    /**
     * @throws BundleDefinitionException a second sale element for a bundle, whoever writes it (the API, an action, a module)
     */
    public function preInsert(?ConnectionInterface $con = null): bool
    {
        $this->assertABundleKeepsOneSaleElement($con);

        $this->setPosition($this->getNextPosition());

        parent::preInsert($con);

        return true;
    }

    /**
     * @throws BundleDefinitionException a sale element moved to a bundle that already has one
     */
    public function preUpdate(?ConnectionInterface $con = null): bool
    {
        if ($this->isColumnModified(ProductSaleElementsTableMap::COL_PRODUCT_ID)) {
            $this->assertABundleKeepsOneSaleElement($con);
        }

        return parent::preUpdate($con);
    }

    public function preDelete(?ConnectionInterface $con = null): bool
    {
        parent::preDelete($con);

        $this->reorderBeforeDelete(
            [
                'id' => $this->getId(),
            ]
        );

        return true;
    }
}
