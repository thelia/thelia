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

namespace Thelia\Tests\Integration\Install;

use PHPUnit\Framework\Attributes\DataProvider;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Order;
use Thelia\Model\OrderProduct;
use Thelia\Model\OrderProductQuery;
use Thelia\Model\OrderReturn;
use Thelia\Model\OrderReturnLine;
use Thelia\Model\OrderReturnStatus;
use Thelia\Model\OrderReturnStatusQuery;
use Thelia\Model\OrderStatus;
use Thelia\Test\IntegrationTestCase;

/**
 * The statements 3.5.0.sql runs to tell what of the lines of the existing orders is back in
 * stock, from the returns a shop already received.
 */
final class ReturnedStockMigrationTest extends IntegrationTestCase
{
    private const SCRIPT = '3.5.0.sql';

    public function testTheReceivedReturnsAndTheOrdersGivenUpAreCounted(): void
    {
        $paid = $this->orderWithLine(OrderStatus::CODE_PAID, 3.0);
        $this->returnOf($paid, 1.0, OrderReturnStatus::CODE_RECEIVED);
        $refunded = $this->orderWithLine(OrderStatus::CODE_REFUNDED, 3.0);
        $this->returnOf($refunded, 1.0, OrderReturnStatus::CODE_SETTLED);
        $waiting = $this->orderWithLine(OrderStatus::CODE_PAID, 3.0);
        $this->returnOf($waiting, 0.0, OrderReturnStatus::CODE_ACCEPTED);

        $this->backfill();

        self::assertSame([1.0, 0.0], $this->backInStock($paid));
        self::assertSame([1.0, 2.0], $this->backInStock($refunded));
        self::assertSame([0.0, 0.0], $this->backInStock($waiting));
    }

    /**
     * The merchant may open a return on an order refunded before the update.
     */
    public function testAnOrderGivenUpWithNoReturnYetIsCountedAsGivenBack(): void
    {
        $refunded = $this->orderWithLine(OrderStatus::CODE_REFUNDED, 3.0);
        $canceled = $this->orderWithLine(OrderStatus::CODE_CANCELED, 2.0);
        $paid = $this->orderWithLine(OrderStatus::CODE_PAID, 3.0);

        $this->backfill();

        self::assertSame([0.0, 3.0], $this->backInStock($refunded));
        self::assertSame([0.0, 2.0], $this->backInStock($canceled));
        self::assertSame([0.0, 0.0], $this->backInStock($paid));
    }

    /**
     * @return iterable<string, array{string, float, float}>
     */
    public static function restockModes(): iterable
    {
        yield 'every unit' => ['auto', 1.0, 0.0];
        yield 'the resellable ones' => ['resellable', 0.0, 1.0];
        yield 'none' => ['never', 0.0, 0.0];
    }

    #[DataProvider('restockModes')]
    public function testAUnitNotMarkedResellableIsCountedAsTheShopRestocks(string $mode, float $restocked, float $writtenOff): void
    {
        ConfigQuery::write('order_return_restock_mode', $mode);
        $paid = $this->orderWithLine(OrderStatus::CODE_PAID, 3.0);
        $this->returnOf($paid, 1.0, OrderReturnStatus::CODE_RECEIVED, resellable: false);
        $refunded = $this->orderWithLine(OrderStatus::CODE_REFUNDED, 3.0);
        $this->returnOf($refunded, 1.0, OrderReturnStatus::CODE_SETTLED, resellable: false);

        $this->backfill();

        self::assertSame([$restocked, 0.0], $this->backInStock($paid));
        self::assertSame([$restocked, 3.0 - $restocked - $writtenOff], $this->backInStock($refunded));
        self::assertSame($writtenOff, (float) OrderProductQuery::create()->findPk($paid->getId())->getQuantityWrittenOff());
    }

    protected function tearDown(): void
    {
        ConfigQuery::resetCache();

        parent::tearDown();
    }

    private function orderWithLine(string $statusCode, float $quantity): OrderProduct
    {
        $factory = $this->createFixtureFactory();
        $customer = $factory->customer($factory->customerTitle());
        $order = $factory->order($customer, ['statusCode' => $statusCode]);
        $line = (new OrderProduct())
            ->setOrderId($order->getId())
            ->setProductRef('REF-'.uniqid())
            ->setProductSaleElementsRef('PSE-'.uniqid())
            ->setProductSaleElementsId(1)
            ->setTitle('A returned product')
            ->setQuantity($quantity)
            ->setPrice('10.000000')
            ->setPromoPrice('10.000000')
            ->setWasNew(0)
            ->setWasInPromo(0)
            ->setVirtual(0);
        $line->save();

        return $line;
    }

    private function returnOf(OrderProduct $orderProduct, float $received, string $statusCode, bool $resellable = true): void
    {
        $order = $orderProduct->getOrder();
        self::assertInstanceOf(Order::class, $order);

        $return = (new OrderReturn())
            ->setOrder($order)
            ->setCustomer($order->getCustomer())
            ->setOrderReturnStatus(OrderReturnStatusQuery::create()->findOneByCode($statusCode));
        $return->save();

        (new OrderReturnLine())
            ->setOrderReturn($return)
            ->setOrderProduct($orderProduct)
            ->setQuantity(1.0)
            ->setQuantityReceived($received)
            ->setResellable($resellable && $received > 0)
            ->save();
    }

    private function backfill(): void
    {
        $connection = $this->getPropelConnection();
        $script = (string) file_get_contents(THELIA_SETUP_DIRECTORY.'update'.\DIRECTORY_SEPARATOR.'sql'.\DIRECTORY_SEPARATOR.self::SCRIPT);
        $connection->exec('SET @returns_backfill := 1');
        $ran = 0;

        foreach (explode(";\n", $script) as $chunk) {
            $sql = trim(preg_replace('/^\s*--.*$/m', '', $chunk) ?? '');

            if (str_contains($sql, 'returns_backfill') && !str_starts_with($sql, 'SET @returns_backfill ') && !str_contains($sql, 'ALTER TABLE')) {
                $connection->exec($sql);
                ++$ran;
            }
        }

        self::assertSame(20, $ran, \sprintf('%s does not count what the existing returns put back.', self::SCRIPT));
    }

    /**
     * @return array{float, float} restocked by the returns, released by the status
     */
    private function backInStock(OrderProduct $line): array
    {
        $line = OrderProductQuery::create()->findPk($line->getId(), $this->getPropelConnection());
        self::assertInstanceOf(OrderProduct::class, $line);
        $line->reload(false, $this->getPropelConnection());

        return [(float) $line->getQuantityRestocked(), (float) $line->getQuantityReleased()];
    }
}
