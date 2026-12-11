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

namespace Thelia\Tests\Integration\Domain\Pricing\PriceList;

use Symfony\Component\HttpFoundation\RequestStack;
use Thelia\Core\Event\Cart\CartEvent;
use Thelia\Core\Event\Cart\CartRestoreEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Core\HttpFoundation\Session\Session;
use Thelia\Model\Cart;
use Thelia\Model\CartItem;
use Thelia\Model\CartItemQuery;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Currency;
use Thelia\Model\Customer;
use Thelia\Model\CustomerGroup;
use Thelia\Model\PriceList;
use Thelia\Model\PriceListItemQuery;
use Thelia\Model\Product;
use Thelia\Model\ProductSaleElements;
use Thelia\Test\ActionIntegrationTestCase;

/**
 * A cart found again, or brought along by a sign-in, keeps the tier its quantity reaches.
 *
 * Default group list: 5 units at 90, 10 units at 85; catalog price 100.
 */
final class PriceListCartRestoreTest extends ActionIntegrationTestCase
{
    use PriceListFixtures;

    private Currency $currency;

    private CustomerGroup $group;

    private Customer $member;

    private Product $product;

    private ProductSaleElements $pse;

    private PriceList $list;

    protected function setUp(): void
    {
        parent::setUp();

        ConfigQuery::write('cart.use_persistent_cookie', '1');
        $this->currency = Currency::getDefaultCurrency();
        $this->group = $this->factory->customerGroup('pro');
        $this->member = $this->memberOf($this->group);
        $this->product = $this->pricedProduct();
        $this->pse = $this->product->getDefaultSaleElements();
        $this->list = $this->priceList('RESTORE', $this->currency);
        $this->assignToGroup($this->list, $this->group);
        $this->priceListItem($this->list, $this->pse, '90', 5);
        $this->priceListItem($this->list, $this->pse, '85', 10);
        $this->forgetRequestMemos();
    }

    protected function tearDown(): void
    {
        $this->forgetRequestMemos();

        parent::tearDown();
    }

    public function testACartRestoredAfterTheEndOfLifeOfItsPricesKeepsTheTierAndFollowsAChangeOfTheTier(): void
    {
        $cart = $this->factory->cart($this->member, ['currency' => $this->currency]);
        $line = $this->addToCart($cart, 10);
        self::assertSame('85.000000', $line->getPrice());

        $line->setPriceEndOfLife(new \DateTimeImmutable('-2 days'))->save();
        $restored = $this->restoreFromCookieOf($cart, $this->member);
        self::assertSame('85.000000', $this->onlyLineOf($restored)->getPrice(), 'a price past its end of life is not a reason to leave the tier');
        self::assertSame('85.000000', $this->onlyLineOf($restored)->getPromoPrice());

        PriceListItemQuery::create()->filterByPriceListId($this->list->getId())->filterByMinQuantity(10)->update(['Price' => '80']);
        $restoredAgain = $this->restoreFromCookieOf($restored, $this->member);
        self::assertSame('80.000000', $this->onlyLineOf($restoredAgain)->getPrice(), 'the tier edited since is what the restored line charges');
    }

    public function testTheCartOfAVisitorBroughtAlongBySignInIsPricedAtTheTierOfTheGroupOfTheCustomer(): void
    {
        $visitorCart = $this->factory->cart(null, ['currency' => $this->currency]);
        $line = $this->addToCart($visitorCart, 10);
        self::assertSame('100.000000', $line->getPrice(), 'a visitor of the default group has no tier');

        $duplicated = $this->restoreFromCookieOf($visitorCart, $this->member);

        self::assertNotSame((int) $visitorCart->getId(), (int) $duplicated->getId(), 'the cart was copied for the customer');
        self::assertSame((int) $this->member->getId(), (int) $duplicated->getCustomerId());
        self::assertSame('85.000000', $this->onlyLineOf($duplicated)->getPrice());
    }

    public function testTheCartOfAMemberBroughtAlongBySignInOfAGroupWithoutAListIsPricedAtTheCatalog(): void
    {
        $memberCart = $this->factory->cart($this->member, ['currency' => $this->currency]);
        $line = $this->addToCart($memberCart, 10);
        self::assertSame('85.000000', $line->getPrice());
        $otherGroupCustomer = $this->memberOf($this->factory->customerGroup('no-list'));

        $duplicated = $this->restoreFromCookieOf($memberCart, $otherGroupCustomer);

        self::assertNotSame((int) $memberCart->getId(), (int) $duplicated->getId());
        self::assertSame('100.000000', $this->onlyLineOf($duplicated)->getPrice(), 'no list for this group: the catalog price');
        self::assertSame('100.000000', $this->onlyLineOf($duplicated)->getPromoPrice());
    }

    private function restoreFromCookieOf(Cart $cart, Customer $signedIn): Cart
    {
        $this->getService(RequestStack::class)->getMainRequest()->cookies->set(ConfigQuery::read('cart.cookie_name', 'thelia_cart'), $cart->getToken());
        $session = $this->getService(RequestStack::class)->getCurrentRequest()?->getSession();
        self::assertInstanceOf(Session::class, $session);
        $session->setCustomerUser($signedIn);
        $this->forgetRequestMemos();

        $event = new CartRestoreEvent();
        $this->dispatch($event, TheliaEvents::CART_RESTORE_CURRENT);

        return $event->getCart() ?? self::fail('No cart restored.');
    }

    private function onlyLineOf(Cart $cart): CartItem
    {
        $lines = CartItemQuery::create()->filterByCartId($cart->getId())->find();
        self::assertCount(1, $lines);

        return $lines->getFirst();
    }

    private function addToCart(Cart $cart, int $quantity): CartItem
    {
        $event = new CartEvent($cart);
        $event
            ->setProductId($this->product->getId())
            ->setProductSaleElementsId($this->pse->getId())
            ->setQuantity($quantity)
            ->setNewness(true)
            ->setAppend(true);
        $this->dispatch($event, TheliaEvents::CART_ADDITEM);

        return $event->getCartItem() ?? self::fail('The line was not added.');
    }
}
