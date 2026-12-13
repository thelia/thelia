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

use Propel\Runtime\Connection\ConnectionFactory;
use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Connection\ConnectionManagerSingle;
use Propel\Runtime\Propel;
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
use Thelia\Model\Map\ProductSaleElementsTableMap;
use Thelia\Model\Product;
use Thelia\Model\ProductPriceQuery;
use Thelia\Model\ProductSaleElementsSupplierQuery;
use Thelia\Model\SupplierQuery;
use Thelia\Model\TaxRule;
use Thelia\Test\IntegrationTestCase;

/**
 * A sale paid while the prices are applied: its stock decrement, written by another request,
 * must survive the update of the combination. The other request is a second connection, so
 * the rows are committed, outside the usual test transaction, and removed by hand. The shop
 * connection reads committed rows (READ COMMITTED, as some database servers are set), where
 * a stock read before the sale and written back after it would undo the sale.
 */
final class BulkPriceFromCostConcurrentSaleTest extends IntegrationTestCase
{
    use PurchasingFixtures;

    /** Lock wait timeout (MariaDB) and NOWAIT refusal (MySQL 8). */
    private const array LOCK_REFUSED_ERROR_CODES = [1205, 3572];

    protected bool $useTransaction = false;

    private ?Product $product = null;

    private ?int $supplierId = null;

    private ?Category $category = null;

    private ?TaxRule $taxRule = null;

    private ?ConnectionInterface $otherRequest = null;

    protected function tearDown(): void
    {
        Propel::getWriteConnection(ProductSaleElementsTableMap::DATABASE_NAME)->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $this->otherRequest = null;

        if (null !== $this->product) {
            ProductSaleElementsSupplierQuery::create()->filterByProductSaleElementsId($this->product->getDefaultSaleElements()->getId())->delete();
            $this->product->delete();
        }

        if (null !== $this->supplierId) {
            SupplierQuery::create()->filterById($this->supplierId)->delete();
        }

        $this->category?->delete();
        $this->taxRule?->delete();

        parent::tearDown();
    }

    public function testASalePaidWhileThePricesAreAppliedKeepsItsStockDecrement(): void
    {
        $factory = $this->createFixtureFactory();
        $this->category = $factory->category();
        $this->taxRule = $factory->taxRule(['isDefault' => false]);
        $this->product = $factory->product($this->category, $this->taxRule, Currency::getDefaultCurrency(), ['basePrice' => 10.0, 'ref' => 'BULK-SALE-'.uniqid('', false)]);
        $saleElementsId = (int) $this->product->getDefaultSaleElements()->getId();
        $this->product->getDefaultSaleElements()->setQuantity(10.0)->save();
        $supplier = $this->supplier();
        $this->supplierId = (int) $supplier->getId();
        $this->link($supplier, $this->product->getDefaultSaleElements(), ['price' => '10', 'isMain' => 1]);

        Propel::getWriteConnection(ProductSaleElementsTableMap::DATABASE_NAME)->exec('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
        $saleWaited = false;
        $quantitySent = null;

        $dispatcher = new EventDispatcher();
        // The sale of another request, between the moment the combination is read and the moment it is written.
        $dispatcher->addListener(TheliaEvents::PRODUCT_UPDATE_PRODUCT_SALE_ELEMENT, function (ProductSaleElementUpdateEvent $event) use ($saleElementsId, &$saleWaited): void {
            $saleWaited = !$this->sellTwo($saleElementsId);
        }, 1000);
        $dispatcher->addListener(TheliaEvents::PRODUCT_UPDATE_PRODUCT_SALE_ELEMENT, [$this->getService(ProductSaleElement::class), 'update'], 128);
        $dispatcher->addListener(TheliaEvents::PRODUCT_UPDATE_PRODUCT_SALE_ELEMENT, static function (ProductSaleElementUpdateEvent $event) use (&$quantitySent): void {
            $quantitySent = $event->getQuantity();
        }, 0);

        $bulk = new BulkPriceFromCost(new ReferenceCostProvider(new CurrencyConverter()), $dispatcher);
        self::assertSame(1, $bulk->apply($bulk->preview([(int) $this->product->getId()], new PriceTarget(PriceMode::Coefficient, '3'))));

        // A sale held behind the combination being priced goes through once the prices are committed.
        if ($saleWaited) {
            self::assertTrue($this->sellTwo($saleElementsId), 'the sale goes through once the prices are applied');
        }

        self::assertSame(8.0, $this->storedQuantity($saleElementsId), 'the two sold are not put back in stock');
        self::assertSame(10.0, $quantitySent, 'the other listeners still hear the stock of the combination');
        self::assertSame('30.000000', ProductPriceQuery::create()->filterByProductSaleElementsId($saleElementsId)->filterByCurrencyId(Currency::getDefaultCurrency()->getId())->findOne()?->getPrice());
    }

    /**
     * Two sold by another request, as a paid order takes them; false when it has to wait for the
     * combination, which the prices being applied hold.
     */
    private function sellTwo(int $saleElementsId): bool
    {
        try {
            $this->otherRequest()->exec('UPDATE product_sale_elements SET quantity = quantity - 2 WHERE id = '.$saleElementsId);
        } catch (\PDOException $exception) {
            if (\in_array((int) ($exception->errorInfo[1] ?? 0), self::LOCK_REFUSED_ERROR_CODES, true)) {
                return false;
            }

            throw $exception;
        }

        return true;
    }

    private function storedQuantity(int $saleElementsId): float
    {
        $statement = $this->otherRequest()->prepare('SELECT quantity FROM product_sale_elements WHERE id = :id');
        $statement->execute([':id' => $saleElementsId]);

        return (float) $statement->fetchColumn();
    }

    private function otherRequest(): ConnectionInterface
    {
        if (null === $this->otherRequest) {
            $manager = Propel::getServiceContainer()->getConnectionManager(ProductSaleElementsTableMap::DATABASE_NAME);
            self::assertInstanceOf(ConnectionManagerSingle::class, $manager);
            $this->otherRequest = ConnectionFactory::create($manager->getConfiguration(), Propel::getServiceContainer()->getAdapter(ProductSaleElementsTableMap::DATABASE_NAME));
            $this->otherRequest->exec('SET SESSION innodb_lock_wait_timeout = 1');
        }

        return $this->otherRequest;
    }
}
