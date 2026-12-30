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

namespace Thelia\Action;

use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Exception\PropelException;
use Propel\Runtime\Propel;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Thelia\Core\Event\Product\ProductCloneEvent;
use Thelia\Core\Event\Product\ProductCombinationGenerationEvent;
use Thelia\Core\Event\ProductSaleElement\ProductSaleElementCreateEvent;
use Thelia\Core\Event\ProductSaleElement\ProductSaleElementDeleteEvent;
use Thelia\Core\Event\ProductSaleElement\ProductSaleElementToggleVisibilityEvent;
use Thelia\Core\Event\ProductSaleElement\ProductSaleElementUpdateEvent;
use Thelia\Core\Event\ProductSaleElement\StockLevelChange;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Core\Event\UpdatePositionEvent;
use Thelia\Core\Template\Loop\ProductSaleElementsDocument;
use Thelia\Core\Template\Loop\ProductSaleElementsImage;
use Thelia\Core\Translation\Translator;
use Thelia\Domain\Catalog\Bundle\Exception\BundleDefinitionException;
use Thelia\Domain\Catalog\Product\Identifier\Gtin;
use Thelia\Domain\Catalog\Product\Identifier\InvalidGtinException;
use Thelia\Domain\Catalog\Product\Identifier\InvalidMpnException;
use Thelia\Domain\Catalog\Quantity\InvalidQuantityRuleException;
use Thelia\Domain\Catalog\Quantity\QuantityPolicy;
use Thelia\Domain\Catalog\Quantity\QuantityRefusedException;
use Thelia\Domain\Catalog\Quantity\QuantityRule;
use Thelia\Domain\Catalog\Quantity\QuantityScale;
use Thelia\Domain\Catalog\Stock\OutOfStockPolicy;
use Thelia\Domain\Catalog\Stock\StockLevelAnnouncer;
use Thelia\Domain\Purchasing\Exception\NoSupplierToOrderFromException;
use Thelia\Domain\Purchasing\Supplier\OrderingSupplierResolver;
use Thelia\Domain\Purchasing\SupplierOrder\RestockDateUpdater;
use Thelia\Log\Tlog;
use Thelia\Model\AttributeAvQuery;
use Thelia\Model\AttributeCombination;
use Thelia\Model\AttributeCombinationQuery;
use Thelia\Model\Map\AttributeCombinationTableMap;
use Thelia\Model\Map\ProductSaleElementsTableMap;
use Thelia\Model\ProductDocumentQuery;
use Thelia\Model\ProductImageQuery;
use Thelia\Model\ProductPrice;
use Thelia\Model\ProductPriceQuery;
use Thelia\Model\ProductSaleElements;
use Thelia\Model\ProductSaleElementsProductDocument;
use Thelia\Model\ProductSaleElementsProductDocumentQuery;
use Thelia\Model\ProductSaleElementsProductImage;
use Thelia\Model\ProductSaleElementsProductImageQuery;
use Thelia\Model\ProductSaleElementsProductVideo;
use Thelia\Model\ProductSaleElementsProductVideoQuery;
use Thelia\Model\ProductSaleElementsQuery;
use Thelia\Model\ProductSaleElementsSupplier;
use Thelia\Model\ProductSaleElementsSupplierQuery;

class ProductSaleElement extends BaseAction implements EventSubscriberInterface
{
    public function __construct(
        protected EventDispatcherInterface $eventDispatcher,
        protected ?StockLevelAnnouncer $stockLevelAnnouncer = null,
        protected ?RestockDateUpdater $restockDateUpdater = null,
    ) {
    }

    /**
     * Create a new product sale element, with or without combination.
     *
     * @throws \Exception
     */
    public function create(ProductSaleElementCreateEvent $event): void
    {
        $con = Propel::getWriteConnection(ProductSaleElementsTableMap::DATABASE_NAME);

        $con->beginTransaction();

        try {
            // Check if we have a PSE without combination, this is the "default" PSE. Attach the combination to this PSE
            $salesElement = ProductSaleElementsQuery::create()
                ->filterByProductId($event->getProduct()->getId())
                ->joinAttributeCombination(null, Criteria::LEFT_JOIN)
                ->add(AttributeCombinationTableMap::COL_PRODUCT_SALE_ELEMENTS_ID, null, Criteria::ISNULL)
                ->findOne($con);

            if (null === $salesElement) {
                // A bundle has a single sale element: no other can be created for it.
                if (1 === (int) $event->getProduct()->getIsBundle()
                    && ProductSaleElementsQuery::create()->filterByProductId($event->getProduct()->getId())->exists($con)) {
                    throw BundleDefinitionException::bundleHasOneSaleElement((int) $event->getProduct()->getId());
                }

                // Create a new default product sale element
                $salesElement = $event->getProduct()->createProductSaleElement($con, 0, 0, 0, $event->getCurrencyId(), false);
            } else {
                // This (new) one is the default
                $salesElement->setIsDefault(1)->save($con);
            }

            // Attach combination, if defined.
            $combinationAttributes = $event->getAttributeAvList();

            if (\count($combinationAttributes) > 0) {
                foreach ($combinationAttributes as $attributeAvId) {
                    $attributeAv = AttributeAvQuery::create()->findPk($attributeAvId);

                    if (null !== $attributeAv) {
                        $attributeCombination = new AttributeCombination();

                        $attributeCombination
                            ->setAttributeAvId((int) $attributeAvId)
                            ->setAttribute($attributeAv->getAttribute())
                            ->setProductSaleElements($salesElement)
                            ->save($con);
                    }
                }
            }

            if ($this->applyStockSettings($salesElement, $event)) {
                $salesElement->save($con);
            }

            $event->setProductSaleElement($salesElement);

            // Store all the stuff !
            $con->commit();
        } catch (\Throwable $exception) {
            $con->rollback();

            throw $exception;
        }
    }

    /**
     * Writes the stock settings the event carries and leaves the others alone.
     *
     * @return bool whether a setting was written
     */
    private function applyStockSettings(ProductSaleElements $salesElement, ProductSaleElementCreateEvent|ProductSaleElementUpdateEvent $event): bool
    {
        $written = false;

        if ($event->hasOutOfStockPolicy()) {
            $policy = OutOfStockPolicy::fromStored($event->getOutOfStockPolicy());
            self::refuseOrderingWithoutSupplier($salesElement, $policy);
            $salesElement->setOutOfStockPolicy($policy->value);
            $written = true;
        }

        if ($event->hasPreorderLimit()) {
            self::refuseANegative('preorder limit', $event->getPreorderLimit());
            $salesElement->setPreorderLimit($event->getPreorderLimit());
            $written = true;
        }

        if ($event->hasRestockDate()) {
            $salesElement->setRestockDate($event->getRestockDate());
            $written = true;
        }

        if ($event->hasLowStockThreshold()) {
            self::refuseANegative('low stock threshold', $event->getLowStockThreshold());
            $salesElement->setLowStockThreshold($event->getLowStockThreshold());
            $written = true;
        }

        if ($event->hasPurchasePrice()) {
            self::refuseANegative('purchase price', $event->getPurchasePrice());
            $salesElement->setPurchasePrice(null === $event->getPurchasePrice() ? null : (string) $event->getPurchasePrice());
            $written = true;
        }

        return $written;
    }

    /**
     * A sale element ordered from its supplier at each sale needs a supplier to order from: active,
     * and not set aside as no longer ordered from. A
     * sale element that already has this mode keeps it: nothing is changed behind the merchant.
     */
    private static function refuseOrderingWithoutSupplier(ProductSaleElements $salesElement, OutOfStockPolicy $policy): void
    {
        if (OutOfStockPolicy::OrderFromSupplier !== $policy || OutOfStockPolicy::OrderFromSupplier->value === $salesElement->getOutOfStockPolicy()) {
            return;
        }

        $id = $salesElement->isNew() ? null : (int) $salesElement->getId();

        if (null === $id || null === (new OrderingSupplierResolver())->forSaleElement($id)) {
            throw NoSupplierToOrderFromException::forSaleElement($id);
        }
    }

    /**
     * A count of units below zero, or a level of stock, is never negative: a negative preorder limit
     * would sell less than the stock itself.
     *
     * @throws \InvalidArgumentException
     */
    private static function refuseANegative(string $setting, ?float $value): void
    {
        if (null !== $value && $value < 0) {
            throw new \InvalidArgumentException(\sprintf('The %s of a sale element cannot be negative, %s given.', $setting, $value));
        }
    }

    /**
     * Update an existing product sale element.
     *
     * @throws \Exception
     */
    public function update(ProductSaleElementUpdateEvent $event): void
    {
        $salesElement = ProductSaleElementsQuery::create()->findPk($event->getProductSaleElementId());

        // The stock holds the decimals the combination is sold with, those this very
        // write gives it if it gives any; judged before anything is written. The back
        // office posts the stock it shows with every write: a stock left as it is stored
        // is not judged, or a combination holding 37.75 could never be sold by the piece.
        if (null === $salesElement || !QuantityScale::isTheSameQuantity($event->getQuantity(), $salesElement->getQuantity() ?? 0.0)) {
            self::assertTheStockFits(
                $event->getQuantity(),
                $event->getQuantityRule() ?? (null === $salesElement ? new QuantityRule() : self::quantityRuleOf($salesElement)),
            );
        }

        $con = Propel::getWriteConnection(ProductSaleElementsTableMap::DATABASE_NAME);

        $con->beginTransaction();

        // The stock before the edit, for the event sent once it is committed. A sale element
        // created by this very call had no level before.
        $previousQuantity = null === $salesElement ? null : (float) $salesElement->getQuantity();

        try {
            // Update the product's tax rule
            $event->getProduct()->setTaxRuleId((int) $event->getTaxRuleId())->save($con);

            // If product sale element is not defined, create it.
            if (null === $salesElement) {
                $salesElement = new ProductSaleElements();

                $salesElement->setProduct($event->getProduct());
            }

            $defaultStatus = $event->getIsDefault();

            // If this PSE will become the default one, be sure to have *only one* default for this product
            if ($defaultStatus) {
                ProductSaleElementsQuery::create()
                    ->filterByProduct($event->getProduct())
                    ->filterByIsDefault(true)
                    ->filterById($event->getProductSaleElementId(), Criteria::NOT_EQUAL)
                    ->update(['IsDefault' => false], $con);
            } elseif ($salesElement->getIsDefault() && 0 === ProductSaleElementsQuery::create()
                    ->filterByProduct($event->getProduct())
                    ->filterByIsDefault(true)
                    ->filterById($salesElement->getId(), Criteria::NOT_EQUAL)
                    ->count()) {
                // We will not allow the default PSE to become non default if no other default PSE exists for this product.
                // Prevent setting the only default PSE to non-default
                $defaultStatus = true;
            }

            $wasOnSale = (bool) $salesElement->getPromo();

            // Update sale element
            $salesElement
                ->setRef($event->getReference())
                ->setQuantity($event->getQuantity())
                ->setPromo($event->getOnsale())
                ->setNewness($event->getIsnew())
                ->setWeight($event->getWeight())
                ->setIsDefault($defaultStatus)
                ->setEanCode($event->getEanCode());

            if (null !== $event->getMpn()) {
                $salesElement->setMpn($event->getMpn());
            }

            if (null !== $event->getManufacturerBrandId()) {
                $salesElement->setManufacturerBrandId(0 === $event->getManufacturerBrandId() ? null : $event->getManufacturerBrandId());
            }

            $this->applyStockSettings($salesElement, $event);
            $event->getQuantityRule()?->applyTo($salesElement);

            $salesElement->save();

            // The date entered is kept apart by the model; the one shown is the nearest a sent
            // supplier order expects, when there is one, and the policy decides whether to show one.
            if ($event->hasRestockDate() || $event->hasOutOfStockPolicy()) {
                $this->restockDateUpdater?->refresh([(int) $salesElement->getId()], $con);
            }

            // Update/create price for current currency
            $productPrice = ProductPriceQuery::create()
                ->filterByCurrencyId($event->getCurrencyId())
                ->filterByProductSaleElementsId($salesElement->getId())
                ->findOne($con);

            // If price is not defined, create it.
            if (null === $productPrice) {
                $productPrice = new ProductPrice();

                $productPrice
                    ->setProductSaleElements($salesElement)
                    ->setCurrencyId((int) $event->getCurrencyId());
            }

            // Check if we have to store the price
            $productPrice->setFromDefaultCurrency($event->getFromDefaultCurrency());

            if (0 === $event->getFromDefaultCurrency()) {
                // A sale price of 0 stands for none: the combination is then sold at its price. Only one
                // already given away, by an operation at 100 % off, stays so.
                $isGivenAway = $wasOnSale && !$productPrice->isNew() && 0.0 === (float) $productPrice->getPromoPrice();
                $salePrice = 0.0 === $event->getSalePrice() && !$isGivenAway ? $event->getPrice() : $event->getSalePrice();

                // Store the price
                $productPrice
                    ->setPromoPrice((string) $salePrice)
                    ->setPrice((string) $event->getPrice());
            } else {
                // Do not store the price.
                $productPrice
                    ->setPromoPrice('0')
                    ->setPrice('0');
            }

            $productPrice->save($con);

            if (0 === $event->getFromDefaultCurrency()) {
                $event->getProduct()->priceInTheDefaultCurrency(
                    $salesElement,
                    (int) $event->getCurrencyId(),
                    (float) $productPrice->getPrice(),
                    (float) $productPrice->getPromoPrice(),
                    $con,
                );
            }

            // Store all the stuff !
            $con->commit();
        } catch (\Throwable $exception) {
            $con->rollback();

            // The refused values stay on the instance the pool hands out, and the next
            // save of the product cascades to it: one refused row would then refuse
            // every later row of the same request. Read the stored row back. The product
            // tax rule saved above is rolled back too, while the product still reads it
            // as saved: the next row would carry the same rule and write nothing.
            if ($exception instanceof InvalidGtinException || $exception instanceof InvalidMpnException) {
                if (null !== $salesElement && !$salesElement->isNew()) {
                    $salesElement->reload();
                }

                if (!$event->getProduct()->isNew()) {
                    $event->getProduct()->reload();
                }
            }

            throw $exception;
        }

        // After the commit, never inside it: a listener meets the stock as the edit left it, and
        // the edit stands whatever the listeners do. Inside the transaction of a caller, once that
        // one is over, and never when it is rolled back.
        if (null !== $previousQuantity) {
            $changes = [new StockLevelChange((int) $salesElement->getId(), $previousQuantity, (float) $salesElement->getQuantity())];

            if (null !== $this->stockLevelAnnouncer) {
                $this->stockLevelAnnouncer->announceChanges($changes);
            } else {
                StockLevelAnnouncer::tell($this->eventDispatcher, $changes);
            }
        }
    }

    /**
     * Delete a product sale element.
     *
     * @throws \Exception
     */
    public function delete(ProductSaleElementDeleteEvent $event): void
    {
        if (null !== $pse = ProductSaleElementsQuery::create()->findPk($event->getProductSaleElementId())) {
            $product = $pse->getProduct();

            $con = Propel::getWriteConnection(ProductSaleElementsTableMap::DATABASE_NAME);

            $con->beginTransaction();

            try {
                // If we are deleting the last PSE of the product, don(t delete it, but insteaf
                // transform it into a PSE detached for any attribute combination, so that product
                // prices, weight, stock and attributes will not be lost.
                if (1 === $product->countSaleElements($con)) {
                    $pse
                        ->setIsDefault(1)
                        ->save($con);
                    // Delete the related attribute combination.
                    AttributeCombinationQuery::create()
                        ->filterByProductSaleElementsId($pse->getId())
                        ->delete($con);
                } else {
                    // Delete the PSE
                    $pse->delete($con);

                    // If we deleted the default PSE, make the last created one the default
                    if ($pse->getIsDefault()) {
                        $newDefaultPse = ProductSaleElementsQuery::create()
                            ->filterByProductId($product->getId())
                            ->filterById($pse->getId(), Criteria::NOT_EQUAL)
                            ->orderByCreatedAt(Criteria::DESC)
                            ->findOne($con);

                        if (null !== $newDefaultPse) {
                            $newDefaultPse->setIsDefault(1)->save($con);
                        }
                    }
                }

                // Store all the stuff !
                $con->commit();
            } catch (\Throwable $ex) {
                $con->rollback();

                throw $ex;
            }
        }
    }

    /**
     * Generate combinations. All existing combinations for the product are deleted.
     *
     * @throws \Exception
     */
    public function generateCombinations(ProductCombinationGenerationEvent $event): void
    {
        $con = Propel::getWriteConnection(ProductSaleElementsTableMap::DATABASE_NAME);

        $con->beginTransaction();

        try {
            if (1 === (int) $event->getProduct()->getIsBundle() && \count($event->getCombinations()) > 1) {
                throw BundleDefinitionException::bundleHasOneSaleElement((int) $event->getProduct()->getId());
            }

            // Delete all product's productSaleElement
            ProductSaleElementsQuery::create()->filterByProductId($event->product->getId())->delete();

            $isDefault = true;

            // The combinations are created sold by the piece: a stock of 2.5 is refused,
            // where it was cut down to 2.
            self::assertTheStockFits($event->getQuantity(), new QuantityRule());

            // Create all combinations
            foreach ($event->getCombinations() as $combinationAttributesAvIds) {
                $product = $event->getProduct();
                if (!$product instanceof \Thelia\Model\Product) {
                    continue;
                }
                // Create the PSE
                $saleElement = $product->createProductSaleElement(
                    $con,
                    $event->getWeight(),
                    $event->getPrice(),
                    $event->getSalePrice(),
                    $event->getCurrencyId(),
                    $isDefault,
                    (bool) $event->getOnsale(),
                    (bool) $event->getIsnew(),
                    $event->getQuantity(),
                    $event->getEanCode(),
                    $event->getReference() ?? $product->getRef(),
                );

                $isDefault = false;

                $this->createCombination($con, $saleElement, $combinationAttributesAvIds);
            }

            // Store all the stuff !
            $con->commit();
        } catch (\Throwable $exception) {
            $con->rollback();

            throw $exception;
        }
    }

    /**
     * Create a combination for a given product sale element.
     *
     * @param ConnectionInterface $con                   the Propel connection
     * @param ProductSaleElements $salesElement          the product sale element
     * @param array               $combinationAttributes an array oif attributes av IDs
     *
     * @throws PropelException
     */
    protected function createCombination(ConnectionInterface $con, ProductSaleElements $salesElement, array $combinationAttributes): void
    {
        foreach ($combinationAttributes as $attributeAvId) {
            $attributeAv = AttributeAvQuery::create()->findPk($attributeAvId);

            if (null !== $attributeAv) {
                $attributeCombination = new AttributeCombination();

                $attributeCombination
                    ->setAttributeAvId((int) $attributeAvId)
                    ->setAttribute($attributeAv->getAttribute())
                    ->setProductSaleElements($salesElement)
                    ->save($con);
            }
        }
    }

    /*
     * CLONING PROCESS *
     */
    /**
     * Clone product's PSEs and associated datas.
     *
     * @throws PropelException
     */
    public function clonePSE(ProductCloneEvent $event): void
    {
        $clonedProduct = $event->getClonedProduct();

        // Get original product's PSEs
        $originalProductPSEs = ProductSaleElementsQuery::create()
            ->orderByIsDefault(Criteria::DESC)
            ->findByProductId($event->getOriginalProduct()->getId());

        /**
         * Handle PSEs.
         *
         * @var int                 $key
         * @var ProductSaleElements $originalProductPSE
         */
        foreach ($originalProductPSEs as $key => $originalProductPSE) {
            $currencyId = ProductPriceQuery::findReferencePrice((int) $originalProductPSE->getId())?->getCurrencyId();

            // The default PSE, created at the same time as the clone product, is overwritten
            $clonedProductPSEId = $this->createClonePSE($event, $originalProductPSE, $currencyId);

            // Before its sale mode: a clone ordered from its supplier at each sale needs its suppliers.
            self::cloneSupplierLinks((int) $originalProductPSE->getId(), $clonedProductPSEId);
            // The clone sells as the original does, even when its supplier was set aside since:
            // a duplication never fails on a choice the merchant made earlier.
            // A combination hidden from the shop stays hidden.
            ProductSaleElementsQuery::create()->findPk($clonedProductPSEId)?->setOutOfStockPolicy($originalProductPSE->getOutOfStockPolicy())->setVisible($originalProductPSE->getVisible())->save();

            $this->updateClonePSE($event, $clonedProductPSEId, $originalProductPSE, $key);
            self::clonePrices((int) $originalProductPSE->getId(), $clonedProductPSEId);

            // PSE associated images
            $originalProductPSEImages = ProductSaleElementsProductImageQuery::create()
                ->findByProductSaleElementsId($originalProductPSE->getId());

            if (null !== $originalProductPSEImages) {
                $this->clonePSEAssociatedFiles($clonedProduct->getId(), $clonedProductPSEId, $originalProductPSEImages, $type = 'image');
            }

            // PSE associated documents
            $originalProductPSEDocuments = ProductSaleElementsProductDocumentQuery::create()
                ->findByProductSaleElementsId($originalProductPSE->getId());

            if (null !== $originalProductPSEDocuments) {
                $this->clonePSEAssociatedFiles($clonedProduct->getId(), $clonedProductPSEId, $originalProductPSEDocuments, $type = 'document');
            }

            $this->cloneVirtualDocumentAssociation($event, $originalProductPSE, $clonedProductPSEId);

            $this->cloneVideoAssociations($event, $originalProductPSE, $clonedProductPSEId);
        }
    }

    /**
     * Binds the cloned sale element to the copies of the videos its source was
     * bound to. The copies are the clone's own, read from the event: a video left
     * behind by the cloning of the files is left out of the binding too.
     */
    private function cloneVideoAssociations(ProductCloneEvent $event, ProductSaleElements $originalPse, int $clonedPseId): void
    {
        $links = ProductSaleElementsProductVideoQuery::create()->findByProductSaleElementsId($originalPse->getId());

        foreach ($links as $link) {
            $clonedVideoId = $event->getClonedVideoId((int) $link->getProductVideoId());

            if (null === $clonedVideoId) {
                continue;
            }

            (new ProductSaleElementsProductVideo())
                ->setProductSaleElementsId($clonedPseId)
                ->setProductVideoId($clonedVideoId)
                ->save();
        }
    }

    /**
     * Point the cloned sale element at the clone's own copy of the document a virtual
     * product is downloaded from. The association is copied whenever the source has one,
     * whether or not the product is currently flagged as virtual.
     */
    private function cloneVirtualDocumentAssociation(ProductCloneEvent $event, ProductSaleElements $originalPse, int $clonedPseId): void
    {
        $originalDocument = $originalPse->getVirtualDocument();

        if (null === $originalDocument) {
            return;
        }

        $clonedDocumentId = $event->getClonedDocumentId($originalDocument->getId());

        if (null === $clonedDocumentId) {
            // The source document was not copied — its file is missing from the disk, or it
            // belongs to another product. Reusing the source id would make the clone depend
            // on a file deleted along with the original product, so the clone is left without
            // a virtual document and the merchant has to pick one.
            Tlog::getInstance()->addWarning(
                \sprintf(
                    'Product clone %s: sale element %d has no virtual document, the document %d of the source product was not copied.',
                    $event->getClonedProduct()->getRef(),
                    $clonedPseId,
                    $originalDocument->getId()
                )
            );

            return;
        }

        $clonedPse = ProductSaleElementsQuery::create()->findPk($clonedPseId);

        $clonedPse?->setVirtualDocument($clonedDocumentId);
    }

    /**
     * @throws PropelException
     */
    public function createClonePSE(ProductCloneEvent $event, ProductSaleElements $originalProductPSE, $currencyId): int
    {
        $attributeCombinationList = AttributeCombinationQuery::create()
            ->filterByProductSaleElementsId($originalProductPSE->getId())
            ->select(['ATTRIBUTE_AV_ID'])
            ->find();

        $clonedProductCreatePSEEvent = new ProductSaleElementCreateEvent($event->getClonedProduct(), $attributeCombinationList, $currencyId);
        $this->eventDispatcher->dispatch($clonedProductCreatePSEEvent, TheliaEvents::PRODUCT_ADD_PRODUCT_SALE_ELEMENT);

        return $clonedProductCreatePSEEvent->getProductSaleElement()->getId();
    }

    /**
     * A code stored before the GTIN check existed may not pass it, and the clone is a new
     * row, so it would be checked: the clone starts without it rather than refusing the
     * whole copy. The original keeps its code untouched.
     */
    private function cloneableGtin(?string $code): string
    {
        $typedCode = (string) $code;

        return null === Gtin::violationOfTypedCode($typedCode) ? Gtin::normalize($typedCode) : '';
    }

    /**
     * Without rules to read (written around their validation), the stock is not judged.
     *
     * @throws QuantityRefusedException when the stock carries more decimals than the combination sells with
     */
    private static function assertTheStockFits(float $stock, ?QuantityRule $rule): void
    {
        if (null !== $rule) {
            (new QuantityPolicy())->assertStockFits($stock, $rule);
        }
    }

    /**
     * The rules of a stored combination, or none when they were written around their
     * validation: the write then leaves them as they are.
     */
    private static function quantityRuleOf(ProductSaleElements $productSaleElements): ?QuantityRule
    {
        try {
            return QuantityRule::fromProductSaleElements($productSaleElements);
        } catch (InvalidQuantityRuleException) {
            return null;
        }
    }

    /**
     * The clone is bought as the original is: the same suppliers, with their reference, price,
     * pack, minimum, lead time, rank and the suppliers no longer ordered from.
     */
    private static function cloneSupplierLinks(int $originalProductSaleElementsId, int $clonedProductSaleElementsId): void
    {
        $links = ProductSaleElementsSupplierQuery::create()
            ->filterByProductSaleElementsId($originalProductSaleElementsId)
            ->orderById()
            ->find();

        foreach ($links as $link) {
            (new ProductSaleElementsSupplier())
                ->setProductSaleElementsId($clonedProductSaleElementsId)
                ->setSupplierId((int) $link->getSupplierId())
                ->setSupplierRef($link->getSupplierRef())
                ->setPrice($link->getPrice())
                ->setPackQuantity($link->getPackQuantity())
                ->setMinimumQuantity($link->getMinimumQuantity())
                ->setLeadTimeDays($link->getLeadTimeDays())
                ->setIsMain((int) $link->getIsMain())
                ->setDoNotReorder((int) $link->getDoNotReorder())
                ->setPosition((int) $link->getPosition())
                ->save();
        }
    }

    /**
     * The clone sells in every currency at what the original sells at: a price typed in a
     * currency stays typed, one that follows the exchange rate keeps following it.
     */
    private static function clonePrices(int $originalProductSaleElementsId, int $clonedProductSaleElementsId): void
    {
        foreach (ProductPriceQuery::create()->filterByProductSaleElementsId($originalProductSaleElementsId)->find() as $price) {
            $copy = ProductPriceQuery::create()
                ->filterByProductSaleElementsId($clonedProductSaleElementsId)
                ->filterByCurrencyId($price->getCurrencyId())
                ->findOne()
                ?? (new ProductPrice())
                    ->setProductSaleElementsId($clonedProductSaleElementsId)
                    ->setCurrencyId($price->getCurrencyId());

            $copy
                ->setPrice($price->getPrice())
                ->setPromoPrice($price->getPromoPrice())
                ->setFromDefaultCurrency($price->getFromDefaultCurrency())
                ->save();

            // A new price reads a promo price of 0 as a missing one: the clone of an offered combination is offered too.
            $copy->setPromoPrice($price->getPromoPrice())->save();
        }
    }

    public function updateClonePSE(ProductCloneEvent $event, $clonedProductPSEId, ProductSaleElements $originalProductPSE, $key): void
    {
        $originalProductPSEPrice = ProductPriceQuery::findReferencePrice((int) $originalProductPSE->getId());

        if (null === $originalProductPSEPrice) {
            return;
        }

        $clonedProductUpdatePSEEvent = new ProductSaleElementUpdateEvent($event->getClonedProduct(), $clonedProductPSEId);
        $clonedProductUpdatePSEEvent
            ->setReference($event->getClonedProduct()->getRef().'-'.($key + 1))
            // promo, newness and is_default are nullable columns defaulting to 0, so rows
            // written outside the back office (imports, migrations) can hold NULL where the
            // event expects a scalar.
            ->setIsdefault((bool) $originalProductPSE->getIsDefault())
            ->setFromDefaultCurrency(0)
            ->setWeight($originalProductPSE->getWeight() ?? 0.0)
            // A stock below zero is what the original owes its buyers, not the clone's: a clone
            // ordered from its supplier at each sale would order it at its first sale.
            ->setQuantity(max(0.0, (float) ($originalProductPSE->getQuantity() ?? 0.0)))
            ->setOnsale($originalProductPSE->getPromo() ?? 0)
            ->setIsnew($originalProductPSE->getNewness() ?? 0)
            ->setEanCode($this->cloneableGtin($originalProductPSE->getEanCode()))
            ->setMpn($originalProductPSE->getMpn() ?? '')
            ->setManufacturerBrandId($originalProductPSE->getManufacturerBrandId() ?? 0)
            ->setOutOfStockPolicy($originalProductPSE->getOutOfStockPolicy())
            ->setPreorderLimit($originalProductPSE->getPreorderLimit())
            // The date the merchant entered: the one the supplier orders of the original set is not the clone's.
            ->setRestockDate($originalProductPSE->getEnteredRestockDate())
            ->setLowStockThreshold($originalProductPSE->getLowStockThreshold())
            // Bought as the original is; an unknown cost stays unknown, not zero.
            ->setPurchasePrice(null === $originalProductPSE->getPurchasePrice() ? null : (float) $originalProductPSE->getPurchasePrice())
            // The clone is sold as the original is, and keeps a stock with its decimals.
            ->setQuantityRule(self::quantityRuleOf($originalProductPSE))
            ->setTaxRuleId((int) $event->getOriginalProduct()->getTaxRuleId())
            ->setPrice((float) $originalProductPSEPrice->getPrice())
            ->setSalePrice((float) $originalProductPSEPrice->getPromoPrice())
            ->setCurrencyId((int) $originalProductPSEPrice->getCurrencyId());

        $this->eventDispatcher->dispatch($clonedProductUpdatePSEEvent, TheliaEvents::PRODUCT_UPDATE_PRODUCT_SALE_ELEMENT);
    }

    /**
     * @throws PropelException
     */
    public function clonePSEAssociatedFiles($clonedProductId, $clonedProductPSEId, $originalProductPSEFiles, $type): void
    {
        /** @var ProductSaleElementsDocument|ProductSaleElementsImage $originalProductPSEFile */
        foreach ($originalProductPSEFiles as $originalProductPSEFile) {
            $originalProductFilePositionQuery = [];
            $originalProductPSEFileId = null;

            if (!\in_array($type, ['image', 'document'], true)) {
                throw new \Exception(Translator::getInstance()->trans('Cloning files of type %type is not allowed.', ['%type' => $type], 'core'));
            }

            // Get file's original position
            switch ($type) {
                case 'image':
                    $originalProductFilePositionQuery = ProductImageQuery::create();
                    $originalProductPSEFileId = $originalProductPSEFile->getProductImageId();
                    break;
                case 'document':
                    $originalProductFilePositionQuery = ProductDocumentQuery::create();
                    $originalProductPSEFileId = $originalProductPSEFile->getProductDocumentId();
                    break;
            }

            $originalProductFilePosition = $originalProductFilePositionQuery
                ->select(['POSITION'])
                ->findPk($originalProductPSEFileId);

            $clonedProductFileIdToLinkToPSEQuery = '';

            // Get cloned file ID to link to the cloned PSE
            switch ($type) {
                case 'image':
                    $clonedProductFileIdToLinkToPSEQuery = ProductImageQuery::create();
                    break;
                case 'document':
                    $clonedProductFileIdToLinkToPSEQuery = ProductDocumentQuery::create();
                    break;
            }

            $clonedProductFileIdToLinkToPSE = $clonedProductFileIdToLinkToPSEQuery
                ->filterByProductId($clonedProductId)
                ->filterByPosition($originalProductFilePosition)
                ->select(['ID'])
                ->findOne();

            $assoc = null;

            // Save association
            switch ($type) {
                case 'image':
                    $assoc = new ProductSaleElementsProductImage();
                    $assoc->setProductImageId((int) $clonedProductFileIdToLinkToPSE);
                    break;
                case 'document':
                    $assoc = new ProductSaleElementsProductDocument();
                    $assoc->setProductDocumentId((int) $clonedProductFileIdToLinkToPSE);
                    break;
            }

            $assoc
                ->setProductSaleElementsId($clonedProductPSEId)
                ->save();
        }
    }

    /*
     * END CLONING *
     */

    /**
     * @throws PropelException
     */
    public function toggle(ProductSaleElementToggleVisibilityEvent $event): void
    {
        $pseId = $event->getProductSaleElementId();
        if (!$pse = ProductSaleElementsQuery::create()->findPk($pseId)) {
            throw new \Exception(Translator::getInstance()->trans('Product sale element not found'));
        }

        $pse->setVisible($pse->getVisible() ? 0 : 1)->save();
    }

    public function updatePosition(UpdatePositionEvent $event, $eventName, EventDispatcherInterface $dispatcher): void
    {
        $this->genericUpdatePosition(ProductSaleElementsQuery::create(), $event, $dispatcher);
    }

    public static function getSubscribedEvents(): array
    {
        return [
            TheliaEvents::PRODUCT_ADD_PRODUCT_SALE_ELEMENT => ['create', 128],
            TheliaEvents::PRODUCT_UPDATE_PRODUCT_SALE_ELEMENT => ['update', 128],
            TheliaEvents::PRODUCT_DELETE_PRODUCT_SALE_ELEMENT => ['delete', 128],
            TheliaEvents::PRODUCT_PRODUCT_SALE_ELEMENT_TOGGLE_VISIBILITY => ['toggle', 128],
            TheliaEvents::PRODUCT_PRODUCT_SALE_ELEMENT_UPDATE_POSITION => ['updatePosition', 128],
            TheliaEvents::PRODUCT_COMBINATION_GENERATION => ['generateCombinations', 128],
            TheliaEvents::PSE_CLONE => ['clonePSE', 128],
        ];
    }
}
