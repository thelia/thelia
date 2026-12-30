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

namespace Thelia\Tests\Integration\Domain\Cart;

use Thelia\Action\Cart as CartAction;
use Thelia\Core\Event\Cart\CartEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Domain\Cart\CartFacade;
use Thelia\Domain\Cart\DTO\CartItemAddDTO;
use Thelia\Domain\Cart\DTO\CartItemDeleteDTO;
use Thelia\Domain\Cart\DTO\CartItemUpdateQuantityDTO;
use Thelia\Domain\Cart\Exception\NotEnoughStockException;
use Thelia\Domain\Promotion\Coupon\OfferedLine\OfferedLineProviderInterface;
use Thelia\Domain\Promotion\Coupon\OfferedLine\OfferedLineRequest;
use Thelia\Domain\Promotion\Coupon\Service\OfferedCartLineService;
use Thelia\Domain\Promotion\Coupon\Type\CouponInterface;
use Thelia\Model\Cart;
use Thelia\Model\CartItem;
use Thelia\Model\CartItemQuery;
use Thelia\Model\CartQuery;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Map\CartTableMap;
use Thelia\Model\Product;
use Thelia\Model\ProductPriceQuery;
use Thelia\Test\ActionIntegrationTestCase;
use Thelia\Tests\Support\Order\RecordsStatements;

/**
 * The date of a cart says when its customer last changed it: whoever looks for abandoned carts
 * reads it. What the shop does to the lines on its own leaves it alone.
 */
final class CartDateTest extends ActionIntegrationTestCase
{
    use RecordsStatements;

    private const TWO_DAYS_AGO = '-2 days';

    private Cart $cart;

    private Product $product;

    private CartItem $line;

    private string $dateBefore;

    protected function setUp(): void
    {
        parent::setUp();

        ConfigQuery::write('check-available-stock', '1');
        ConfigQuery::resetCache();
        $currency = $this->factory->currency();
        $this->product = $this->product();
        $cart = $this->factory->cart(null, ['currency' => $currency]);
        $this->line = $this->factory->cartItem($cart, $this->product, null, ['quantity' => 2.0]);
        $this->dateBefore = (new \DateTimeImmutable(self::TWO_DAYS_AGO))->format('Y-m-d H:i:s');
        CartQuery::create()->filterById($cart->getId())->update(['UpdatedAt' => $this->dateBefore]);
        CartTableMap::clearInstancePool();
        $this->cart = CartQuery::create()->findPk($cart->getId());
        self::assertSame($this->dateBefore, $this->storedDate(), 'Control: the cart was left two days ago.');
    }

    protected function tearDown(): void
    {
        ConfigQuery::resetCache();

        parent::tearDown();
    }

    public function testChangingAQuantityMovesTheDate(): void
    {
        $this->change(3.0);

        $this->assertTheDateMoved();
    }

    public function testAddingAProductMovesTheDate(): void
    {
        $this->add($this->product());

        $this->assertTheDateMoved();
    }

    public function testAddingToALineMovesTheDate(): void
    {
        $this->add($this->product);

        self::assertSame(3.0, (float) CartItemQuery::create()->findPk($this->line->getId())?->getQuantity());
        $this->assertTheDateMoved();
    }

    public function testRemovingALineMovesTheDate(): void
    {
        $this->getService(CartFacade::class)->removeItem(new CartItemDeleteDTO($this->cart, (int) $this->line->getId()));

        self::assertNull(CartItemQuery::create()->findPk($this->line->getId()));
        $this->assertTheDateMoved();
    }

    public function testAQuantityLeftAsItWasOrRefusedLeavesTheDateAlone(): void
    {
        $this->change(2.0);
        $this->assertTheDateStayed();

        try {
            $this->change(1000.0);
            self::fail('Control: the stock does not cover it.');
        } catch (NotEnoughStockException) {
        }

        $this->assertTheDateStayed();
    }

    /**
     * In a transaction, a change of a line and an addition to it would each hold one row and wait
     * for the other if they did not take them in the same order.
     */
    public function testEveryChangeTakesTheRowOfTheCartBeforeTheLine(): void
    {
        $changes = [
            'an addition to the line' => fn () => $this->add($this->product),
            'a change of quantity' => fn () => $this->change(5.0),
            'a removal' => fn () => $this->getService(CartFacade::class)->removeItem(new CartItemDeleteDTO($this->cart, (int) $this->line->getId())),
        ];

        foreach ($changes as $name => $change) {
            $statements = $this->statementsDuring($change);
            $cart = array_key_first(preg_grep('/UPDATE `?cart`? SET|FROM `?cart`? .*FOR UPDATE/i', $statements));
            $line = array_key_first(preg_grep('/(UPDATE|DELETE FROM|INSERT INTO) `?cart_item`?\b/i', $statements));

            self::assertNotNull($line, \sprintf('Control: %s writes the line.', $name));
            self::assertNotNull($cart, \sprintf('%s takes the row of the cart.', ucfirst($name)));
            self::assertLessThan($line, $cart, \sprintf('%s takes the row of the cart first.', ucfirst($name)));
        }
    }

    /** Only the date is written: what the request holds of the cart and did not save stays unsaved. */
    public function testMovingTheDateSavesNothingElseOfTheCart(): void
    {
        $this->cart->setGiftMessage('Not saved yet');

        $this->change(3.0);

        self::assertNull(CartQuery::create()->filterById($this->cart->getId())->select('GiftMessage')->findOne());
        $this->cart->save();
        self::assertSame('Not saved yet', CartQuery::create()->filterById($this->cart->getId())->select('GiftMessage')->findOne());
    }

    public function testRefreshingThePricesLeavesTheDateAlone(): void
    {
        ProductPriceQuery::create()->filterByProductSaleElementsId($this->line->getProductSaleElementsId())->update(['Price' => '77.000000']);

        $this->getService(CartAction::class)->updateCartPrices($this->cart, $this->cart->getCurrency());

        CartItemQuery::create()->findPk($this->line->getId())?->reload();
        self::assertSame(77.0, (float) CartItemQuery::create()->findPk($this->line->getId())?->getPrice(), 'Control: the price was refreshed.');
        $this->assertTheDateStayed();
    }

    public function testReconcilingTheOfferedLinesLeavesTheDateAlone(): void
    {
        $promotion = $this->factory->coupon();
        $gift = $this->product();
        $offer = $this->createStubForIntersectionOfInterfaces([CouponInterface::class, OfferedLineProviderInterface::class]);
        $offer->method('getOfferedLineRequests')->willReturn([new OfferedLineRequest((int) $gift->getId(), 1, (int) $promotion->getId())]);
        $offer->method('getTitle')->willReturn('Offer');
        $offer->method('getCode')->willReturn('OFFER');
        $service = $this->getService(OfferedCartLineService::class);

        try {
            self::assertTrue($service->reconcile([$offer], $this->cart), 'Control: the gift is added.');
            $this->assertTheDateStayed();
            self::assertTrue($service->reconcile([], $this->cart), 'Control: the gift is removed.');
            $this->assertTheDateStayed();
        } finally {
            $service->reset();
        }
    }

    public function testAGiftAPromotionAddsLeavesTheDateAlone(): void
    {
        $gift = $this->product();
        $event = (new CartEvent($this->cart))
            ->setProductId((int) $gift->getId())
            ->setProductSaleElementsId((int) $gift->getDefaultSaleElements()->getId())
            ->setQuantity(1.0)
            ->setAppend(false)
            ->setNewness(true);
        $event->setOfferedByAPromotion(true);

        $this->dispatcher->dispatch($event, TheliaEvents::CART_ADDITEM);

        self::assertInstanceOf(CartItem::class, $event->getCartItem());
        $this->assertTheDateStayed();
    }

    private function change(float $quantity): void
    {
        $this->getService(CartFacade::class)->updateItemQuantity(new CartItemUpdateQuantityDTO($this->cart, (int) $this->line->getId(), $quantity));
    }

    private function add(Product $product): void
    {
        $this->getService(CartFacade::class)->addItem(new CartItemAddDTO($this->cart, (int) $product->getId(), (int) $product->getDefaultSaleElements()->getId(), 1.0));
    }

    private function product(): Product
    {
        return $this->factory->product($this->factory->category(), $this->factory->taxRule(), $this->factory->currency(), ['baseQuantity' => 10]);
    }

    private function assertTheDateMoved(): void
    {
        self::assertGreaterThan((new \DateTimeImmutable('-1 hour'))->format('Y-m-d H:i:s'), $this->storedDate());
        // A second apart at most: a server may round the microseconds the column does not keep.
        self::assertEqualsWithDelta(strtotime($this->storedDate()), $this->cart->getUpdatedAt()?->getTimestamp(), 1.0, 'The cart in memory tells the same date.');
    }

    private function assertTheDateStayed(): void
    {
        self::assertSame($this->dateBefore, $this->storedDate());
    }

    private function storedDate(): string
    {
        return (string) $this->getPropelConnection()->query('SELECT `updated_at` FROM `cart` WHERE `id` = '.(int) ($this->cart ?? $this->line->getCart())->getId())->fetchColumn();
    }
}
