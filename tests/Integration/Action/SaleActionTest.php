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

namespace Thelia\Tests\Integration\Action;

use Thelia\Core\Event\Sale\ProductSaleStatusUpdateEvent;
use Thelia\Core\Event\Sale\SaleActiveStatusCheckEvent;
use Thelia\Core\Event\Sale\SaleCreateEvent;
use Thelia\Core\Event\Sale\SaleDeleteEvent;
use Thelia\Core\Event\Sale\SaleToggleActivityEvent;
use Thelia\Core\Event\Sale\SaleUpdateEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Model\Currency;
use Thelia\Model\Map\ProductPriceTableMap;
use Thelia\Model\Map\ProductSaleElementsTableMap;
use Thelia\Model\Product;
use Thelia\Model\ProductPriceQuery;
use Thelia\Model\ProductSaleElementsQuery;
use Thelia\Model\Sale;
use Thelia\Model\SaleOffsetCurrency;
use Thelia\Model\SaleOffsetCurrencyQuery;
use Thelia\Model\SaleQuery;
use Thelia\Test\ActionIntegrationTestCase;

final class SaleActionTest extends ActionIntegrationTestCase
{
    public function testCreatePersistsSaleWithI18nAndLabel(): void
    {
        $event = new SaleCreateEvent();
        $event
            ->setLocale('en_US')
            ->setTitle('Summer sale')
            ->setSaleLabel('SUMMER');

        $this->dispatch($event, TheliaEvents::SALE_CREATE);

        $sale = $event->getSale();
        self::assertNotNull($sale);
        self::assertSame('Summer sale', $sale->setLocale('en_US')->getTitle());
        self::assertSame('SUMMER', $sale->setLocale('en_US')->getSaleLabel());
    }

    public function testToggleActivityFlipsActiveFlag(): void
    {
        $sale = $this->dispatch(
            (new SaleCreateEvent())->setLocale('en_US')->setTitle('Promo')->setSaleLabel('PROMO'),
            TheliaEvents::SALE_CREATE,
        )->getSale();

        self::assertSame(0, (int) $sale->getActive(), 'freshly created sales are inactive');

        $this->dispatch(new SaleToggleActivityEvent($sale), TheliaEvents::SALE_TOGGLE_ACTIVITY);

        self::assertSame(1, (int) SaleQuery::create()->findPk($sale->getId())->getActive());
    }

    public function testUpdateChangesSaleFieldsAndPriceOffsets(): void
    {
        $currency = $this->factory->currency();
        $sale = $this->dispatch(
            (new SaleCreateEvent())->setLocale('en_US')->setTitle('Original')->setSaleLabel('ORIG'),
            TheliaEvents::SALE_CREATE,
        )->getSale();

        $event = new SaleUpdateEvent($sale->getId());
        $event
            ->setLocale('en_US')
            ->setTitle('Updated Sale')
            ->setSaleLabel('UPD')
            ->setActive(false)
            ->setStartDate(new \DateTime('2026-06-01'))
            ->setEndDate(new \DateTime('2026-06-30'))
            ->setPriceOffsetType(10)
            ->setDisplayInitialPrice(true)
            ->setChapo('A chapo')
            ->setDescription('A description')
            ->setPostscriptum('PS')
            ->setPriceOffsets([$currency->getId() => '15.00'])
            ->setProducts([])
            ->setProductAttributes([]);

        $this->dispatch($event, TheliaEvents::SALE_UPDATE);

        $reloaded = SaleQuery::create()->findPk($sale->getId());
        self::assertSame('Updated Sale', $reloaded->setLocale('en_US')->getTitle());
        self::assertSame('UPD', $reloaded->getSaleLabel());
        self::assertSame(10, $reloaded->getPriceOffsetType());

        $offsets = SaleOffsetCurrencyQuery::create()
            ->filterBySaleId($sale->getId())
            ->filterByCurrencyId($currency->getId())
            ->findOne();
        self::assertNotNull($offsets);
        self::assertEqualsWithDelta(15.0, (float) $offsets->getPriceOffsetValue(), 0.01);
    }

    public function testCheckSaleActivationDispatchesWithoutError(): void
    {
        // Dispatching a status check should not throw even when
        // no sales exist with time-based activation.
        $this->dispatch(
            new SaleActiveStatusCheckEvent(),
            TheliaEvents::CHECK_SALE_ACTIVATION_EVENT,
        );

        // No assertion beyond "no exception thrown".
        self::assertTrue(true);
    }

    public function testSavingAnInactiveOperationLeavesTheRunningOneOnTheSharedProduct(): void
    {
        $product = $this->pricedProduct();
        $running = $this->runningSale($product, 20);
        $draft = $this->saleOf($product, 50, active: false);

        foreach ([1, 2] as $save) {
            $this->dispatch($this->saleUpdate($draft, $product, false), TheliaEvents::SALE_UPDATE);
        }

        self::assertSame([80.0, true], $this->promoOf($product));
        self::assertSame(1, (int) SaleQuery::create()->findPk($running->getId())->getActive());
    }

    public function testAnOperationTakenOffTheProductGivesTheRunningOneItsDiscountBack(): void
    {
        $product = $this->pricedProduct();
        $this->runningSale($product, 20);

        $expiring = $this->runningSale($product, 50);
        $expiring->setEndDate(new \DateTime('-1 day'))->save();
        $this->dispatch(new SaleActiveStatusCheckEvent(), TheliaEvents::CHECK_SALE_ACTIVATION_EVENT);
        self::assertSame([80.0, true], $this->promoOf($product), 'after it expired');

        $stopped = $this->runningSale($product, 50);
        $this->dispatch(new SaleToggleActivityEvent($stopped), TheliaEvents::SALE_TOGGLE_ACTIVITY);
        self::assertSame([80.0, true], $this->promoOf($product), 'after it was stopped');

        $deleted = $this->runningSale($product, 50);
        $this->dispatch(new SaleDeleteEvent($deleted->getId()), TheliaEvents::SALE_DELETE);
        self::assertSame([80.0, true], $this->promoOf($product), 'after it was deleted');

        $emptied = $this->runningSale($product, 50);
        $update = $this->saleUpdate($emptied, $product, true)->setProducts([]);
        $this->dispatch($update, TheliaEvents::SALE_UPDATE);
        self::assertSame([80.0, true], $this->promoOf($product), 'after the product left it');
    }

    public function testAnOperationLimitedToSomeValuesLeavesTheOtherCombinationsToTheRunningOne(): void
    {
        $product = $this->pricedProduct();
        $attribute = $this->factory->attribute();
        $red = $this->factory->attributeAv($attribute);
        $default = ProductSaleElementsQuery::create()->filterByProductId($product->getId())->findOne();
        $this->factory->attributeCombination($default, $red);
        $other = $this->factory->productSaleElement($product);
        $this->factory->productPrice($other, Currency::getDefaultCurrency(), ['price' => '100.000000', 'promoPrice' => '100.000000']);
        $this->factory->attributeCombination($other, $this->factory->attributeAv($attribute));
        $everyCombination = $this->runningSale($product, 20);

        $onRed = $this->factory->sale(['active' => false]);
        $this->factory->saleProduct($onRed, $product, $red);
        (new SaleOffsetCurrency())->setSaleId($onRed->getId())->setCurrencyId(Currency::getDefaultCurrency()->getId())->setPriceOffsetValue(50)->save();
        $this->dispatch(new SaleToggleActivityEvent($onRed), TheliaEvents::SALE_TOGGLE_ACTIVITY);

        self::assertSame([50.0, true], $this->promoOfCombination((int) $default->getId()), 'the combination the new operation selects');
        self::assertSame([80.0, true], $this->promoOfCombination((int) $other->getId()), 'the combination it does not select');

        $update = $this->saleUpdate($onRed, $product, true)->setProductAttributes([$product->getId() => [$red->getId()]]);
        $this->dispatch($update, TheliaEvents::SALE_UPDATE);
        self::assertSame([50.0, true], $this->promoOfCombination((int) $default->getId()), 'selected, after the new operation was saved');
        self::assertSame([80.0, true], $this->promoOfCombination((int) $other->getId()), 'not selected, after the new operation was saved');

        $this->dispatch(new SaleToggleActivityEvent($everyCombination), TheliaEvents::SALE_TOGGLE_ACTIVITY);
        self::assertSame([50.0, true], $this->promoOfCombination((int) $default->getId()), 'selected, after the first operation stopped');
        self::assertSame([100.0, false], $this->promoOfCombination((int) $other->getId()), 'not selected, after the first operation stopped');
    }

    private function pricedProduct(): Product
    {
        return $this->factory->product($this->factory->category(), $this->factory->taxRule(), Currency::getDefaultCurrency(), ['basePrice' => 100.0]);
    }

    private function saleOf(Product $product, int $percent, bool $active): Sale
    {
        $sale = $this->factory->sale(['active' => $active]);
        $this->factory->saleProduct($sale, $product);
        (new SaleOffsetCurrency())->setSaleId($sale->getId())->setCurrencyId(Currency::getDefaultCurrency()->getId())->setPriceOffsetValue($percent)->save();

        return $sale;
    }

    private function runningSale(Product $product, int $percent): Sale
    {
        $sale = $this->saleOf($product, $percent, active: true);
        $this->dispatch(new ProductSaleStatusUpdateEvent($sale), TheliaEvents::UPDATE_PRODUCT_SALE_STATUS);

        return $sale;
    }

    private function saleUpdate(Sale $sale, Product $product, bool $active): SaleUpdateEvent
    {
        return (new SaleUpdateEvent($sale->getId()))
            ->setLocale('en_US')
            ->setTitle('Operation')
            ->setSaleLabel('OP')
            ->setActive($active)
            ->setPriceOffsetType(Sale::OFFSET_TYPE_PERCENTAGE)
            ->setDisplayInitialPrice(true)
            ->setChapo('')
            ->setDescription('')
            ->setPostscriptum('')
            ->setPriceOffsets([Currency::getDefaultCurrency()->getId() => '50'])
            ->setProducts([$product->getId()])
            ->setProductAttributes([]);
    }

    /**
     * @return array{float, bool} the promo price in the default currency and the promo flag of the combination
     */
    private function promoOf(Product $product): array
    {
        return $this->promoOfCombination((int) ProductSaleElementsQuery::create()->filterByProductId($product->getId())->findOne()?->getId());
    }

    /**
     * @return array{float, bool}
     */
    private function promoOfCombination(int $productSaleElementsId): array
    {
        ProductSaleElementsTableMap::clearInstancePool();
        ProductPriceTableMap::clearInstancePool();
        $pse = ProductSaleElementsQuery::create()->findPk($productSaleElementsId);
        $price = ProductPriceQuery::create()->filterByProductSaleElementsId($pse->getId())->filterByCurrencyId(Currency::getDefaultCurrency()->getId())->findOne();

        return [round((float) $price->getPromoPrice(), 2), (bool) $pse->getPromo()];
    }

    public function testDeleteRemovesSale(): void
    {
        $sale = $this->dispatch(
            (new SaleCreateEvent())->setLocale('en_US')->setTitle('To delete')->setSaleLabel('DELETE'),
            TheliaEvents::SALE_CREATE,
        )->getSale();
        $saleId = $sale->getId();

        $this->dispatch(new SaleDeleteEvent($saleId), TheliaEvents::SALE_DELETE);

        self::assertNull(SaleQuery::create()->findPk($saleId));
    }
}
