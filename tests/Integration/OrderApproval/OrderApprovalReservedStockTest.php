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

namespace Thelia\Tests\Integration\OrderApproval;

use PHPUnit\Framework\Attributes\TestWith;
use Thelia\Domain\Catalog\Stock\StockReservationService;
use Thelia\Domain\Catalog\Stock\StockSettings;
use Thelia\Model\Cart;
use Thelia\Model\CartItemQuery;
use Thelia\Model\CartQuery;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Map\CartItemTableMap;
use Thelia\Model\Map\CartTableMap;
use Thelia\Model\ProductSaleElementsQuery;
use Thelia\Tests\Support\Stock\TestCallerTransaction;

/**
 * An approved order is paid whatever the ordinary carts of its buyer hold of the same articles.
 */
final class OrderApprovalReservedStockTest extends OrderApprovalTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        ConfigQuery::write('check-available-stock', '1');
        ConfigQuery::write('allow_negative_stock', '0');
        ConfigQuery::write(StockSettings::RESERVATION_ENABLED, '1');
        ConfigQuery::write(StockSettings::RESERVATION_SCOPE, 'checkout');
        // The transaction this test wraps itself in is not one of a caller: a hold runs in it.
        $this->getService(TestCallerTransaction::class)->ignoreTheLevelsOpenOn($this->getPropelConnection());
    }

    protected function tearDown(): void
    {
        $this->getService(TestCallerTransaction::class)->reset();
        ConfigQuery::resetCache();

        parent::tearDown();
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testTheStockTheBuyerHoldsInAnotherCartDoesNotRefuseTheApprovedOrder(bool $linkFollowedBefore): void
    {
        [$buyer, $approver] = $this->buyerAndApprover();
        $request = $this->submit($this->readyCart($buyer, '300'), $buyer);
        $this->accept($request, $approver);
        $approved = $linkFollowedBefore ? $this->resume($request, $buyer) : null;
        $other = $this->aCartHoldingTheLastUnitOf($request->getOrderApprovalRequestItems()->getFirst()->getProductSaleElementsId(), $this->cartOf($buyer, '10'));

        $resumed = $this->resume($request, $buyer);

        self::assertNull($this->holdOf($other));
        $this->getService(StockReservationService::class)->holdForCheckout($this->reread($resumed));
        self::assertNotNull($this->holdOf($resumed));
        $order = $this->place($this->reread($resumed), $buyer);
        self::assertSame((int) $order->getId(), (int) $this->fresh($request)->getOrderId());

        if (null !== $approved) {
            self::assertSame($approved->getId(), $resumed->getId());
        }
    }

    public function testTheStockAnotherBuyerHoldsIsNotReleased(): void
    {
        [$buyer, $approver, $company] = $this->buyerAndApprover();
        $request = $this->submit($this->readyCart($buyer, '300'), $buyer);
        $this->accept($request, $approver);
        $other = $this->aCartHoldingTheLastUnitOf($request->getOrderApprovalRequestItems()->getFirst()->getProductSaleElementsId(), $this->cartOf($this->buyerOf($company), '10'));

        $this->resume($request, $buyer);

        self::assertNotNull($this->holdOf($other));
    }

    private function aCartHoldingTheLastUnitOf(int $saleElementsId, Cart $cart): Cart
    {
        $connection = $this->getPropelConnection();
        $connection->exec('UPDATE product_sale_elements SET quantity = 1 WHERE id = '.$saleElementsId);
        $line = CartItemQuery::create()->findOneByCartId($cart->getId()) ?? throw new \LogicException('A cart with a line.');
        $saleElements = ProductSaleElementsQuery::create()->findPk($saleElementsId) ?? throw new \LogicException('A sale element of the request.');
        $line->setProductId($saleElements->getProductId())->setProductSaleElementsId($saleElementsId)->setQuantity(1)->save($connection);
        $this->getService(StockReservationService::class)->holdForCheckout($this->reread($cart));
        self::assertNotNull($this->holdOf($cart), 'Control: the other cart holds the last unit.');

        return $cart;
    }

    private function holdOf(Cart $cart): ?\DateTimeInterface
    {
        CartItemTableMap::clearInstancePool();

        return CartItemQuery::create()->findOneByCartId($cart->getId())?->getReservedUntil();
    }

    private function reread(Cart $cart): Cart
    {
        CartTableMap::clearInstancePool();
        CartItemTableMap::clearInstancePool();

        return CartQuery::create()->findPk($cart->getId()) ?? throw new \LogicException('The cart is gone.');
    }
}
