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

use Symfony\Component\EventDispatcher\EventDispatcher;
use Thelia\Domain\Purchasing\Event\SupplierLinksChangedEvent;
use Thelia\Domain\Purchasing\Exception\InvalidSupplierDataException;
use Thelia\Domain\Purchasing\Exception\SupplierAlreadyLinkedException;
use Thelia\Domain\Purchasing\Supplier\SupplierLinkData;
use Thelia\Domain\Purchasing\Supplier\SupplierLinkService;
use Thelia\Model\ProductSaleElementsQuery;
use Thelia\Model\ProductSaleElementsSupplier;
use Thelia\Model\ProductSaleElementsSupplierQuery;
use Thelia\Test\IntegrationTestCase;

final class SupplierLinkServiceTest extends IntegrationTestCase
{
    use PurchasingFixtures;

    private SupplierLinkService $service;

    /** @var list<SupplierLinksChangedEvent> */
    private array $events = [];

    protected function setUp(): void
    {
        parent::setUp();

        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(SupplierLinksChangedEvent::class, function (SupplierLinksChangedEvent $event): void {
            $this->events[] = $event;
        });

        $this->service = new SupplierLinkService($dispatcher);
    }

    public function testTheFirstLinkedSupplierBecomesTheMainOne(): void
    {
        [$saleElements] = $this->saleElements($this->createFixtureFactory());

        $first = $this->service->attach($this->supplier()->getId(), $saleElements->getId(), new SupplierLinkData(supplierRef: 'TS-BLK-M', price: '4.5'));
        $second = $this->service->attach($this->supplier()->getId(), $saleElements->getId(), new SupplierLinkData());

        self::assertSame(1, (int) $first->getIsMain());
        self::assertSame(0, (int) $second->getIsMain());
        self::assertSame('4.500000', $first->getPrice());
        self::assertSame([$saleElements->getId()], $this->events[0]->getProductSaleElementsIds());
        self::assertSame(1, $this->mainCount($saleElements->getId()));
    }

    public function testAttachingTheSameSupplierTwiceIsRefusedAndKeepsTheLink(): void
    {
        [$saleElements] = $this->saleElements($this->createFixtureFactory());
        $supplier = $this->supplier();

        $first = $this->service->attach($supplier->getId(), $saleElements->getId(), new SupplierLinkData(supplierRef: 'REF-1', price: '4', leadTimeDays: 3));

        try {
            $this->service->attach($supplier->getId(), $saleElements->getId(), new SupplierLinkData());
            self::fail('The second attach must be refused.');
        } catch (SupplierAlreadyLinkedException) {
        }

        $stored = ProductSaleElementsSupplierQuery::create()->findPk($first->getId());
        self::assertSame(1, ProductSaleElementsSupplierQuery::create()->filterByProductSaleElementsId($saleElements->getId())->count());
        self::assertSame('REF-1', $stored?->getSupplierRef());
        self::assertSame('4.000000', $stored?->getPrice());
        self::assertSame(3, (int) $stored?->getLeadTimeDays());
    }

    public function testAttachOrUpdateUpdatesTheExistingLink(): void
    {
        [$saleElements] = $this->saleElements($this->createFixtureFactory());
        $supplier = $this->supplier();

        $first = $this->service->attach($supplier->getId(), $saleElements->getId(), new SupplierLinkData(price: '4'));
        $again = $this->service->attachOrUpdate($supplier->getId(), $saleElements->getId(), new SupplierLinkData(price: '5'));

        self::assertSame($first->getId(), $again->getId());
        self::assertSame(1, ProductSaleElementsSupplierQuery::create()->filterByProductSaleElementsId($saleElements->getId())->count());
        self::assertSame('5.000000', ProductSaleElementsSupplierQuery::create()->findPk($first->getId())?->getPrice());
    }

    public function testMakingAnotherSupplierMainLeavesOnlyOneMain(): void
    {
        [$saleElements] = $this->saleElements($this->createFixtureFactory());
        $first = $this->service->attach($this->supplier()->getId(), $saleElements->getId(), new SupplierLinkData());
        $second = $this->service->attach($this->supplier()->getId(), $saleElements->getId(), new SupplierLinkData());

        $this->service->makeMain($second->getId());

        self::assertSame(1, $this->mainCount($saleElements->getId()));
        self::assertSame(0, (int) ProductSaleElementsSupplierQuery::create()->findPk($first->getId())?->getIsMain());
        self::assertSame(1, (int) ProductSaleElementsSupplierQuery::create()->findPk($second->getId())?->getIsMain());
    }

    public function testMakingMainRepairsTwoMainsWrittenAroundTheService(): void
    {
        [$saleElements] = $this->saleElements($this->createFixtureFactory());
        $this->link($this->supplier(), $saleElements, ['isMain' => 1]);
        $other = $this->link($this->supplier(), $saleElements, ['isMain' => 1]);

        $this->service->makeMain($other->getId());

        self::assertSame(1, $this->mainCount($saleElements->getId()));
    }

    public function testDetachingTheMainSupplierHandsOverToTheNextLink(): void
    {
        [$saleElements] = $this->saleElements($this->createFixtureFactory());
        $main = $this->service->attach($this->supplier()->getId(), $saleElements->getId(), new SupplierLinkData());
        $next = $this->service->attach($this->supplier()->getId(), $saleElements->getId(), new SupplierLinkData());

        $this->service->detach($main->getId());

        self::assertNull(ProductSaleElementsSupplierQuery::create()->findPk($main->getId()));
        self::assertSame(1, (int) ProductSaleElementsSupplierQuery::create()->findPk($next->getId())?->getIsMain());
    }

    public function testDetachingTheLastSupplierNamesTheCombinationOrderedAtEachSaleThatIsLeftWithNone(): void
    {
        [$atEachSale, $stocked] = $this->saleElements($this->createFixtureFactory(), 2);
        $atEachSale->setOutOfStockPolicy(\Thelia\Domain\Catalog\Stock\OutOfStockPolicy::OrderFromSupplier->value)->save($this->getPropelConnection());
        $first = $this->service->attach($this->supplier()->getId(), $atEachSale->getId(), new SupplierLinkData());
        $second = $this->service->attach($this->supplier()->getId(), $atEachSale->getId(), new SupplierLinkData());
        $only = $this->service->attach($this->supplier()->getId(), $stocked->getId(), new SupplierLinkData());

        self::assertSame([], $this->service->detach($first->getId()), 'another supplier is left');
        self::assertSame([], $this->service->detach($only->getId()), 'a combination kept in stock needs no supplier');
        self::assertSame([(string) $atEachSale->getRef()], $this->service->detach($second->getId()));
    }

    public function testAPackAndAMinimumCarryNoMoreDecimalsThanTheCombination(): void
    {
        [$saleElements, $byMeasure] = $this->saleElements($this->createFixtureFactory(), 2);
        $byMeasure->setQuantityDecimals(2)->save($this->getPropelConnection());
        $supplier = $this->supplier();
        $link = $this->service->attach($supplier->getId(), $saleElements->getId(), new SupplierLinkData(packQuantity: 6.0));

        foreach (['packQuantity' => new SupplierLinkData(packQuantity: 2.5), 'minimumQuantity' => new SupplierLinkData(minimumQuantity: 2.5)] as $field => $data) {
            foreach (['an edit' => fn (): ProductSaleElementsSupplier => $this->service->update($link->getId(), $data), 'an import' => fn (): ProductSaleElementsSupplier => $this->service->attachOrUpdate($supplier->getId(), $saleElements->getId(), $data)] as $case => $gesture) {
                try {
                    $gesture();
                    self::fail($case.': '.$field.' of two and a half pieces was accepted.');
                } catch (InvalidSupplierDataException $refused) {
                    self::assertStringContainsString('more decimals than the combination is sold with', $refused->getMessage());
                }
            }
        }

        self::assertSame(0.25, (float) $this->service->attach($supplier->getId(), $byMeasure->getId(), new SupplierLinkData(packQuantity: 0.25))->getPackQuantity());

        // Entered before the combination was sold by the piece: written back as it is.
        $link->setPackQuantity(2.5)->save($this->getPropelConnection());
        self::assertSame(2.5, (float) $this->service->update($link->getId(), new SupplierLinkData(packQuantity: 2.5, leadTimeDays: 4))->getPackQuantity());
    }

    public function testCopyingPutsNoFractionalPackOnACombinationSoldByThePiece(): void
    {
        [$byMeasure, $byPiece] = $this->saleElements($this->createFixtureFactory(), 2);
        $byMeasure->setQuantityDecimals(2)->save($this->getPropelConnection());
        $link = $this->service->attach($this->supplier()->getId(), $byMeasure->getId(), new SupplierLinkData(packQuantity: 2.5));

        try {
            $this->service->copyToSiblings((int) $link->getId());
            self::fail('A combination sold by the piece takes no pack of 2.5.');
        } catch (InvalidSupplierDataException $refusal) {
            self::assertSame('A pack cannot carry more decimals than the combination is sold with.', $refusal->getMessage());
        }

        self::assertSame(0, ProductSaleElementsSupplierQuery::create()->filterByProductSaleElementsId($byPiece->getId())->count());
    }

    public function testALinkIsCopiedOntoTheEightSizesOfATShirt(): void
    {
        $sizes = $this->saleElements($this->createFixtureFactory(), 8);
        $supplier = $this->supplier();
        $link = $this->service->attach($supplier->getId(), $sizes[0]->getId(), new SupplierLinkData(supplierRef: 'TS-BLK', price: '4.5', packQuantity: 6.0, minimumQuantity: 12.0, leadTimeDays: 5));

        $copied = $this->service->copyToSiblings($link->getId());

        self::assertSame(7, $copied);

        foreach ($sizes as $size) {
            $sizeLink = ProductSaleElementsSupplierQuery::create()->filterBySupplierId($supplier->getId())->findOneByProductSaleElementsId($size->getId());
            self::assertNotNull($sizeLink);
            self::assertSame('TS-BLK', $sizeLink->getSupplierRef());
            self::assertSame('4.500000', $sizeLink->getPrice());
            self::assertSame(6.0, (float) $sizeLink->getPackQuantity());
            self::assertSame(12.0, (float) $sizeLink->getMinimumQuantity());
            self::assertSame(5, (int) $sizeLink->getLeadTimeDays());
            self::assertSame(1, (int) $sizeLink->getIsMain());
        }

        self::assertCount(8, end($this->events)->getProductSaleElementsIds());
    }

    public function testCopyingNeverOverwritesTheLinkOfAnotherSupplier(): void
    {
        [$source, $sibling] = $this->saleElements($this->createFixtureFactory(), 2);
        $other = $this->supplier();
        $otherLink = $this->service->attach($other->getId(), $sibling->getId(), new SupplierLinkData(supplierRef: 'OTHER', price: '9'));
        $supplier = $this->supplier();
        $link = $this->service->attach($supplier->getId(), $source->getId(), new SupplierLinkData(supplierRef: 'MINE', price: '4'));

        $this->service->copyToSiblings($link->getId());

        $otherStored = ProductSaleElementsSupplierQuery::create()->findPk($otherLink->getId());
        self::assertSame('OTHER', $otherStored?->getSupplierRef());
        self::assertSame('9.000000', $otherStored?->getPrice());
        self::assertSame(1, (int) $otherStored?->getIsMain());

        $sameSupplierOnSibling = ProductSaleElementsSupplierQuery::create()->filterBySupplierId($supplier->getId())->findOneByProductSaleElementsId($sibling->getId());
        self::assertSame(0, (int) $sameSupplierOnSibling?->getIsMain());
        self::assertSame(1, $this->mainCount($sibling->getId()));
    }

    public function testCopyingKeepsTheReferenceASiblingAlreadyHasAtTheSupplier(): void
    {
        [$source, $sibling] = $this->saleElements($this->createFixtureFactory(), 2);
        $supplier = $this->supplier();
        $this->service->attach($supplier->getId(), $sibling->getId(), new SupplierLinkData(supplierRef: 'TS-L', price: '1'));
        $link = $this->service->attach($supplier->getId(), $source->getId(), new SupplierLinkData(supplierRef: 'TS-M', price: '4'));

        $this->service->copyToSiblings($link->getId());

        $siblingLink = ProductSaleElementsSupplierQuery::create()->filterBySupplierId($supplier->getId())->findOneByProductSaleElementsId($sibling->getId());
        self::assertSame('TS-L', $siblingLink?->getSupplierRef());
        self::assertSame('4.000000', $siblingLink?->getPrice());
    }

    public function testCopyingWithoutThePriceKeepsThePricesOfTheSiblings(): void
    {
        [$source, $priced, $unlinked] = $this->saleElements($this->createFixtureFactory(), 3);
        $supplier = $this->supplier();
        $this->service->attach($supplier->getId(), $priced->getId(), new SupplierLinkData(price: '7'));
        $link = $this->service->attach($supplier->getId(), $source->getId(), new SupplierLinkData(supplierRef: 'REF', price: '4', packQuantity: 6.0));

        $this->service->copyToSiblings($link->getId(), false);

        $query = static fn (int $id) => ProductSaleElementsSupplierQuery::create()->filterBySupplierId($supplier->getId())->findOneByProductSaleElementsId($id);
        self::assertSame('7.000000', $query($priced->getId())?->getPrice(), 'The stored price stays.');
        self::assertNull($query($unlinked->getId())?->getPrice(), 'A new link gets no price.');
        self::assertSame(6.0, (float) $query($unlinked->getId())?->getPackQuantity(), 'The other values are copied.');
    }

    public function testAnInactiveSupplierGetsNoNewLinkButKeepsItsOwn(): void
    {
        [$linked, $other] = $this->saleElements($this->createFixtureFactory(), 2);
        $supplier = $this->supplier();
        $link = $this->service->attach($supplier->getId(), $linked->getId(), new SupplierLinkData(price: '3'));
        $supplier->setActive(0)->save($this->getPropelConnection());

        $updated = $this->service->update($link->getId(), new SupplierLinkData(price: '4'));
        self::assertSame($link->getId(), $updated->getId(), 'Its existing link is still updated.');

        try {
            $this->service->attach($supplier->getId(), $other->getId(), new SupplierLinkData());
            self::fail('A new link to an inactive supplier should be refused.');
        } catch (InvalidSupplierDataException $refusal) {
            self::assertSame('supplierId', $refusal->getField());
        }

        try {
            $this->service->copyToSiblings($link->getId());
            self::fail('Copying the link of an inactive supplier should be refused.');
        } catch (InvalidSupplierDataException) {
        }

        self::assertSame(0, ProductSaleElementsSupplierQuery::create()->filterByProductSaleElementsId($other->getId())->count());
    }

    public function testDeletingASaleElementTakesItsLinks(): void
    {
        [$saleElements] = $this->saleElements($this->createFixtureFactory(), 2);
        $link = $this->service->attach($this->supplier()->getId(), $saleElements->getId(), new SupplierLinkData(price: '3'));

        ProductSaleElementsQuery::create()->filterById($saleElements->getId())->delete($this->getPropelConnection());

        self::assertNull(ProductSaleElementsSupplierQuery::create()->findPk($link->getId()));
    }

    public function testAnEmptyPackIsRefused(): void
    {
        [$saleElements] = $this->saleElements($this->createFixtureFactory());

        $this->expectException(InvalidSupplierDataException::class);

        $this->service->attach($this->supplier()->getId(), $saleElements->getId(), new SupplierLinkData(packQuantity: 0.0));
    }

    private function mainCount(int $productSaleElementsId): int
    {
        return ProductSaleElementsSupplierQuery::create()
            ->filterByProductSaleElementsId($productSaleElementsId)
            ->filterByIsMain(1)
            ->count();
    }
}
