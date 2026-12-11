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

use Thelia\Domain\Purchasing\Supplier\OrderingSupplierResolver;
use Thelia\Test\IntegrationTestCase;

final class OrderingSupplierResolverTest extends IntegrationTestCase
{
    use PurchasingFixtures;

    private OrderingSupplierResolver $resolver;

    protected function setUp(): void
    {
        parent::setUp();
        $this->resolver = new OrderingSupplierResolver();
    }

    public function testTheMainSupplierIsTheOrderingOne(): void
    {
        [$saleElements] = $this->saleElements($this->createFixtureFactory());
        $this->link($this->supplier(), $saleElements, ['position' => 0]);
        $main = $this->link($this->supplier(), $saleElements, ['isMain' => 1, 'position' => 1]);

        self::assertSame($main->getId(), $this->resolver->forSaleElement($saleElements->getId())?->getId());
    }

    public function testAnInactiveMainSupplierHandsOverToTheNextLinkByPosition(): void
    {
        [$saleElements] = $this->saleElements($this->createFixtureFactory());
        $this->link($this->supplier(['active' => 0]), $saleElements, ['isMain' => 1, 'position' => 0]);
        $third = $this->link($this->supplier(), $saleElements, ['position' => 2]);
        $second = $this->link($this->supplier(), $saleElements, ['position' => 1]);

        self::assertSame($second->getId(), $this->resolver->forSaleElement($saleElements->getId())?->getId());
        self::assertNotSame($third->getId(), $second->getId());
    }

    public function testALinkNoLongerOrderedFromIsSkipped(): void
    {
        [$saleElements] = $this->saleElements($this->createFixtureFactory());
        $this->link($this->supplier(), $saleElements, ['isMain' => 1, 'doNotReorder' => 1]);
        $next = $this->link($this->supplier(), $saleElements, ['position' => 1]);

        self::assertSame($next->getId(), $this->resolver->forSaleElement($saleElements->getId())?->getId());
    }

    public function testNoUsableLinkMeansNoSupplier(): void
    {
        [$linked, $alone] = $this->saleElements($this->createFixtureFactory(), 2);
        $this->link($this->supplier(['active' => 0]), $linked, ['isMain' => 1]);

        $resolved = $this->resolver->forSaleElements([$linked->getId(), $alone->getId()]);

        self::assertSame([], $resolved);
        self::assertNull($this->resolver->forSaleElement($alone->getId()));
    }

    public function testSeveralSaleElementsAreResolvedTogether(): void
    {
        [$first, $second] = $this->saleElements($this->createFixtureFactory(), 2);
        $supplier = $this->supplier();
        $firstLink = $this->link($supplier, $first, ['isMain' => 1]);
        $secondLink = $this->link($supplier, $second, ['isMain' => 1]);

        $resolved = $this->resolver->forSaleElements([$first->getId(), $second->getId()]);

        self::assertSame($firstLink->getId(), $resolved[$first->getId()]->getId());
        self::assertSame($secondLink->getId(), $resolved[$second->getId()]->getId());
        self::assertSame($supplier->getName(), $resolved[$first->getId()]->getSupplier()?->getName());
    }
}
