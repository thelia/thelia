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
use Thelia\Core\Event\Sale\ProductSaleStatusUpdateEvent;
use Thelia\Core\Event\Sale\SaleActiveStatusCheckEvent;
use Thelia\Core\Event\Sale\SaleClearStatusEvent;
use Thelia\Core\Event\Sale\SaleCreateEvent;
use Thelia\Core\Event\Sale\SaleDeleteEvent;
use Thelia\Core\Event\Sale\SaleProductsQueryEvent;
use Thelia\Core\Event\Sale\SaleToggleActivityEvent;
use Thelia\Core\Event\Sale\SaleUpdateEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Domain\Sale\Exception\InvalidSaleException;
use Thelia\Domain\Sale\SaleDiscountCalculator;
use Thelia\Domain\Taxation\TaxEngine\Calculator;
use Thelia\Domain\Taxation\TaxEngine\TaxCalculatorFactoryInterface;
use Thelia\Domain\Taxation\TaxEngine\TaxCalculatorInterface;
use Thelia\Model\Country as CountryModel;
use Thelia\Model\CurrencyQuery;
use Thelia\Model\CustomerGroupQuery;
use Thelia\Model\Map\SaleTableMap;
use Thelia\Model\ProductPriceQuery;
use Thelia\Model\ProductSaleElements;
use Thelia\Model\ProductSaleElementsQuery;
use Thelia\Model\Sale as SaleModel;
use Thelia\Model\SaleCustomer;
use Thelia\Model\SaleCustomerGroup;
use Thelia\Model\SaleCustomerGroupQuery;
use Thelia\Model\SaleCustomerQuery;
use Thelia\Model\SaleOffsetCurrency;
use Thelia\Model\SaleOffsetCurrencyQuery;
use Thelia\Model\SaleProduct;
use Thelia\Model\SaleProductQuery;
use Thelia\Model\SaleQuery;

/**
 * Class Sale.
 *
 * @author  Franck Allimant <franck@cqfdev.fr>
 */
class Sale extends BaseAction implements EventSubscriberInterface
{
    public function __construct(
        private readonly TaxCalculatorFactoryInterface $taxCalculatorFactory,
        private readonly SaleDiscountCalculator $saleDiscountCalculator,
    ) {
    }

    /**
     * Update PSE for a given product.
     *
     * @param array                  $pseList              an array of priduct sale elements
     * @param bool                   $promoStatus          true if the PSEs are on sale, false otherwise
     * @param int                    $offsetType           the offset type, see SaleModel::OFFSET_* constants
     * @param TaxCalculatorInterface $taxCalculator        the tax calculator
     * @param array                  $saleOffsetByCurrency an array of price offset for each currency (currency ID => offset_amount)
     *
     * @throws PropelException
     */
    protected function updateProductSaleElementsPrices(
        array $pseList,
        bool $promoStatus,
        int $offsetType,
        TaxCalculatorInterface $taxCalculator,
        array $saleOffsetByCurrency,
        ConnectionInterface $con,
    ): void {
        $promoInt = $promoStatus ? 1 : 0;

        /** @var ProductSaleElements $pse */
        foreach ($pseList as $pse) {
            if ($pse->getPromo() !== $promoInt) {
                $pse
                    ->setPromo($promoInt)
                    ->save($con);
            }

            foreach ($saleOffsetByCurrency as $currencyId => $offset) {
                $productPrice = ProductPriceQuery::create()
                    ->filterByProductSaleElementsId($pse->getId())
                    ->filterByCurrencyId($currencyId)
                    ->findOne($con);

                if (null === $productPrice) {
                    continue;
                }

                // An operation taken off the products gives the promo price back the
                // catalog price, the value a product carries when nothing discounts it:
                // the promo price is served to every visitor, flagged or not, and an
                // operation that turns reserved must not leave its discount readable.
                if (!$promoStatus) {
                    $productPrice
                        ->setPromoPrice($productPrice->getPrice())
                        ->save($con);

                    continue;
                }

                $promoPrice = $this->saleDiscountCalculator->computeUntaxedPromoPrice(
                    (float) $productPrice->getPrice(),
                    $offsetType,
                    (float) $offset,
                    Calculator::forCurrency($taxCalculator, CurrencyQuery::create()->findPk($currencyId)),
                );

                $productPrice
                    ->setPromoPrice((string) $promoPrice)
                    ->save($con);
            }
        }
    }

    /**
     * Update the promo status of the sale's selected products and combinations.
     *
     * The selection can be narrowed by a module listening to TheliaEvents::SALE_PRODUCTS_QUERY. The promo status
     * is still reset on every product of the sale, so a product a listener excludes does not keep a promo status
     * written when it was selected, unless the listener asks to keep the promo status of the products it excludes
     * (SaleProductsQueryEvent::keepExcludedProductsPromoStatus()): only the selected products are reset then.
     *
     * @throws \RuntimeException
     * @throws \Exception
     * @throws PropelException
     */
    public function updateProductsSaleStatus(
        ProductSaleStatusUpdateEvent $event,
        ?string $eventName = null,
        ?EventDispatcherInterface $dispatcher = null,
    ): void {
        $sale = $event->getSale();

        if (null === $sale) {
            return;
        }

        // A reserved operation is not a catalog price: `product_sale_elements.promo` and
        // `product_price.promo_price` are what every visitor reads, and its discount is
        // resolved per customer instead (see Thelia\Domain\Sale\ReservedSalePriceResolver).
        //
        // The whole method is skipped, the reset of `promo` below included: that reset
        // covers every sale element of every product of the operation, so running it for
        // a reserved one would wipe the discount a public operation wrote on a product
        // both of them include.
        if ($sale->isReserved()) {
            return;
        }

        $taxCalculator = $this->taxCalculatorFactory->createTaxCalculator();

        $selectionQuery = SaleProductQuery::create()->filterBySale($sale)->orderByProductId();

        // Everything the sale selects, whatever a module keeps out of it below: the promo status of these
        // products is reset, the excluded ones included, unless the module keeps it.
        $selectedProductIds = SaleProductQuery::create()
            ->filterBySale($sale)
            ->select('ProductId')
            ->distinct()
            ->find();

        $productsQueryEvent = new SaleProductsQueryEvent($sale, $selectionQuery);
        $dispatcher?->dispatch($productsQueryEvent, TheliaEvents::SALE_PRODUCTS_QUERY);

        if ($productsQueryEvent->isExcludedProductsPromoStatusKept()) {
            $selectedProductIds = (clone $selectionQuery)
                ->clearOrderByColumns()
                ->select('ProductId')
                ->distinct()
                ->find();
        }

        // Get all selected product sale elements for this sale
        if (null === $saleProducts = $selectionQuery->find()) {
            return;
        }
        $con = Propel::getWriteConnection(SaleTableMap::DATABASE_NAME);

        $con->beginTransaction();

        try {
            // A product is present once per selected attribute value, so the sale status of its PSE has to be
            // reset once and for all before processing the selection. Doing it in the loop below would discard
            // the promo status set by the previously processed attribute values of the same product.
            $saleProductIds = array_map(intval(...), $selectedProductIds->toArray());

            if ([] !== $saleProductIds) {
                // Reset all sale status on the PSE of the sale's products
                ProductSaleElementsQuery::create()
                    ->filterByProductId($saleProductIds, Criteria::IN)
                    ->update(['Promo' => 0], $con);
            }

            // The reset also wiped what the other running operations wrote on the combinations this
            // one does not select. On those both select, the operation being started has the last word.
            if ($sale->getActive()) {
                $this->restoreOtherRunningSales($sale, $saleProductIds, $dispatcher, $taxCalculator, $con);
                $this->applyToSelection($sale, $saleProducts, $taxCalculator, $con);
            } else {
                $this->applyToSelection($sale, $saleProducts, $taxCalculator, $con);
                $this->restoreOtherRunningSales($sale, $saleProductIds, $dispatcher, $taxCalculator, $con);
            }

            $con->commit();
        } catch (\Throwable $e) {
            $con->rollback();

            throw $e;
        }
    }

    /**
     * Writes the discount of an operation on what it selects, without resetting anything.
     *
     * @param iterable<SaleProduct> $saleProducts
     *
     * @throws PropelException
     */
    private function applyToSelection(
        SaleModel $sale,
        iterable $saleProducts,
        TaxCalculatorInterface $taxCalculator,
        ConnectionInterface $con,
    ): void {
        $saleOffsetByCurrency = $sale->getPriceOffsets();
        $offsetType = $sale->getPriceOffsetType();

        foreach ($saleProducts as $saleProduct) {
            $taxCalculator->load(
                $saleProduct->getProduct($con),
                CountryModel::getShopLocation(),
            );

            $attributeAvId = $saleProduct->getAttributeAvId();

            $pseRequest = ProductSaleElementsQuery::create()
                ->filterByProductId($saleProduct->getProductId());

            // If no attribute AV id is defined, consider ALL product combinations
            if (null !== $attributeAvId) {
                // Find PSE attached to combination containing this attribute av :
                // SELECT * from product_sale_elements pse
                // left join attribute_combination ac on ac.product_sale_elements_id = pse.id
                // where pse.product_id=363
                // and ac.attribute_av_id = 7
                // group by pse.id

                $pseRequest
                    ->useAttributeCombinationQuery(null, Criteria::LEFT_JOIN)
                    ->filterByAttributeAvId($attributeAvId)
                    ->endUse();
            }

            $pseList = $pseRequest->find();

            if (null !== $pseList) {
                $this->updateProductSaleElementsPrices(
                    $pseList->getData(),
                    $sale->getActive(),
                    $offsetType,
                    $taxCalculator,
                    $saleOffsetByCurrency,
                    $con,
                );
            }
        }
    }

    /**
     * Starting an operation or taking it off resets its products, which wipes what another running
     * operation wrote on those it shares with it: that one is written again.
     *
     * @param list<int> $resetProductIds
     *
     * @throws PropelException
     */
    private function restoreOtherRunningSales(
        SaleModel $sale,
        array $resetProductIds,
        ?EventDispatcherInterface $dispatcher,
        TaxCalculatorInterface $taxCalculator,
        ConnectionInterface $con,
    ): void {
        if ([] === $resetProductIds) {
            return;
        }

        $others = SaleQuery::create()
            ->filterByActive(true)
            ->filterById($sale->getId(), Criteria::NOT_EQUAL)
            ->useSaleProductQuery()
                ->filterByProductId($resetProductIds, Criteria::IN)
            ->endUse()
            ->distinct()
            ->orderById()
            ->find($con);

        foreach ($others as $other) {
            if ($other->isReserved()) {
                continue;
            }

            $selectionQuery = SaleProductQuery::create()->filterBySale($other)->orderByProductId();
            $dispatcher?->dispatch(new SaleProductsQueryEvent($other, $selectionQuery), TheliaEvents::SALE_PRODUCTS_QUERY);

            $this->applyToSelection(
                $other,
                $selectionQuery->filterByProductId($resetProductIds, Criteria::IN)->find($con),
                $taxCalculator,
                $con,
            );
        }
    }

    /**
     * Create a new Sale.
     */
    public function create(SaleCreateEvent $event): void
    {
        $this->assertGroupAudienceNamesKnownGroups($event);

        $sale = new SaleModel();

        $sale
            ->setLocale($event->getLocale())
            ->setTitle($event->getTitle())
            ->setSaleLabel($event->getSaleLabel())
            ->setAudienceMode($event->getAudienceMode())
            ->setHideProducts($event->getHideProducts())
            ->setCountdownMode($event->getCountdownMode())
            ->setCountdownLeadHours($event->getCountdownLeadHours())
            ->save();

        $this->syncTargetedCustomers($sale, $event->getAudienceMode(), $event->getCustomerIds());
        $this->syncTargetedCustomerGroups($sale, $event->getAudienceMode(), $event->getCustomerGroupIds());

        $event->setSale($sale);
    }

    /**
     * Bring `sale_customer` in line with the selection, the way update() does for
     * `sale_product`: delete then insert, so a customer taken out of the selection
     * loses the row and not just the reading of it.
     *
     * An operation open to everyone keeps no audience at all: leaving the rows behind
     * would silently make it reserved again the moment someone flips the mode back.
     *
     * @param array<int|string, int|string> $customerIds
     */
    private function syncTargetedCustomers(
        SaleModel $sale,
        int $audienceMode,
        array $customerIds,
        ?ConnectionInterface $con = null,
    ): void {
        SaleCustomerQuery::create()->filterBySaleId($sale->getId())->delete($con);

        if (SaleModel::AUDIENCE_MODE_CUSTOMERS !== $audienceMode) {
            return;
        }

        foreach (array_unique(array_map(intval(...), $customerIds)) as $customerId) {
            (new SaleCustomer())
                ->setSaleId($sale->getId())
                ->setCustomerId($customerId)
                ->save($con);
        }
    }

    /**
     * An operation reserved for customer groups with no group would be open to nobody, and one
     * naming a group that does not exist would fail on the foreign key: both are refused before
     * anything is written, like the rule that says the same.
     *
     * @throws InvalidSaleException
     */
    private function assertGroupAudienceNamesKnownGroups(SaleCreateEvent $event): void
    {
        if (SaleModel::AUDIENCE_MODE_CUSTOMER_GROUPS !== $event->getAudienceMode()) {
            return;
        }

        if ([] === $event->getCustomerGroupIds()) {
            throw new InvalidSaleException('An operation reserved for customer groups needs at least one customer group.');
        }

        $unknownIds = CustomerGroupQuery::findUnknownIds($event->getCustomerGroupIds());

        if ([] !== $unknownIds) {
            throw new InvalidSaleException(\sprintf('No customer group has the id "%s".', implode('", "', $unknownIds)));
        }
    }

    /**
     * `sale_customer_group` follows the same rule as `sale_customer`: rows only
     * while the operation is reserved for customer groups.
     *
     * @param list<int> $customerGroupIds
     */
    private function syncTargetedCustomerGroups(
        SaleModel $sale,
        int $audienceMode,
        array $customerGroupIds,
        ?ConnectionInterface $con = null,
    ): void {
        SaleCustomerGroupQuery::create()->filterBySaleId($sale->getId())->delete($con);

        if (SaleModel::AUDIENCE_MODE_CUSTOMER_GROUPS !== $audienceMode) {
            return;
        }

        foreach ($customerGroupIds as $customerGroupId) {
            (new SaleCustomerGroup())
                ->setSaleId($sale->getId())
                ->setCustomerGroupId($customerGroupId)
                ->save($con);
        }
    }

    /**
     * Process update sale.
     *
     * @throws PropelException
     */
    public function update(SaleUpdateEvent $event, $eventName, EventDispatcherInterface $dispatcher): void
    {
        if (null !== $sale = SaleQuery::create()->findPk($event->getSaleId())) {
            $this->assertGroupAudienceNamesKnownGroups($event);

            $con = Propel::getWriteConnection(SaleTableMap::DATABASE_NAME);

            $con->beginTransaction();

            try {
                // Disable all promo flag on sale's currently selected products,
                // to reset promo status of the products that may have been removed from the selection.
                // An inactive operation wrote nothing on them, and has nothing to take back.
                if ($sale->getActive()) {
                    $sale->setActive(0);

                    $dispatcher->dispatch(
                        new ProductSaleStatusUpdateEvent($sale),
                        TheliaEvents::UPDATE_PRODUCT_SALE_STATUS,
                    );
                }

                $sale
                    ->setActive($event->getActive() ? 1 : 0)
                    ->setStartDate($event->getStartDate())
                    ->setEndDate($event->getEndDate())
                    ->setPriceOffsetType($event->getPriceOffsetType())
                    ->setDisplayInitialPrice($event->getDisplayInitialPrice())
                    ->setAudienceMode($event->getAudienceMode())
                    ->setHideProducts($event->getHideProducts())
                    ->setCountdownMode($event->getCountdownMode())
                    ->setCountdownLeadHours($event->getCountdownLeadHours())
                    ->setLocale($event->getLocale())
                    ->setSaleLabel($event->getSaleLabel())
                    ->setTitle($event->getTitle())
                    ->setDescription($event->getDescription())
                    ->setChapo($event->getChapo())
                    ->setPostscriptum($event->getPostscriptum())
                    ->save($con);

                $event->setSale($sale);

                // Update price offsets
                SaleOffsetCurrencyQuery::create()->filterBySaleId($sale->getId())->delete($con);

                foreach ($event->getPriceOffsets() as $currencyId => $priceOffset) {
                    $saleOffset = new SaleOffsetCurrency();

                    $saleOffset
                        ->setCurrencyId($currencyId)
                        ->setSaleId($sale->getId())
                        ->setPriceOffsetValue((float) $priceOffset)
                        ->save($con);
                }

                // Update the audience the operation is reserved for
                $this->syncTargetedCustomers($sale, $event->getAudienceMode(), $event->getCustomerIds(), $con);
                $this->syncTargetedCustomerGroups($sale, $event->getAudienceMode(), $event->getCustomerGroupIds(), $con);

                // Update products
                SaleProductQuery::create()->filterBySaleId($sale->getId())->delete($con);

                $productAttributesArray = $event->getProductAttributes();

                foreach ($event->getProducts() as $productId) {
                    if (isset($productAttributesArray[$productId])) {
                        foreach ($productAttributesArray[$productId] as $attributeId) {
                            $saleProduct = new SaleProduct();

                            $saleProduct
                                ->setSaleId($sale->getId())
                                ->setProductId((int) $productId)
                                ->setAttributeAvId((int) $attributeId)
                                ->save($con);
                        }
                    } else {
                        $saleProduct = new SaleProduct();

                        $saleProduct
                            ->setSaleId($sale->getId())
                            ->setProductId((int) $productId)
                            ->setAttributeAvId(null)
                            ->save($con);
                    }
                }

                // Update related products sale status if the Sale is active. This is not required if the sale is
                // not active, as we de-activated promotion for this sale at the beginning ofd this method
                if ($sale->getActive()) {
                    $dispatcher->dispatch(
                        new ProductSaleStatusUpdateEvent($sale),
                        TheliaEvents::UPDATE_PRODUCT_SALE_STATUS,
                    );
                }

                $con->commit();
            } catch (\Throwable $e) {
                $con->rollback();

                throw $e;
            }
        }
    }

    /**
     * Toggle Sale activity.
     *
     * @throws PropelException
     */
    public function toggleActivity(SaleToggleActivityEvent $event, $eventName, EventDispatcherInterface $dispatcher): void
    {
        $sale = $event->getSale();

        $con = Propel::getWriteConnection(SaleTableMap::DATABASE_NAME);

        $con->beginTransaction();

        try {
            $sale
                ->setActive($sale->getActive() ? 0 : 1)
                ->save($con);

            // Update related products sale status
            $dispatcher->dispatch(
                new ProductSaleStatusUpdateEvent($sale),
                TheliaEvents::UPDATE_PRODUCT_SALE_STATUS,
            );

            $event->setSale($sale);

            $con->commit();
        } catch (\Throwable $throwable) {
            $con->rollback();

            throw $throwable;
        }
    }

    /**
     * Delete a sale.
     *
     * @throws PropelException
     */
    public function delete(SaleDeleteEvent $event, $eventName, EventDispatcherInterface $dispatcher): void
    {
        if (null !== $sale = SaleQuery::create()->findPk($event->getSaleId())) {
            $con = Propel::getWriteConnection(SaleTableMap::DATABASE_NAME);

            $con->beginTransaction();

            try {
                // Update related products sale status, if required
                if ($sale->getActive()) {
                    $sale->setActive(0);

                    // Update related products sale status
                    $dispatcher->dispatch(
                        new ProductSaleStatusUpdateEvent($sale),
                        TheliaEvents::UPDATE_PRODUCT_SALE_STATUS,
                    );
                }

                $sale->delete($con);

                $event->setSale($sale);

                $con->commit();
            } catch (\Throwable $e) {
                $con->rollback();

                throw $e;
            }
        }
    }

    /**
     * Clear all sales.
     *
     * @throws \Exception
     */
    public function clearStatus(/* @noinspection PhpUnusedParameterInspection */ SaleClearStatusEvent $event): void
    {
        $con = Propel::getWriteConnection(SaleTableMap::DATABASE_NAME);
        $con->beginTransaction();

        try {
            // Set the active status of all Sales to false
            SaleQuery::create()
                ->filterByActive(true)
                ->update(['Active' => 0], $con);

            // The products the sales discounted get their promo price back to the
            // catalog price, as when a single sale is taken off them: the promo price
            // is served to every visitor, flagged or not.
            $con->exec(
                'UPDATE `product_price` `pp`'
                .' INNER JOIN `product_sale_elements` `pse` ON `pse`.`id` = `pp`.`product_sale_elements_id`'
                .' SET `pp`.`promo_price` = `pp`.`price`'
                .' WHERE `pse`.`promo` = 1'
                .' AND `pse`.`product_id` IN (SELECT `product_id` FROM `sale_product`)',
            );

            // Reset all sale status on PSE
            ProductSaleElementsQuery::create()
                ->filterByPromo(true)
                ->update(['Promo' => 0], $con);

            $con->commit();
        } catch (\Throwable $throwable) {
            $con->rollback();

            throw $throwable;
        }
    }

    /**
     * This method check the activation and deactivation dates of sales, and perform
     * the required action depending on the current date.
     *
     * @throws PropelException
     */
    public function checkSaleActivation(SaleActiveStatusCheckEvent $event, $eventName, EventDispatcherInterface $dispatcher): void
    {
        $con = Propel::getWriteConnection(SaleTableMap::DATABASE_NAME);
        $con->beginTransaction();

        try {
            $now = time();

            // Disable expired sales
            if (null !== $salesToDisable = SaleQuery::create()
                ->filterByActive(true)
                ->filterByEndDate($now, Criteria::LESS_THAN)
                ->find()) {
                /** @var SaleModel $sale */
                foreach ($salesToDisable as $sale) {
                    $sale->setActive(0)->save();

                    // Update related products sale status
                    $dispatcher->dispatch(
                        new ProductSaleStatusUpdateEvent($sale),
                        TheliaEvents::UPDATE_PRODUCT_SALE_STATUS,
                    );
                }
            }

            // Enable sales that should be enabled.
            if (null !== $salesToEnable = SaleQuery::create()
                ->filterByActive(false)
                ->filterByStartDate($now, Criteria::LESS_EQUAL)
                ->filterByEndDate($now, Criteria::GREATER_EQUAL)
                ->find()) {
                /** @var SaleModel $sale */
                foreach ($salesToEnable as $sale) {
                    $sale->setActive(1)->save();

                    // Update related products sale status
                    $dispatcher->dispatch(
                        new ProductSaleStatusUpdateEvent($sale),
                        TheliaEvents::UPDATE_PRODUCT_SALE_STATUS,
                    );
                }
            }

            $con->commit();
        } catch (\Throwable $throwable) {
            $con->rollback();

            throw $throwable;
        }
    }

    public static function getSubscribedEvents(): array
    {
        return [
            TheliaEvents::SALE_CREATE => ['create', 128],
            TheliaEvents::SALE_UPDATE => ['update', 128],
            TheliaEvents::SALE_DELETE => ['delete', 128],

            TheliaEvents::SALE_TOGGLE_ACTIVITY => ['toggleActivity', 128],

            TheliaEvents::SALE_CLEAR_SALE_STATUS => ['clearStatus', 128],

            TheliaEvents::UPDATE_PRODUCT_SALE_STATUS => ['updateProductsSaleStatus', 128],

            TheliaEvents::CHECK_SALE_ACTIVATION_EVENT => ['checkSaleActivation', 128],
        ];
    }
}
