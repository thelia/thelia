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

use PHPUnit\Framework\Attributes\DataProvider;
use Propel\Runtime\Propel;
use Thelia\Core\Event\Product\ProductCloneEvent;
use Thelia\Core\Event\Product\ProductCombinationGenerationEvent;
use Thelia\Core\Event\ProductSaleElement\ProductSaleElementCreateEvent;
use Thelia\Core\Event\ProductSaleElement\ProductSaleElementDeleteEvent;
use Thelia\Core\Event\ProductSaleElement\ProductSaleElementToggleVisibilityEvent;
use Thelia\Core\Event\ProductSaleElement\ProductSaleElementUpdateEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Core\Event\UpdatePositionEvent;
use Thelia\Domain\Catalog\Stock\OutOfStockPolicy;
use Thelia\Domain\Purchasing\Exception\NoSupplierToOrderFromException;
use Thelia\Model\AttributeCombinationQuery;
use Thelia\Model\CatalogRestriction;
use Thelia\Model\CatalogRestrictionQuery;
use Thelia\Model\Currency;
use Thelia\Model\DestinationRestriction;
use Thelia\Model\Map\ProductPriceTableMap;
use Thelia\Model\Map\ProductSaleElementsTableMap;
use Thelia\Model\Map\ProductTableMap;
use Thelia\Model\Product;
use Thelia\Model\ProductDestinationRestriction;
use Thelia\Model\ProductDestinationRestrictionQuery;
use Thelia\Model\ProductDocument;
use Thelia\Model\ProductPrice;
use Thelia\Model\ProductPriceQuery;
use Thelia\Model\ProductQuery;
use Thelia\Model\ProductSaleElementsQuery;
use Thelia\Model\ProductSaleElementsSupplier;
use Thelia\Model\ProductSaleElementsSupplierQuery;
use Thelia\Model\Supplier;
use Thelia\Test\ActionIntegrationTestCase;
use Thelia\Tests\Support\Stock\TestCallerTransaction;

final class ProductSaleElementActionTest extends ActionIntegrationTestCase
{
    private ?string $documentUploadDir = null;

    /** @var list<string> */
    private array $preexistingDocumentFiles = [];

    protected function tearDown(): void
    {
        // Cloning documents writes to the media directory, which the database rollback
        // does not undo: both the source file and the copy made for the clone must go.
        if (null !== $this->documentUploadDir && is_dir($this->documentUploadDir)) {
            foreach ($this->documentFiles() as $file) {
                if (is_file($file) && !\in_array($file, $this->preexistingDocumentFiles, true)) {
                    unlink($file);
                }
            }
        }

        parent::tearDown();
    }

    public function testCreateWithoutCombinationReusesOrphanPse(): void
    {
        $currency = $this->factory->currency();
        $product = $this->factory->product(
            $this->factory->category(),
            $this->factory->taxRule(),
            $currency,
        );

        // Product::create() already made a default PSE with no combination.
        // Dispatching CREATE with an empty attribute list should reuse it.
        $defaultPse = ProductSaleElementsQuery::create()
            ->filterByProductId($product->getId())
            ->findOne();
        self::assertNotNull($defaultPse);

        $event = new ProductSaleElementCreateEvent($product, [], $currency->getId());
        $this->dispatch($event, TheliaEvents::PRODUCT_ADD_PRODUCT_SALE_ELEMENT);

        $pse = $event->getProductSaleElement();
        self::assertNotNull($pse);
        self::assertSame($defaultPse->getId(), $pse->getId());
        self::assertTrue((bool) $pse->getIsDefault());
    }

    public function testCreateWithCombinationAttachesAttributes(): void
    {
        $currency = $this->factory->currency();
        $product = $this->factory->product(
            $this->factory->category(),
            $this->factory->taxRule(),
            $currency,
        );

        $attribute = $this->factory->attribute();
        $av1 = $this->factory->attributeAv($attribute);
        $av2 = $this->factory->attributeAv($attribute);

        $event = new ProductSaleElementCreateEvent(
            $product,
            [$av1->getId(), $av2->getId()],
            $currency->getId(),
        );
        $this->dispatch($event, TheliaEvents::PRODUCT_ADD_PRODUCT_SALE_ELEMENT);

        $pse = $event->getProductSaleElement();
        self::assertNotNull($pse);

        $combinations = AttributeCombinationQuery::create()
            ->filterByProductSaleElementsId($pse->getId())
            ->find();
        self::assertCount(2, $combinations);

        $avIds = array_map(
            static fn ($c) => $c->getAttributeAvId(),
            iterator_to_array($combinations),
        );
        self::assertContains($av1->getId(), $avIds);
        self::assertContains($av2->getId(), $avIds);
    }

    public function testUpdateChangesPseFieldsAndPrice(): void
    {
        $currency = $this->factory->currency();
        $product = $this->factory->product(
            $this->factory->category(),
            $this->factory->taxRule(),
            $currency,
        );

        $pse = $this->factory->productSaleElement($product);

        $event = new ProductSaleElementUpdateEvent($product, $pse->getId());
        $event
            ->setReference('UPDATED-REF')
            ->setQuantity(42)
            ->setWeight(1.5)
            ->setOnsale(1)
            ->setIsnew(1)
            ->setIsdefault(true)
            ->setEanCode('1234567890128')
            ->setTaxRuleId($product->getTaxRuleId())
            ->setCurrencyId($currency->getId())
            ->setFromDefaultCurrency(0)
            ->setPrice(29.99)
            ->setSalePrice(19.99);

        $this->dispatch($event, TheliaEvents::PRODUCT_UPDATE_PRODUCT_SALE_ELEMENT);

        $reloaded = ProductSaleElementsQuery::create()->findPk($pse->getId());
        self::assertNotNull($reloaded);
        self::assertSame('UPDATED-REF', $reloaded->getRef());
        self::assertSame(42.0, $reloaded->getQuantity());
        self::assertEqualsWithDelta(1.5, $reloaded->getWeight(), 0.001);
        self::assertSame(1, $reloaded->getPromo());
        self::assertSame(1, $reloaded->getNewness());
        self::assertTrue((bool) $reloaded->getIsDefault());
        self::assertSame('1234567890128', $reloaded->getEanCode());

        $price = ProductPriceQuery::create()
            ->filterByProductSaleElementsId($pse->getId())
            ->filterByCurrencyId($currency->getId())
            ->findOne();
        self::assertNotNull($price);
        self::assertEqualsWithDelta(29.99, (float) $price->getPrice(), 0.001);
        self::assertEqualsWithDelta(19.99, (float) $price->getPromoPrice(), 0.001);
    }

    public function testUpdatePreventsSingleDefaultFromBecomingNonDefault(): void
    {
        $currency = $this->factory->currency();
        $product = $this->factory->product(
            $this->factory->category(),
            $this->factory->taxRule(),
            $currency,
        );

        // The product has exactly one default PSE created by Product::create().
        $defaultPse = ProductSaleElementsQuery::create()
            ->filterByProductId($product->getId())
            ->filterByIsDefault(true)
            ->findOne();
        self::assertNotNull($defaultPse);

        // Try to set it as non-default — it should stay default because
        // it's the only one.
        $event = new ProductSaleElementUpdateEvent($product, $defaultPse->getId());
        $event
            ->setReference($defaultPse->getRef())
            ->setQuantity(1)
            ->setWeight(0)
            ->setOnsale(0)
            ->setIsnew(0)
            ->setIsdefault(false)
            ->setEanCode(null)
            ->setTaxRuleId($product->getTaxRuleId())
            ->setCurrencyId($currency->getId())
            ->setFromDefaultCurrency(0)
            ->setPrice(10.0)
            ->setSalePrice(0.0);

        $this->dispatch($event, TheliaEvents::PRODUCT_UPDATE_PRODUCT_SALE_ELEMENT);

        $reloaded = ProductSaleElementsQuery::create()->findPk($defaultPse->getId());
        self::assertTrue((bool) $reloaded->getIsDefault());
    }

    public function testDeleteRemovesPseFromDatabase(): void
    {
        $currency = $this->factory->currency();
        $product = $this->factory->product(
            $this->factory->category(),
            $this->factory->taxRule(),
            $currency,
        );

        // Create a second PSE so deletion doesn't hit the "last PSE" logic.
        $extra = $this->factory->productSaleElement($product);
        $extraId = $extra->getId();

        $this->dispatch(
            new ProductSaleElementDeleteEvent($extraId, $currency->getId()),
            TheliaEvents::PRODUCT_DELETE_PRODUCT_SALE_ELEMENT,
        );

        self::assertNull(ProductSaleElementsQuery::create()->findPk($extraId));
    }

    public function testDeleteLastPseDetachesCombinationsInsteadOfDeleting(): void
    {
        $currency = $this->factory->currency();
        $product = $this->factory->product(
            $this->factory->category(),
            $this->factory->taxRule(),
            $currency,
        );

        $defaultPse = ProductSaleElementsQuery::create()
            ->filterByProductId($product->getId())
            ->findOne();
        self::assertNotNull($defaultPse);

        // Attach a fake combination to the default PSE
        $attribute = $this->factory->attribute();
        $av = $this->factory->attributeAv($attribute);

        $combination = new \Thelia\Model\AttributeCombination();
        $combination
            ->setAttributeAvId($av->getId())
            ->setAttributeId($attribute->getId())
            ->setProductSaleElementsId($defaultPse->getId())
            ->save();

        self::assertGreaterThan(
            0,
            AttributeCombinationQuery::create()
                ->filterByProductSaleElementsId($defaultPse->getId())
                ->count(),
        );

        // Deleting the last PSE should NOT remove the PSE row,
        // but should clear its attribute combinations.
        $this->dispatch(
            new ProductSaleElementDeleteEvent($defaultPse->getId(), $currency->getId()),
            TheliaEvents::PRODUCT_DELETE_PRODUCT_SALE_ELEMENT,
        );

        $reloaded = ProductSaleElementsQuery::create()->findPk($defaultPse->getId());
        self::assertNotNull($reloaded, 'Last PSE must not be deleted');
        self::assertTrue((bool) $reloaded->getIsDefault());
        self::assertSame(
            0,
            AttributeCombinationQuery::create()
                ->filterByProductSaleElementsId($defaultPse->getId())
                ->count(),
        );
    }

    public function testDeleteDefaultPsePromotesNewestAsDefault(): void
    {
        $currency = $this->factory->currency();
        $product = $this->factory->product(
            $this->factory->category(),
            $this->factory->taxRule(),
            $currency,
        );

        $defaultPse = ProductSaleElementsQuery::create()
            ->filterByProductId($product->getId())
            ->filterByIsDefault(true)
            ->findOne();
        self::assertNotNull($defaultPse);

        // Create two more PSEs so the product has 3 total.
        $this->factory->productSaleElement($product);
        $this->factory->productSaleElement($product);

        $this->dispatch(
            new ProductSaleElementDeleteEvent($defaultPse->getId(), $currency->getId()),
            TheliaEvents::PRODUCT_DELETE_PRODUCT_SALE_ELEMENT,
        );

        self::assertNull(ProductSaleElementsQuery::create()->findPk($defaultPse->getId()));

        // The action promotes the most-recently-created remaining PSE.
        // When created_at timestamps collide, the pick is non-deterministic,
        // so we only assert that exactly one default still exists.
        $newDefault = ProductSaleElementsQuery::create()
            ->filterByProductId($product->getId())
            ->filterByIsDefault(true)
            ->findOne();
        self::assertNotNull($newDefault, 'A new default PSE must be promoted');
        self::assertNotSame($defaultPse->getId(), $newDefault->getId());
    }

    public function testToggleVisibilityFlipsFlag(): void
    {
        $product = $this->factory->product(
            $this->factory->category(),
            $this->factory->taxRule(),
            $this->factory->currency(),
        );

        $pse = ProductSaleElementsQuery::create()
            ->filterByProductId($product->getId())
            ->findOne();
        self::assertNotNull($pse);

        $originalVisibility = (bool) $pse->getVisible();

        $this->dispatch(
            new ProductSaleElementToggleVisibilityEvent($pse->getId()),
            TheliaEvents::PRODUCT_PRODUCT_SALE_ELEMENT_TOGGLE_VISIBILITY,
        );

        $reloaded = ProductSaleElementsQuery::create()->findPk($pse->getId());
        self::assertSame(!$originalVisibility, (bool) $reloaded->getVisible());
    }

    public function testUpdatePositionMovesToAbsolutePosition(): void
    {
        $currency = $this->factory->currency();
        $product = $this->factory->product(
            $this->factory->category(),
            $this->factory->taxRule(),
            $currency,
        );

        $pse1 = $this->factory->productSaleElement($product);
        $this->factory->productSaleElement($product);
        $this->factory->productSaleElement($product);

        $event = new UpdatePositionEvent(
            $pse1->getId(),
            UpdatePositionEvent::POSITION_ABSOLUTE,
            3,
        );

        $this->dispatch($event, TheliaEvents::PRODUCT_PRODUCT_SALE_ELEMENT_UPDATE_POSITION);

        self::assertSame(
            3,
            ProductSaleElementsQuery::create()->findPk($pse1->getId())->getPosition(),
        );
    }

    public function testGenerateCombinationsReplacesExistingPses(): void
    {
        $currency = $this->factory->currency();
        $product = $this->factory->product(
            $this->factory->category(),
            $this->factory->taxRule(),
            $currency,
        );

        // Product starts with one default PSE.
        $initialCount = ProductSaleElementsQuery::create()
            ->filterByProductId($product->getId())
            ->count();
        self::assertSame(1, $initialCount);

        // Create two attributes with two values each → 2×2 = 4 combinations.
        $attr1 = $this->factory->attribute();
        $av1a = $this->factory->attributeAv($attr1);
        $av1b = $this->factory->attributeAv($attr1);

        $attr2 = $this->factory->attribute();
        $av2a = $this->factory->attributeAv($attr2);
        $av2b = $this->factory->attributeAv($attr2);

        $combinations = [
            [$av1a->getId(), $av2a->getId()],
            [$av1a->getId(), $av2b->getId()],
            [$av1b->getId(), $av2a->getId()],
            [$av1b->getId(), $av2b->getId()],
        ];

        $event = new ProductCombinationGenerationEvent(
            $product,
            $currency->getId(),
            $combinations,
        );
        $event
            ->setPrice(25.0)
            ->setSalePrice(20.0)
            ->setWeight(0.5)
            ->setQuantity(100)
            ->setOnsale(false)
            ->setIsnew(false)
            ->setEanCode('');

        $this->dispatch($event, TheliaEvents::PRODUCT_COMBINATION_GENERATION);

        // All old PSEs are replaced — we should have exactly 4.
        $newPses = ProductSaleElementsQuery::create()
            ->filterByProductId($product->getId())
            ->find();
        self::assertCount(4, $newPses);

        // The first combination is the default.
        $defaults = ProductSaleElementsQuery::create()
            ->filterByProductId($product->getId())
            ->filterByIsDefault(true)
            ->find();
        self::assertCount(1, $defaults);

        // Each PSE has exactly 2 attribute combinations.
        foreach ($newPses as $pse) {
            $combCount = AttributeCombinationQuery::create()
                ->filterByProductSaleElementsId($pse->getId())
                ->count();
            self::assertSame(2, $combCount);

            // Verify price was set.
            $price = ProductPriceQuery::create()
                ->filterByProductSaleElementsId($pse->getId())
                ->filterByCurrencyId($currency->getId())
                ->findOne();
            self::assertNotNull($price);
            self::assertEqualsWithDelta(25.0, (float) $price->getPrice(), 0.001);
        }
    }

    public function testClonePseKeepsGoingWhenNullableFlagsAreNull(): void
    {
        $currency = $this->factory->currency();
        $product = $this->factory->product(
            $this->factory->category(),
            $this->factory->taxRule(),
            $currency,
        );

        // cloneProduct() reads the source i18n row, which the fixture does not create.
        $product->setLocale('en_US')->setTitle('Cloneable product')->save();

        // Rows written outside the back office (imports, 2.x migrations) can leave
        // promo/newness at NULL even though the column defaults to 0.
        $pse = ProductSaleElementsQuery::create()
            ->filterByProductId($product->getId())
            ->findOne();
        self::assertNotNull($pse);
        $connection = Propel::getWriteConnection(ProductSaleElementsTableMap::DATABASE_NAME);
        $connection->exec(
            'UPDATE product_sale_elements SET promo = NULL, newness = NULL WHERE id = '.$pse->getId()
        );

        $event = new ProductCloneEvent($product->getRef().'-CLONE', 'en_US', $product);
        $this->dispatch($event, TheliaEvents::PRODUCT_CLONE);

        $clonedProduct = $event->getClonedProduct();
        self::assertNotNull($clonedProduct);

        $clonedPse = ProductSaleElementsQuery::create()
            ->filterByProductId($clonedProduct->getId())
            ->findOne();
        self::assertNotNull($clonedPse);
        self::assertSame(0, $clonedPse->getPromo());
        self::assertSame(0, $clonedPse->getNewness());
    }

    public function testACloneKeepsThePurchasePriceAndAnUnknownOneStaysUnknown(): void
    {
        foreach (['12.345678', null] as $purchasePrice) {
            $product = $this->factory->product($this->factory->category(), $this->factory->taxRule(), $this->factory->currency());
            $product->setLocale('en_US')->setTitle('Bought at a price')->save();
            $original = ProductSaleElementsQuery::create()->filterByProductId($product->getId())->findOne();
            self::assertNotNull($original);
            $original->setPurchasePrice($purchasePrice)->save();

            $event = new ProductCloneEvent($product->getRef().'-CLONE', 'en_US', $product);
            $this->dispatch($event, TheliaEvents::PRODUCT_CLONE);

            ProductSaleElementsTableMap::clearInstancePool();
            $cloned = ProductSaleElementsQuery::create()->filterByProductId($event->getClonedProduct()?->getId())->findOne();
            self::assertNotNull($cloned);
            self::assertSame($purchasePrice, $cloned->getPurchasePrice(), 'the cost of the original; no cost is not a cost of zero');
        }
    }

    public function testACloneOrderedFromItsSupplierKeepsItsSuppliers(): void
    {
        $currency = $this->factory->currency();
        $product = $this->factory->product($this->factory->category(), $this->factory->taxRule(), $currency);
        $product->setLocale('en_US')->setTitle('Ordered at each sale')->save();
        $pse = ProductSaleElementsQuery::create()->filterByProductId($product->getId())->findOne();
        self::assertNotNull($pse);
        $main = (new Supplier())->setName('Main')->setCurrencyId(Currency::getDefaultCurrency()->getId());
        $main->save();
        $retired = (new Supplier())->setName('Retired')->setCurrencyId(Currency::getDefaultCurrency()->getId());
        $retired->save();
        (new ProductSaleElementsSupplier())->setSupplierId($main->getId())->setProductSaleElementsId($pse->getId())
            ->setSupplierRef('M-12')->setPrice('4.250000')->setPackQuantity(6.0)->setMinimumQuantity(12.0)->setLeadTimeDays(3)->setIsMain(1)->setPosition(1)->save();
        (new ProductSaleElementsSupplier())->setSupplierId($retired->getId())->setProductSaleElementsId($pse->getId())->setDoNotReorder(1)->setPosition(2)->save();
        $pse->setOutOfStockPolicy(OutOfStockPolicy::OrderFromSupplier->value)->save();

        $event = new ProductCloneEvent($product->getRef().'-CLONE', 'en_US', $product);
        $this->dispatch($event, TheliaEvents::PRODUCT_CLONE);

        $clonedPse = ProductSaleElementsQuery::create()->filterByProductId($event->getClonedProduct()?->getId())->findOne();
        self::assertNotNull($clonedPse);
        self::assertSame(OutOfStockPolicy::OrderFromSupplier->value, $clonedPse->getOutOfStockPolicy(), 'The clone is sold as the original is.');

        $links = ProductSaleElementsSupplierQuery::create()->filterByProductSaleElementsId($clonedPse->getId())->orderByPosition()->find();
        self::assertCount(2, $links);
        self::assertSame([$main->getId(), 'M-12', 4.25, 6.0, 12.0, 3, 1, 0], [$links[0]->getSupplierId(), $links[0]->getSupplierRef(), (float) $links[0]->getPrice(), $links[0]->getPackQuantity(), $links[0]->getMinimumQuantity(), $links[0]->getLeadTimeDays(), $links[0]->getIsMain(), $links[0]->getDoNotReorder()]);
        self::assertSame([$retired->getId(), 0, 1], [$links[1]->getSupplierId(), $links[1]->getIsMain(), $links[1]->getDoNotReorder()]);
    }

    public function testACloneKeepsOrderingFromItsSupplierEvenWhenItWasSetAsideSince(): void
    {
        $product = $this->factory->product($this->factory->category(), $this->factory->taxRule(), $this->factory->currency());
        $product->setLocale('en_US')->setTitle('Ordered at each sale')->save();
        $pse = ProductSaleElementsQuery::create()->filterByProductId($product->getId())->findOne();
        self::assertNotNull($pse);
        $supplier = (new Supplier())->setName('Set aside later')->setCurrencyId(Currency::getDefaultCurrency()->getId());
        $supplier->save();
        (new ProductSaleElementsSupplier())->setSupplierId($supplier->getId())->setProductSaleElementsId($pse->getId())->setIsMain(1)->setPosition(1)->save();
        $pse->setOutOfStockPolicy(OutOfStockPolicy::OrderFromSupplier->value)->save();
        $supplier->setActive(0)->save();

        $event = new ProductCloneEvent($product->getRef().'-CLONE', 'en_US', $product);
        $this->dispatch($event, TheliaEvents::PRODUCT_CLONE);

        $clonedPse = ProductSaleElementsQuery::create()->filterByProductId($event->getClonedProduct()?->getId())->findOne();
        self::assertNotNull($clonedPse, 'The duplication never fails on a supplier set aside since.');
        self::assertSame(OutOfStockPolicy::OrderFromSupplier->value, $clonedPse->getOutOfStockPolicy(), 'The clone is sold as the original is.');
    }

    public function testUpdateWritesTheStockSettingsItCarries(): void
    {
        [$product, $pse, $currency] = $this->productWithASaleElement();

        $event = $this->updateEventOf($product, $pse, $currency)
            ->setOutOfStockPolicy(2)
            ->setPreorderLimit(10.0)
            ->setRestockDate(new \DateTime('2027-03-15'))
            ->setLowStockThreshold(20.0);
        $this->dispatch($event, TheliaEvents::PRODUCT_UPDATE_PRODUCT_SALE_ELEMENT);

        $reloaded = ProductSaleElementsQuery::create()->findPk($pse->getId());
        self::assertSame(2, $reloaded->getOutOfStockPolicy());
        self::assertSame(10.0, $reloaded->getPreorderLimit());
        self::assertSame('2027-03-15', $reloaded->getRestockDate()->format('Y-m-d'));
        self::assertSame(20.0, $reloaded->getLowStockThreshold());
    }

    public function testUpdateRefusesANegativePreorderLimitOrThreshold(): void
    {
        [$product, $pse, $currency] = $this->productWithASaleElement();
        $pse->setPreorderLimit(4.0)->setLowStockThreshold(3.0)->save();

        foreach (['preorder limit' => fn (): ProductSaleElementUpdateEvent => $this->updateEventOf($product, $pse, $currency)->setPreorderLimit(-1.0), 'low stock threshold' => fn (): ProductSaleElementUpdateEvent => $this->updateEventOf($product, $pse, $currency)->setLowStockThreshold(-1.0)] as $setting => $event) {
            try {
                $this->dispatch($event(), TheliaEvents::PRODUCT_UPDATE_PRODUCT_SALE_ELEMENT);
                self::fail('A negative '.$setting.' is refused.');
            } catch (\InvalidArgumentException $refusal) {
                self::assertStringContainsString($setting, $refusal->getMessage());
            }
        }

        $reloaded = ProductSaleElementsQuery::create()->findPk($pse->getId());
        self::assertSame(4.0, $reloaded->getPreorderLimit());
        self::assertSame(3.0, $reloaded->getLowStockThreshold());
    }

    public function testOrderingFromTheSupplierIsRefusedOnASaleElementWithoutSupplier(): void
    {
        [$product, $pse, $currency] = $this->productWithASaleElement();
        $pse->setOutOfStockPolicy(OutOfStockPolicy::Unlimited->value)->save();

        try {
            $this->dispatch($this->updateEventOf($product, $pse, $currency)->setOutOfStockPolicy(OutOfStockPolicy::OrderFromSupplier->value), TheliaEvents::PRODUCT_UPDATE_PRODUCT_SALE_ELEMENT);
            self::fail('A sale element without supplier cannot be ordered from its supplier.');
        } catch (NoSupplierToOrderFromException) {
        }

        self::assertSame(OutOfStockPolicy::Unlimited->value, ProductSaleElementsQuery::create()->findPk($pse->getId())->getOutOfStockPolicy());
    }

    public function testOrderingFromTheSupplierIsRefusedWhenNoLinkedSupplierIsStillOrderedFrom(): void
    {
        [$product, $pse, $currency] = $this->productWithASaleElement();
        $inactive = (new Supplier())->setName('Inactive')->setCurrencyId(Currency::getDefaultCurrency()->getId())->setActive(0);
        $inactive->save();
        $setAside = (new Supplier())->setName('Set aside')->setCurrencyId(Currency::getDefaultCurrency()->getId());
        $setAside->save();
        (new ProductSaleElementsSupplier())->setSupplierId($inactive->getId())->setProductSaleElementsId($pse->getId())->setIsMain(1)->save();
        (new ProductSaleElementsSupplier())->setSupplierId($setAside->getId())->setProductSaleElementsId($pse->getId())->setDoNotReorder(1)->save();

        try {
            $this->dispatch($this->updateEventOf($product, $pse, $currency)->setOutOfStockPolicy(OutOfStockPolicy::OrderFromSupplier->value), TheliaEvents::PRODUCT_UPDATE_PRODUCT_SALE_ELEMENT);
            self::fail('An inactive supplier and one no longer ordered from are nobody to order from.');
        } catch (NoSupplierToOrderFromException) {
        }

        self::assertNotSame(OutOfStockPolicy::OrderFromSupplier->value, ProductSaleElementsQuery::create()->findPk($pse->getId())->getOutOfStockPolicy());
    }

    public function testOrderingFromTheSupplierIsRefusedOnASaleElementBeingCreated(): void
    {
        $currency = $this->factory->currency();
        $product = $this->factory->product($this->factory->category(), $this->factory->taxRule(), $currency);

        $this->expectException(NoSupplierToOrderFromException::class);
        $this->dispatch((new ProductSaleElementCreateEvent($product, [], $currency->getId()))->setOutOfStockPolicy(OutOfStockPolicy::OrderFromSupplier->value), TheliaEvents::PRODUCT_ADD_PRODUCT_SALE_ELEMENT);
    }

    public function testOrderingFromTheSupplierIsWrittenOnASaleElementWithASupplier(): void
    {
        [$product, $pse, $currency] = $this->productWithASaleElement();
        $supplier = (new Supplier())->setName('Ordered at each sale')->setCurrencyId(Currency::getDefaultCurrency()->getId());
        $supplier->save();
        (new ProductSaleElementsSupplier())->setSupplierId($supplier->getId())->setProductSaleElementsId($pse->getId())->setIsMain(1)->save();

        $this->dispatch($this->updateEventOf($product, $pse, $currency)->setOutOfStockPolicy(OutOfStockPolicy::OrderFromSupplier->value), TheliaEvents::PRODUCT_UPDATE_PRODUCT_SALE_ELEMENT);

        self::assertSame(OutOfStockPolicy::OrderFromSupplier->value, ProductSaleElementsQuery::create()->findPk($pse->getId())->getOutOfStockPolicy());
    }

    public function testASaleElementOrderedFromItsSupplierKeepsItsModeWhenItLosesItsSupplier(): void
    {
        [$product, $pse, $currency] = $this->productWithASaleElement();
        $pse->setOutOfStockPolicy(OutOfStockPolicy::OrderFromSupplier->value)->save();

        $this->dispatch($this->updateEventOf($product, $pse, $currency)->setOutOfStockPolicy(OutOfStockPolicy::OrderFromSupplier->value)->setLowStockThreshold(2.0), TheliaEvents::PRODUCT_UPDATE_PRODUCT_SALE_ELEMENT);

        $reloaded = ProductSaleElementsQuery::create()->findPk($pse->getId());
        self::assertSame(OutOfStockPolicy::OrderFromSupplier->value, $reloaded->getOutOfStockPolicy(), 'Nothing is changed behind the merchant.');
        self::assertSame(2.0, $reloaded->getLowStockThreshold());
    }

    public function testUpdateWritesLeavesAndClearsThePurchasePrice(): void
    {
        [$product, $pse, $currency] = $this->productWithASaleElement();

        $this->dispatch($this->updateEventOf($product, $pse, $currency)->setPurchasePrice(12.5), TheliaEvents::PRODUCT_UPDATE_PRODUCT_SALE_ELEMENT);
        self::assertEquals(12.5, ProductSaleElementsQuery::create()->findPk($pse->getId())->getPurchasePrice());

        $this->dispatch($this->updateEventOf($product, $pse, $currency), TheliaEvents::PRODUCT_UPDATE_PRODUCT_SALE_ELEMENT);
        self::assertEquals(12.5, ProductSaleElementsQuery::create()->findPk($pse->getId())->getPurchasePrice(), 'An event that does not carry the price leaves it alone.');

        $this->dispatch($this->updateEventOf($product, $pse, $currency)->setPurchasePrice(null), TheliaEvents::PRODUCT_UPDATE_PRODUCT_SALE_ELEMENT);
        self::assertNull(ProductSaleElementsQuery::create()->findPk($pse->getId())->getPurchasePrice(), 'Null is not entered, not a cost of zero.');
    }

    public function testUpdateRefusesANegativePurchasePrice(): void
    {
        [$product, $pse, $currency] = $this->productWithASaleElement();
        $pse->setPurchasePrice('4')->save();

        try {
            $this->dispatch($this->updateEventOf($product, $pse, $currency)->setPurchasePrice(-1.0), TheliaEvents::PRODUCT_UPDATE_PRODUCT_SALE_ELEMENT);
            self::fail('A negative purchase price is refused.');
        } catch (\InvalidArgumentException $refusal) {
            self::assertStringContainsString('purchase price', $refusal->getMessage());
        }

        self::assertEquals(4.0, ProductSaleElementsQuery::create()->findPk($pse->getId())->getPurchasePrice());
    }

    public function testUpdateTellsTheListenersWhenTheStockChanges(): void
    {
        [$product, $pse, $currency] = $this->productWithASaleElement();
        $pse->setQuantity(22)->save();
        $received = [];
        $listener = static function (\Thelia\Core\Event\ProductSaleElement\StockLevelChangedEvent $event) use (&$received): void {
            $received[] = $event->getChanges();
        };
        $this->dispatcher->addListener(TheliaEvents::PRODUCT_SALE_ELEMENTS_STOCK_CHANGED, $listener);
        // The transaction this test wraps itself in is not one of a caller: the change is told at once.
        $this->getService(TestCallerTransaction::class)->ignoreTheLevelsOpenOn(Propel::getConnection(ProductSaleElementsTableMap::DATABASE_NAME));

        try {
            $this->dispatch($this->updateEventOf($product, $pse, $currency)->setQuantity(19), TheliaEvents::PRODUCT_UPDATE_PRODUCT_SALE_ELEMENT);
        } finally {
            $this->dispatcher->removeListener(TheliaEvents::PRODUCT_SALE_ELEMENTS_STOCK_CHANGED, $listener);
            $this->getService(TestCallerTransaction::class)->reset();
        }

        self::assertCount(1, $received);
        self::assertSame($pse->getId(), $received[0][0]->productSaleElementsId);
        self::assertSame(22.0, $received[0][0]->previousQuantity);
        self::assertSame(19.0, $received[0][0]->newQuantity);
    }

    public function testUpdateTellsNobodyWhenTheStockStaysWhereItWas(): void
    {
        [$product, $pse, $currency] = $this->productWithASaleElement();
        $pse->setQuantity(22)->save();
        $heard = 0;
        $listener = static function () use (&$heard): void {
            ++$heard;
        };
        $this->dispatcher->addListener(TheliaEvents::PRODUCT_SALE_ELEMENTS_STOCK_CHANGED, $listener);

        try {
            $this->dispatch($this->updateEventOf($product, $pse, $currency)->setQuantity(22), TheliaEvents::PRODUCT_UPDATE_PRODUCT_SALE_ELEMENT);
        } finally {
            $this->dispatcher->removeListener(TheliaEvents::PRODUCT_SALE_ELEMENTS_STOCK_CHANGED, $listener);
        }

        self::assertSame(0, $heard);
    }

    public function testUpdateLeavesTheStockSettingsAloneWhenTheEventDoesNotCarryThem(): void
    {
        [$product, $pse, $currency] = $this->productWithASaleElement();
        $pse->setOutOfStockPolicy(1)->setPreorderLimit(4.0)->setRestockDate(new \DateTime('2027-01-02'))->setLowStockThreshold(3.0)->save();

        $this->dispatch($this->updateEventOf($product, $pse, $currency), TheliaEvents::PRODUCT_UPDATE_PRODUCT_SALE_ELEMENT);

        $reloaded = ProductSaleElementsQuery::create()->findPk($pse->getId());
        self::assertSame(1, $reloaded->getOutOfStockPolicy());
        self::assertSame(4.0, $reloaded->getPreorderLimit());
        self::assertSame('2027-01-02', $reloaded->getRestockDate()->format('Y-m-d'));
        self::assertSame(3.0, $reloaded->getLowStockThreshold());
    }

    public function testUpdateClearsTheStockSettingsSetToNull(): void
    {
        [$product, $pse, $currency] = $this->productWithASaleElement();
        $pse->setOutOfStockPolicy(2)->setPreorderLimit(4.0)->setRestockDate(new \DateTime('2027-01-02'))->setLowStockThreshold(3.0)->save();

        $event = $this->updateEventOf($product, $pse, $currency)
            ->setOutOfStockPolicy(null)
            ->setPreorderLimit(null)
            ->setRestockDate(null)
            ->setLowStockThreshold(null);
        $this->dispatch($event, TheliaEvents::PRODUCT_UPDATE_PRODUCT_SALE_ELEMENT);

        $reloaded = ProductSaleElementsQuery::create()->findPk($pse->getId());
        self::assertSame(0, $reloaded->getOutOfStockPolicy(), 'No policy means the sale is refused at zero.');
        self::assertNull($reloaded->getPreorderLimit());
        self::assertNull($reloaded->getRestockDate());
        self::assertNull($reloaded->getLowStockThreshold());
    }

    public function testCreateWritesTheStockSettingsItCarries(): void
    {
        $currency = $this->factory->currency();
        $product = $this->factory->product($this->factory->category(), $this->factory->taxRule(), $currency);

        $event = (new ProductSaleElementCreateEvent($product, [], $currency->getId()))
            ->setOutOfStockPolicy(1)
            ->setLowStockThreshold(8.0);
        $this->dispatch($event, TheliaEvents::PRODUCT_ADD_PRODUCT_SALE_ELEMENT);

        $created = ProductSaleElementsQuery::create()->findPk($event->getProductSaleElement()->getId());
        self::assertSame(1, $created->getOutOfStockPolicy());
        self::assertSame(8.0, $created->getLowStockThreshold());
        self::assertNull($created->getPreorderLimit());
    }

    public function testCloneCarriesTheStockSettings(): void
    {
        $currency = $this->factory->currency();
        $product = $this->factory->product($this->factory->category(), $this->factory->taxRule(), $currency);
        $product->setLocale('en_US')->setTitle('Cloneable product')->save();
        $pse = ProductSaleElementsQuery::create()->filterByProductId($product->getId())->findOne();
        self::assertNotNull($pse);
        $pse->setOutOfStockPolicy(2)->setPreorderLimit(6.0)->setRestockDate(new \DateTime('2027-05-06'))->setLowStockThreshold(2.0)->save();

        $event = new ProductCloneEvent($product->getRef().'-CLONE', 'en_US', $product);
        $this->dispatch($event, TheliaEvents::PRODUCT_CLONE);

        $clonedPses = ProductSaleElementsQuery::create()->filterByProductId($event->getClonedProduct()->getId())->find();
        self::assertNotCount(0, $clonedPses);

        foreach ($clonedPses as $cloned) {
            self::assertSame(2, $cloned->getOutOfStockPolicy());
            self::assertSame(6.0, $cloned->getPreorderLimit());
            self::assertSame('2027-05-06', $cloned->getRestockDate()->format('Y-m-d'));
            self::assertSame(2.0, $cloned->getLowStockThreshold());
        }
    }

    /**
     * A stock below zero is what the original owes its buyers (sold beyond its stock, or sold
     * and ordered from its supplier): the clone has sold nothing, so it starts at zero instead
     * of ordering at its first sale what the original lacks.
     */
    public function testACloneTakesTheStockOfTheOriginalButNeverItsDebt(): void
    {
        foreach ([[-3.0, 0.0], [4.0, 4.0]] as [$originalStock, $expectedStock]) {
            $product = $this->factory->product($this->factory->category(), $this->factory->taxRule(), $this->factory->currency());
            $product->setLocale('en_US')->setTitle('Cloneable product')->save();
            $pse = ProductSaleElementsQuery::create()->filterByProductId($product->getId())->findOne();
            self::assertNotNull($pse);
            $pse->setQuantity($originalStock)->setOutOfStockPolicy(OutOfStockPolicy::OrderFromSupplier->value)->save();

            $event = new ProductCloneEvent($product->getRef().'-CLONE', 'en_US', $product);
            $this->dispatch($event, TheliaEvents::PRODUCT_CLONE);

            $clonedPse = ProductSaleElementsQuery::create()->filterByProductId($event->getClonedProduct()?->getId())->findOne();
            self::assertNotNull($clonedPse);
            self::assertSame($expectedStock, (float) $clonedPse->getQuantity(), 'Stock of the original: '.$originalStock);
            self::assertSame($originalStock, (float) ProductSaleElementsQuery::create()->findPk($pse->getId())?->getQuantity(), 'The original keeps its own stock.');
        }
    }

    public function testCloneCarriesTheVirtualDocumentOfEachSaleElement(): void
    {
        $currency = $this->factory->currency();
        $product = $this->createVirtualProduct($currency);
        $document = $this->createDocument($product, 'handbook-'.$product->getRef().'.pdf', withFile: true);

        foreach ($this->generateTwoSaleElements($product, $currency) as $salesElement) {
            $salesElement->setVirtualDocument($document->getId());
        }

        $event = new ProductCloneEvent($product->getRef().'-CLONE', 'en_US', $product);
        $this->dispatch($event, TheliaEvents::PRODUCT_CLONE);

        $clonedProduct = $event->getClonedProduct();
        $clonedSaleElements = ProductSaleElementsQuery::create()
            ->filterByProductId($clonedProduct->getId())
            ->find();
        self::assertCount(2, $clonedSaleElements);

        foreach ($clonedSaleElements as $clonedSaleElement) {
            $clonedDocument = $clonedSaleElement->getVirtualDocument();
            self::assertNotNull(
                $clonedDocument,
                'Every cloned sale element must keep the document its virtual product is downloaded from',
            );
            self::assertNotSame(
                $document->getId(),
                $clonedDocument->getId(),
                'The clone must point at its own copy, not at the document of the source product',
            );
            self::assertSame($clonedProduct->getId(), $clonedDocument->getProductId());
        }
    }

    public function testCloneLeavesNoVirtualAssociationWhenTheSourceFileIsMissing(): void
    {
        $currency = $this->factory->currency();
        $product = $this->createVirtualProduct($currency);

        // The association points at a document whose file is absent from the disk, so the
        // cloning process has nothing to copy.
        $document = $this->createDocument($product, 'never-uploaded-'.$product->getRef().'.pdf', withFile: false);

        $defaultSaleElement = ProductSaleElementsQuery::create()
            ->filterByProductId($product->getId())
            ->findOne();
        self::assertNotNull($defaultSaleElement);
        $defaultSaleElement->setVirtualDocument($document->getId());

        $event = new ProductCloneEvent($product->getRef().'-CLONE', 'en_US', $product);
        $this->dispatch($event, TheliaEvents::PRODUCT_CLONE);

        $clonedProduct = $event->getClonedProduct();
        self::assertSame(1, $clonedProduct->getVirtual(), 'The clone keeps the intent of the source product');

        $clonedSaleElements = ProductSaleElementsQuery::create()
            ->filterByProductId($clonedProduct->getId())
            ->find();
        self::assertCount(1, $clonedSaleElements);

        foreach ($clonedSaleElements as $clonedSaleElement) {
            self::assertNull(
                $clonedSaleElement->getVirtualDocument(),
                'A document deleted with the source product must not be handed over to the clone',
            );
        }
    }

    public function testACloneKeepsTheSaleRestrictionsOfItsSource(): void
    {
        $product = $this->factory->product($this->factory->category(), $this->factory->taxRule(), Currency::getDefaultCurrency());
        $product->setLocale('en_US')->setTitle('Sold under restrictions')->save();
        $product->setPriceDisplayMode('on_request')->setGuestCheckoutForbidden(1)->save();
        $pse = ProductSaleElementsQuery::create()->filterByProductId($product->getId())->findOne();
        self::assertNotNull($pse);
        $pse->setVisible(0)->save();
        $destinations = (new DestinationRestriction())->setCode('clone-islands')->setLocale('en_US')->setTitle('Islands');
        $destinations->save();
        (new ProductDestinationRestriction())->setProductId($product->getId())->setDestinationRestrictionId($destinations->getId())->save();
        $group = $this->factory->customerGroup();
        (new CatalogRestriction())->setCustomerGroupId($group->getId())->setProductId($product->getId())->setMode('deny')->save();

        $event = new ProductCloneEvent($product->getRef().'-CLONE', 'en_US', $product);
        $this->dispatch($event, TheliaEvents::PRODUCT_CLONE);

        ProductTableMap::clearInstancePool();
        ProductSaleElementsTableMap::clearInstancePool();
        $clone = ProductQuery::create()->findPk($event->getClonedProduct()?->getId());
        self::assertNotNull($clone);
        self::assertSame('on_request', $clone->getPriceDisplayMode());
        self::assertSame(1, $clone->getGuestCheckoutForbidden());
        self::assertFalse((bool) ProductSaleElementsQuery::create()->filterByProductId($clone->getId())->findOne()?->getVisible());
        self::assertSame(
            [(int) $destinations->getId()],
            array_map(intval(...), ProductDestinationRestrictionQuery::create()->filterByProductId($clone->getId())->select('DestinationRestrictionId')->find()->getData()),
        );
        $rules = CatalogRestrictionQuery::create()->filterByProductId($clone->getId())->find();
        self::assertCount(1, $rules);
        self::assertSame([(int) $group->getId(), 'deny'], [(int) $rules->getFirst()->getCustomerGroupId(), $rules->getFirst()->getMode()]);
    }

    public function testCombinationsGeneratedOnSaleWithoutASalePriceAreSoldAtTheirPrice(): void
    {
        $product = $this->factory->product($this->factory->category(), $this->factory->taxRule(), Currency::getDefaultCurrency());
        $value = $this->factory->attributeAv($this->factory->attribute());
        $event = new ProductCombinationGenerationEvent($product, Currency::getDefaultCurrency()->getId(), [[$value->getId()]]);
        $event->setPrice(25.0)->setWeight(0.0)->setQuantity(5)->setOnsale(true)->setIsnew(false)->setEanCode('');

        $this->dispatch($event, TheliaEvents::PRODUCT_COMBINATION_GENERATION);

        $combination = ProductSaleElementsQuery::create()->filterByProductId($product->getId())->findOne();
        self::assertSame(1, (int) $combination?->getPromo());
        self::assertSame(25.0, $this->salePriceOf((int) $combination->getId()));
    }

    #[DataProvider('storedSalePrices')]
    public function testACombinationPutOnSaleWithoutASalePriceIsSoldAtItsPrice(bool $onSale, string $storedSalePrice, float $expected): void
    {
        $product = $this->factory->product($this->factory->category(), $this->factory->taxRule(), Currency::getDefaultCurrency());
        $combination = $this->factory->productSaleElement($product);
        $combination->setPromo((int) $onSale)->save();
        $this->factory->productPrice($combination, Currency::getDefaultCurrency(), ['price' => '25.000000'])->setPromoPrice($storedSalePrice)->save();
        $event = (new ProductSaleElementUpdateEvent($product, $combination->getId()))
            ->setReference('ON-SALE')->setPrice(25.0)->setSalePrice(0.0)->setCurrencyId(Currency::getDefaultCurrency()->getId())
            ->setWeight(0.0)->setQuantity(10)->setOnsale(1)->setIsnew(0)->setIsdefault(false)->setEanCode('')
            ->setTaxRuleId((int) $product->getTaxRuleId())->setFromDefaultCurrency(0);

        $this->dispatch($event, TheliaEvents::PRODUCT_UPDATE_PRODUCT_SALE_ELEMENT);

        self::assertSame($expected, $this->salePriceOf((int) $combination->getId()));
    }

    /**
     * @return iterable<string, array{bool, string, float}>
     */
    public static function storedSalePrices(): iterable
    {
        yield 'none stored' => [false, '0.000000', 25.0];
        yield 'one stored' => [true, '20.000000', 25.0];
        yield 'given away by an operation at 100 %' => [true, '0.000000', 0.0];
    }

    private function salePriceOf(int $productSaleElementsId): float
    {
        ProductPriceTableMap::clearInstancePool();

        return (float) ProductPriceQuery::create()->filterByProductSaleElementsId($productSaleElementsId)->findOneByCurrencyId(Currency::getDefaultCurrency()->getId())?->getPromoPrice();
    }

    public function testACloneKeepsThePricesOfEveryCurrency(): void
    {
        $product = $this->factory->product($this->factory->category(), $this->factory->taxRule(), Currency::getDefaultCurrency());
        $product->setLocale('en_US')->setTitle('Priced in three currencies')->save();
        $pse = ProductSaleElementsQuery::create()->filterByProductId($product->getId())->findOne();
        self::assertNotNull($pse);
        $own = $this->factory->currency(['code' => 'QQA', 'symbol' => 'Q', 'rate' => 2.0]);
        $this->priceRow($pse->getId(), $own, '33.000000', '22.000000', 0);
        $following = $this->factory->currency(['code' => 'QQB', 'symbol' => 'R', 'rate' => 3.0]);
        $this->priceRow($pse->getId(), $following, '0.000000', '0.000000', 1);

        $event = new ProductCloneEvent($product->getRef().'-CLONE', 'en_US', $product);
        $this->dispatch($event, TheliaEvents::PRODUCT_CLONE);

        self::assertSame($this->priceRowsOf($product), $this->priceRowsOf($event->getClonedProduct()));
    }

    public function testACloneOfACombinationOfferedInEveryCurrencyIsOfferedInEachOfThem(): void
    {
        $product = $this->factory->product($this->factory->category(), $this->factory->taxRule(), Currency::getDefaultCurrency());
        $product->setLocale('en_US')->setTitle('Offered in two currencies')->save();
        $pse = ProductSaleElementsQuery::create()->filterByProductId($product->getId())->findOne();
        self::assertNotNull($pse);
        $own = $this->factory->currency(['code' => 'QQD', 'symbol' => 'T', 'rate' => 2.0]);
        $this->priceRow($pse->getId(), $own, '22.000000', '22.000000', 0);
        foreach (ProductPriceQuery::create()->filterByProductSaleElementsId($pse->getId())->find() as $price) {
            $price->setPromoPrice('0.000000')->save();
        }

        $event = new ProductCloneEvent($product->getRef().'-CLONE', 'en_US', $product);
        $this->dispatch($event, TheliaEvents::PRODUCT_CLONE);

        self::assertSame(['0.000000', '0.000000'], array_column($this->priceRowsOf($product), 2), 'Control: the original is offered.');
        self::assertSame($this->priceRowsOf($product), $this->priceRowsOf($event->getClonedProduct()));
    }

    public function testACloneIsPricedWhenTheDefaultCurrencyIsNotTheFirst(): void
    {
        $former = Currency::getDefaultCurrency();
        $default = $this->factory->currency(['code' => 'QQC', 'symbol' => 'S', 'rate' => 1.0]);
        $former->setByDefault(0)->save();
        $default->setByDefault(1)->save();
        Currency::resetDefaultCurrencyCache();

        try {
            $product = $this->factory->product($this->factory->category(), $this->factory->taxRule(), $default, ['basePrice' => 50.0]);
            $product->setLocale('en_US')->setTitle('Priced in the new default currency')->save();
            $pse = ProductSaleElementsQuery::create()->filterByProductId($product->getId())->findOne();
            self::assertNotNull($pse);
            $this->priceRow($pse->getId(), $former, '0.000000', '0.000000', 1);

            $event = new ProductCloneEvent($product->getRef().'-CLONE', 'en_US', $product);
            $this->dispatch($event, TheliaEvents::PRODUCT_CLONE);

            self::assertSame($this->priceRowsOf($product), $this->priceRowsOf($event->getClonedProduct()));
        } finally {
            Currency::resetDefaultCurrencyCache();
        }
    }

    private function priceRow(int $productSaleElementsId, Currency $currency, string $price, string $promoPrice, int $fromDefaultCurrency): void
    {
        (new ProductPrice())
            ->setProductSaleElementsId($productSaleElementsId)
            ->setCurrencyId($currency->getId())
            ->setPrice($price)
            ->setPromoPrice($promoPrice)
            ->setFromDefaultCurrency($fromDefaultCurrency)
            ->save();
    }

    /**
     * @return list<array{int, string, string, int}> currency, price, sale price and following flag of the default combination
     */
    private function priceRowsOf(?Product $product): array
    {
        self::assertNotNull($product);
        ProductSaleElementsTableMap::clearInstancePool();
        ProductPriceTableMap::clearInstancePool();
        $pse = ProductSaleElementsQuery::create()->filterByProductId($product->getId())->filterByIsDefault(1)->findOne();
        self::assertNotNull($pse);

        return array_map(
            static fn (ProductPrice $row): array => [(int) $row->getCurrencyId(), (string) $row->getPrice(), (string) $row->getPromoPrice(), (int) $row->getFromDefaultCurrency()],
            iterator_to_array(ProductPriceQuery::create()->filterByProductSaleElementsId($pse->getId())->orderByCurrencyId()->find(), false),
        );
    }

    private function createVirtualProduct(Currency $currency): Product
    {
        $product = $this->factory->product(
            $this->factory->category(),
            $this->factory->taxRule(),
            $currency,
        );

        // cloneProduct() reads the source i18n row, which the fixture does not create.
        $product
            ->setLocale('en_US')
            ->setTitle('Digital handbook')
            ->setVirtual(1)
            ->save();

        return $product;
    }

    private function createDocument(Product $product, string $fileName, bool $withFile): ProductDocument
    {
        $document = new ProductDocument();
        $document
            ->setProductId($product->getId())
            ->setFile($fileName)
            // Virtual documents are the hidden ones.
            ->setVisible(0)
            ->setPosition(1)
            ->save();

        $this->rememberDocumentUploadDir($document);

        if ($withFile) {
            if (!is_dir($this->documentUploadDir)) {
                mkdir($this->documentUploadDir, 0o775, true);
            }
            file_put_contents($this->documentUploadDir.\DIRECTORY_SEPARATOR.$fileName, '%PDF-1.4 test document');
        }

        return $document;
    }

    /**
     * Replaces the default sale element with two combinations, the way a merchant
     * declining a virtual product would.
     *
     * @return list<\Thelia\Model\ProductSaleElements>
     */
    private function generateTwoSaleElements(Product $product, Currency $currency): array
    {
        $attribute = $this->factory->attribute();
        $firstValue = $this->factory->attributeAv($attribute);
        $secondValue = $this->factory->attributeAv($attribute);

        $event = new ProductCombinationGenerationEvent(
            $product,
            $currency->getId(),
            [[$firstValue->getId()], [$secondValue->getId()]],
        );
        $event
            ->setPrice(10.0)
            ->setSalePrice(8.0)
            ->setWeight(0.0)
            ->setQuantity(5)
            ->setOnsale(false)
            ->setIsnew(false)
            ->setEanCode('');

        $this->dispatch($event, TheliaEvents::PRODUCT_COMBINATION_GENERATION);

        return iterator_to_array(
            ProductSaleElementsQuery::create()->filterByProductId($product->getId())->find(),
        );
    }

    private function rememberDocumentUploadDir(ProductDocument $document): void
    {
        if (null !== $this->documentUploadDir) {
            return;
        }

        $this->documentUploadDir = $document->getUploadDir();
        $this->preexistingDocumentFiles = $this->documentFiles();
    }

    /**
     * @return list<string>
     */
    private function documentFiles(): array
    {
        return array_values(glob($this->documentUploadDir.\DIRECTORY_SEPARATOR.'*') ?: []);
    }

    /**
     * @return array{0: Product, 1: \Thelia\Model\ProductSaleElements, 2: Currency}
     */
    private function productWithASaleElement(): array
    {
        $currency = $this->factory->currency();
        $product = $this->factory->product($this->factory->category(), $this->factory->taxRule(), $currency);

        return [$product, $this->factory->productSaleElement($product), $currency];
    }

    private function updateEventOf(Product $product, \Thelia\Model\ProductSaleElements $pse, Currency $currency): ProductSaleElementUpdateEvent
    {
        return (new ProductSaleElementUpdateEvent($product, $pse->getId()))
            ->setReference($pse->getRef())
            ->setQuantity(5)
            ->setWeight(1.0)
            ->setOnsale(0)
            ->setIsnew(0)
            ->setIsdefault(true)
            ->setEanCode(null)
            ->setTaxRuleId($product->getTaxRuleId())
            ->setCurrencyId($currency->getId())
            ->setFromDefaultCurrency(0)
            ->setPrice(10.0)
            ->setSalePrice(0.0);
    }
}
