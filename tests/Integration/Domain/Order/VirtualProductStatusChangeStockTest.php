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

namespace Thelia\Tests\Integration\Domain\Order;

use Thelia\Core\Event\Payment\ManageStockOnCreationEvent;
use Thelia\Core\Event\Product\VirtualProductOrderHandleEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Exception\TheliaProcessException;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Order;
use Thelia\Model\OrderProduct;
use Thelia\Model\OrderQuery;
use Thelia\Model\OrderStatus;
use Thelia\Model\ProductSaleElements;
use Thelia\Model\ProductSaleElementsQuery;
use Thelia\Test\ActionIntegrationTestCase;
use Thelia\Tests\Support\Order\MovesOrders;

/**
 * A virtual product moves no stock when its order changes status, as when the order is placed
 * or edited: a downloadable product with no stock can be paid, alone or as a component of a pack. A module that answers
 * VIRTUAL_PRODUCT_ORDER_HANDLE with setUseStock(true) keeps its stock moving.
 */
final class VirtualProductStatusChangeStockTest extends ActionIntegrationTestCase
{
    use MovesOrders;

    private const ORDERED = 2.0;

    /** @var list<array{0: string, 1: callable}> */
    private array $registeredListeners = [];

    protected function setUp(): void
    {
        parent::setUp();

        ConfigQuery::write('check_available_stock', '1');
        $this->listen(
            TheliaEvents::getModuleEvent(TheliaEvents::MODULE_PAYMENT_MANAGE_STOCK, 'Cheque'),
            static function (ManageStockOnCreationEvent $event): void {
                $event->setManageStock(false);
            },
        );
    }

    protected function tearDown(): void
    {
        foreach ($this->registeredListeners as [$eventName, $listener]) {
            $this->dispatcher->removeListener($eventName, $listener);
        }
        $this->registeredListeners = [];

        ConfigQuery::resetCache();

        parent::tearDown();
    }

    public function testAVirtualProductWithNoStockIsPaidAndKeepsItsStock(): void
    {
        $download = $this->createProductSaleElements(0.0, virtual: true);
        $order = $this->orderOf($download, virtual: true);

        $this->moveOrderTo($order, OrderStatus::CODE_PAID);

        self::assertSame($this->orderStatus(OrderStatus::CODE_PAID)->getId(), OrderQuery::create()->findPk($order->getId())?->getStatusId());
        self::assertSame(0.0, (float) ProductSaleElementsQuery::create()->findPk($download->getId())?->getQuantity());
    }

    public function testAVirtualComponentOfAPackMovesNoStockWhileThePhysicalOneDoes(): void
    {
        $download = $this->createProductSaleElements(0.0, virtual: true);
        $book = $this->createProductSaleElements(5.0, virtual: false);
        $pack = $this->createProductSaleElements(0.0, virtual: false);
        $order = $this->orderOf($pack, virtual: false);
        $packLine = $order->getOrderProducts()->getFirst();
        $packLine->setLineType(OrderProduct::LINE_TYPE_BUNDLE)->save($this->getPropelConnection());
        $this->addComponent($order, $packLine, $download, virtual: true);
        $this->addComponent($order, $packLine, $book, virtual: false);

        $this->moveOrderTo($order, OrderStatus::CODE_PAID);

        self::assertSame($this->orderStatus(OrderStatus::CODE_PAID)->getId(), OrderQuery::create()->findPk($order->getId())?->getStatusId());
        self::assertSame(0.0, (float) ProductSaleElementsQuery::create()->findPk($download->getId())?->getQuantity(), 'A virtual component moves no stock.');
        self::assertSame(3.0, (float) ProductSaleElementsQuery::create()->findPk($book->getId())?->getQuantity(), 'A physical component of the same pack still leaves the stock.');
    }

    public function testAVirtualProductAModuleKeepsInStockIsStillRefusedWhenShort(): void
    {
        $this->listen(
            TheliaEvents::VIRTUAL_PRODUCT_ORDER_HANDLE,
            static function (VirtualProductOrderHandleEvent $event): void {
                $event->setUseStock(true);
            },
        );
        $download = $this->createProductSaleElements(0.0, virtual: true);
        $order = $this->orderOf($download, virtual: true);

        $this->assertThePaymentIsRefused($order, $download->getRef().' : Not enough stock');
    }

    public function testAProductThatIsNotVirtualIsStillRefusedWhenShort(): void
    {
        $book = $this->createProductSaleElements(0.0, virtual: false);
        $order = $this->orderOf($book, virtual: false);

        $this->assertThePaymentIsRefused($order, $book->getRef().' : Not enough stock');
    }

    private function assertThePaymentIsRefused(Order $order, string $expectedMessage): void
    {
        try {
            $this->moveOrderTo($order, OrderStatus::CODE_PAID);
            self::fail('A stock the order cannot take must refuse the status change.');
        } catch (TheliaProcessException $refusal) {
            self::assertSame($expectedMessage, $refusal->getMessage());
        }

        self::assertSame(
            $this->orderStatus(OrderStatus::CODE_NOT_PAID)->getId(),
            OrderQuery::create()->findPk($order->getId())?->getStatusId(),
        );
    }

    private function listen(string $eventName, callable $listener): void
    {
        $this->dispatcher->addListener($eventName, $listener, -1024);
        $this->registeredListeners[] = [$eventName, $listener];
    }

    private function orderOf(ProductSaleElements $productSaleElements, bool $virtual): Order
    {
        $order = $this->factory->order(null, ['statusCode' => OrderStatus::CODE_NOT_PAID]);

        (new OrderProduct())
            ->setOrderId($order->getId())
            ->setProductRef((string) $productSaleElements->getProduct()->getRef())
            ->setProductSaleElementsRef((string) $productSaleElements->getRef())
            ->setProductSaleElementsId($productSaleElements->getId())
            ->setTitle('A product with no stock')
            ->setQuantity(self::ORDERED)
            ->setPrice('10.000000')
            ->setPromoPrice('10.000000')
            ->setWasNew(0)
            ->setWasInPromo(0)
            ->setVirtual($virtual ? 1 : 0)
            ->save($this->getPropelConnection());

        $order->clearOrderProducts();

        return $order;
    }

    private function addComponent(Order $order, OrderProduct $packLine, ProductSaleElements $productSaleElements, bool $virtual): void
    {
        (new OrderProduct())
            ->setOrderId($order->getId())
            ->setProductRef((string) $productSaleElements->getProduct()->getRef())
            ->setProductSaleElementsRef((string) $productSaleElements->getRef())
            ->setProductSaleElementsId($productSaleElements->getId())
            ->setTitle('A component of the pack')
            ->setQuantity(self::ORDERED)
            ->setPrice('0.000000')
            ->setPromoPrice('0.000000')
            ->setWasNew(0)
            ->setWasInPromo(0)
            ->setVirtual($virtual ? 1 : 0)
            ->setLineType(OrderProduct::LINE_TYPE_BUNDLE_COMPONENT)
            ->setParent($packLine->getId())
            ->save($this->getPropelConnection());

        $order->clearOrderProducts();
    }

    private function createProductSaleElements(float $quantity, bool $virtual): ProductSaleElements
    {
        $product = $this->factory->product($this->factory->category(), $this->factory->taxRule(), $this->factory->currency());
        $product->setVirtual($virtual ? 1 : 0)->save($this->getPropelConnection());

        return $this->factory->productSaleElement($product, ['quantity' => $quantity]);
    }
}
