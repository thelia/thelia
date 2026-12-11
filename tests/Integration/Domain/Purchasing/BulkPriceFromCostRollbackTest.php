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
use Thelia\Action\ProductSaleElement;
use Thelia\Core\Event\ProductSaleElement\ProductSaleElementUpdateEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Domain\Pricing\CurrencyConverter;
use Thelia\Domain\Purchasing\Cost\ReferenceCostProvider;
use Thelia\Domain\Purchasing\Enum\PriceMode;
use Thelia\Domain\Purchasing\Margin\BulkPriceFromCost;
use Thelia\Domain\Purchasing\Margin\PriceTarget;
use Thelia\Model\Category;
use Thelia\Model\Currency;
use Thelia\Model\Product;
use Thelia\Model\ProductPriceQuery;
use Thelia\Model\ProductSaleElementsSupplierQuery;
use Thelia\Model\SupplierQuery;
use Thelia\Model\TaxRule;
use Thelia\Test\IntegrationTestCase;

/**
 * The all-or-nothing of a bulk pricing needs a real transaction: the usual test wrapper keeps
 * one open around the test, and a rollback inside it only counts down. So this test commits
 * its rows and removes them itself.
 */
final class BulkPriceFromCostRollbackTest extends IntegrationTestCase
{
    use PurchasingFixtures;

    protected bool $useTransaction = false;

    /** @var list<Product> */
    private array $products = [];

    /** @var list<int> */
    private array $supplierIds = [];

    /** The category and the tax rule of the products: committed too, so a later test does not see them. */
    private ?Category $category = null;

    private ?TaxRule $taxRule = null;

    protected function tearDown(): void
    {
        foreach ($this->products as $product) {
            ProductSaleElementsSupplierQuery::create()->filterByProductSaleElementsId($product->getDefaultSaleElements()->getId())->delete();
            $product->delete();
        }
        SupplierQuery::create()->filterById($this->supplierIds)->delete();
        $this->category?->delete();
        $this->taxRule?->delete();

        parent::tearDown();
    }

    public function testAFailedWriteCancelsTheWholeBatch(): void
    {
        $factory = $this->createFixtureFactory();
        $category = $this->category = $factory->category();
        $taxRule = $this->taxRule = $factory->taxRule(['isDefault' => false]);
        $seen = 0;

        for ($i = 0; $i < 3; ++$i) {
            $product = $factory->product($category, $taxRule, Currency::getDefaultCurrency(), ['basePrice' => 10.0, 'ref' => 'BULK-'.uniqid('', false)]);
            $this->products[] = $product;
            $supplier = $this->supplier();
            $this->supplierIds[] = $supplier->getId();
            $this->link($supplier, $product->getDefaultSaleElements(), ['price' => '10', 'isMain' => 1]);
        }

        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(TheliaEvents::PRODUCT_UPDATE_PRODUCT_SALE_ELEMENT, static function (ProductSaleElementUpdateEvent $event) use (&$seen): void {
            if (3 === ++$seen) {
                throw new \RuntimeException('a module refuses the third write');
            }
        }, 1000);
        $dispatcher->addListener(TheliaEvents::PRODUCT_UPDATE_PRODUCT_SALE_ELEMENT, [$this->getService(ProductSaleElement::class), 'update'], 128);
        $bulk = new BulkPriceFromCost(new ReferenceCostProvider(new CurrencyConverter(), false), $dispatcher);
        $preview = $bulk->preview(array_map(static fn (Product $product): int => (int) $product->getId(), $this->products), new PriceTarget(PriceMode::Coefficient, '3'));

        try {
            $bulk->apply($preview);
            self::fail('The refusal must go up.');
        } catch (\RuntimeException $exception) {
            self::assertSame('a module refuses the third write', $exception->getMessage());
        }

        self::assertSame(3, $seen);

        foreach ($this->products as $product) {
            $price = ProductPriceQuery::create()
                ->filterByProductSaleElementsId($product->getDefaultSaleElements()->getId())
                ->filterByCurrencyId(Currency::getDefaultCurrency()->getId())
                ->findOne();
            self::assertSame('10.000000', $price->getPrice(), 'the two writes before the refusal are rolled back');
        }
    }
}
