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

use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Thelia\Core\Event\Order\OrderEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Domain\Order\DTO\OrderEdit;
use Thelia\Domain\Order\Enum\OrderStatusActionTrigger;
use Thelia\Domain\Order\Service\OrderEditor;
use Thelia\Domain\Order\StatusAction\Effect\AdjustStockAction;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Map\OrderTableMap;
use Thelia\Model\Order;
use Thelia\Model\OrderProduct;
use Thelia\Model\OrderProductQuery;
use Thelia\Model\OrderQuery;
use Thelia\Model\OrderStatus;
use Thelia\Model\OrderStatusAction;
use Thelia\Model\OrderStatusQuery;
use Thelia\Model\ProductSaleElements;
use Thelia\Test\FixtureFactory;
use Thelia\Test\IntegrationTestCase;

/**
 * What the edit of an order does to the stock, told by the stock the order really holds.
 */
final class OrderEditorStockTest extends IntegrationTestCase
{
    private FixtureFactory $factory;

    protected function setUp(): void
    {
        parent::setUp();
        ConfigQuery::write('invoice_ref_auto', '0');
        $this->factory = $this->createFixtureFactory();
    }

    /**
     * The shop takes the stock when it prepares the order: the payment took nothing, so lowering a
     * quantity gives nothing back.
     */
    public function testAPaidOrderWhoseStockActionTookNothingGivesNothingBack(): void
    {
        $this->stockAction(OrderStatus::CODE_PAID, 'none');
        $this->stockAction(OrderStatus::CODE_PROCESSING, 'decrease');
        $combination = $this->combination(10);
        $order = $this->unpaidOrder($combination, 3.0);
        $this->turn($order, OrderStatus::CODE_PAID);
        self::assertSame(10.0, $this->stockOf($combination));

        $this->edit($order, new OrderEdit(quantities: [$this->lineIdOf($order) => 1.0]));
        self::assertSame(10.0, $this->stockOf($combination), 'Nothing had left the stock, nothing comes back.');

        $this->turn($order, OrderStatus::CODE_PROCESSING);
        self::assertSame(9.0, $this->stockOf($combination));

        $this->edit($order, new OrderEdit(quantities: [$this->lineIdOf($order) => 2.0]));
        self::assertSame(8.0, $this->stockOf($combination), 'The preparation took the units: from there the edit moves them.');
    }

    private function edit(Order $order, OrderEdit $edit): void
    {
        $this->getService(OrderEditor::class)->edit($this->reread($order), $edit);
    }

    private function combination(int $stock): ProductSaleElements
    {
        return $this->factory->product($this->factory->category(), $this->factory->taxRule(), $this->factory->currency(), ['baseQuantity' => $stock])->getDefaultSaleElements();
    }

    private function unpaidOrder(ProductSaleElements $combination, float $quantity): Order
    {
        $order = $this->factory->order($this->factory->customer($this->factory->customerTitle()), ['statusCode' => OrderStatus::CODE_NOT_PAID]);
        $this->factory->orderProduct($order, [
            'productRef' => $combination->getProduct()->getRef(),
            'productSaleElementsRef' => $combination->getRef(),
            'productSaleElementsId' => $combination->getId(),
            'quantity' => $quantity,
            'price' => '10.000000',
            'promoPrice' => '10.000000',
        ]);

        return $order;
    }

    private function lineOf(Order $order, ?ProductSaleElements $combination = null): OrderProduct
    {
        return OrderProductQuery::create()
            ->filterByOrderId($order->getId())
            ->_if(null !== $combination)->filterByProductSaleElementsId($combination?->getId())->_endif()
            ->findOne() ?? self::fail('The order has no such line.');
    }

    private function lineIdOf(Order $order): int
    {
        return (int) $this->lineOf($order)->getId();
    }

    private function turn(Order $order, string $statusCode): void
    {
        $this->dispatcher()->dispatch(
            (new OrderEvent($this->reread($order)))->setStatus((int) OrderStatusQuery::create()->findOneByCode($statusCode)?->getId()),
            TheliaEvents::ORDER_UPDATE_STATUS,
        );
    }

    private function reread(Order $order): Order
    {
        OrderTableMap::clearInstancePool();

        return OrderQuery::create()->findPk($order->getId()) ?? self::fail('The order is gone.');
    }

    private function stockAction(string $enteredStatusCode, string $operation): void
    {
        (new OrderStatusAction())
            ->setTriggerType(OrderStatusActionTrigger::ENTER->value)
            ->setToStatusId(OrderStatusQuery::create()->findOneByCode($enteredStatusCode)?->getId())
            ->setActionType(AdjustStockAction::getType())
            ->setDecodedPayload([AdjustStockAction::FIELD_OPERATION => $operation])
            ->setPosition(1)
            ->setActive(true)
            ->save($this->getPropelConnection());
    }

    private function stockOf(ProductSaleElements $combination): float
    {
        return (float) $this->getPropelConnection()->query('SELECT `quantity` FROM `product_sale_elements` WHERE `id` = '.(int) $combination->getId())->fetchColumn();
    }

    private function dispatcher(): EventDispatcherInterface
    {
        return static::getContainer()->get('event_dispatcher');
    }
}
