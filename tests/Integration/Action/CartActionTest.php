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

namespace Thelia\Tests\Integration\Action;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Thelia\Action\Cart as CartAction;
use Thelia\Core\Event\Cart\CartCreateEvent;
use Thelia\Core\Event\Cart\CartEvent;
use Thelia\Core\Event\Cart\CartRestoreEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Core\Security\SecurityContext;
use Thelia\Domain\Cart\Service\CartLinePricer;
use Thelia\Model\Cart;
use Thelia\Model\CartItemQuery;
use Thelia\Model\CartQuery;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Customer;
use Thelia\Model\GiftWrapping;
use Thelia\Model\ProductSaleElementsQuery;
use Thelia\Test\ActionIntegrationTestCase;
use Thelia\Tests\Integration\Action\Fixture\CartActionOverridingDoAddItem;

final class CartActionTest extends ActionIntegrationTestCase
{
    public function testCreateEmptyCartAttachesCartToSession(): void
    {
        $cartCreateEvent = new CartCreateEvent();

        $this->dispatch($cartCreateEvent, TheliaEvents::CART_CREATE_NEW);

        $cart = $cartCreateEvent->getCart();
        self::assertInstanceOf(Cart::class, $cart);
        // The cart is not persisted until the first item is added;
        // `createEmptyCart` only stores it in the session for later use.
        self::assertTrue($cart->isNew());
    }

    public function testAddItemAppendsProductToCart(): void
    {
        $cart = $this->newEmptyCart();
        $product = $this->factory->product(
            $this->factory->category(),
            $this->factory->taxRule(),
            $this->factory->currency(),
            ['baseQuantity' => 100],
        );
        $pse = $this->defaultPseFor($product->getId());

        $event = new CartEvent($cart);
        $event
            ->setProductId($product->getId())
            ->setProductSaleElementsId($pse->getId())
            ->setQuantity(3)
            ->setNewness(true)
            ->setAppend(true);

        $this->dispatch($event, TheliaEvents::CART_ADDITEM);

        $cartItem = $event->getCartItem();
        self::assertNotNull($cartItem);
        self::assertSame(3.0, (float) $cartItem->getQuantity());
        self::assertSame(1, CartItemQuery::create()->filterByCartId($cart->getId())->count());
    }

    public function testAddItemTakesTheProductFromTheSaleElement(): void
    {
        $cart = $this->newEmptyCart();
        $category = $this->factory->category();
        $taxRule = $this->factory->taxRule();
        $currency = $this->factory->currency();
        $product = $this->factory->product($category, $taxRule, $currency, ['baseQuantity' => 100]);
        $otherProduct = $this->factory->product($category, $taxRule, $currency, ['baseQuantity' => 100]);

        // The request names another product than the one the sale element belongs to.
        $event = $this->dispatchAddItem($cart, $otherProduct->getId(), $this->defaultPseFor($product->getId())->getId(), 1);

        self::assertSame($product->getId(), $event->getCartItem()->getProductId());
    }

    public function testAddItemRefusesANonPositiveQuantity(): void
    {
        $cart = $this->newEmptyCart();
        $product = $this->factory->product(
            $this->factory->category(),
            $this->factory->taxRule(),
            $this->factory->currency(),
            ['baseQuantity' => 100],
        );
        $pse = $this->defaultPseFor($product->getId());
        $this->dispatchAddItem($cart, $product->getId(), $pse->getId(), 2);

        try {
            $this->dispatchAddItem($cart, $product->getId(), $pse->getId(), -5);
            self::fail('A negative quantity must be refused');
        } catch (\InvalidArgumentException) {
        }

        self::assertSame(2.0, (float) CartItemQuery::create()->filterByCartId($cart->getId())->findOne()->getQuantity());
    }

    public function testAddItemTwiceIncrementsExistingLine(): void
    {
        $cart = $this->newEmptyCart();
        $product = $this->factory->product(
            $this->factory->category(),
            $this->factory->taxRule(),
            $this->factory->currency(),
            ['baseQuantity' => 100],
        );
        $pse = $this->defaultPseFor($product->getId());

        $this->dispatchAddItem($cart, $product->getId(), $pse->getId(), 2);
        $this->dispatchAddItem($cart, $product->getId(), $pse->getId(), 4);

        self::assertSame(1, CartItemQuery::create()->filterByCartId($cart->getId())->count());
        self::assertSame(
            6.0,
            (float) CartItemQuery::create()
                ->filterByCartId($cart->getId())
                ->findOne()
                ->getQuantity(),
        );
    }

    public function testChangeItemUpdatesQuantityInPlace(): void
    {
        $cart = $this->newEmptyCart();
        $product = $this->factory->product(
            $this->factory->category(),
            $this->factory->taxRule(),
            $this->factory->currency(),
            ['baseQuantity' => 100],
        );
        $pse = $this->defaultPseFor($product->getId());

        $this->dispatchAddItem($cart, $product->getId(), $pse->getId(), 2);
        $cartItem = CartItemQuery::create()->filterByCartId($cart->getId())->findOne();

        $change = new CartEvent($cart);
        $change->setCartItemId($cartItem->getId())->setQuantity(7);
        $this->dispatch($change, TheliaEvents::CART_UPDATEITEM);

        self::assertSame(
            7.0,
            (float) CartItemQuery::create()->findPk($cartItem->getId())->getQuantity(),
        );
    }

    public function testDeleteItemRemovesCartItem(): void
    {
        $cart = $this->newEmptyCart();
        $product = $this->factory->product(
            $this->factory->category(),
            $this->factory->taxRule(),
            $this->factory->currency(),
            ['baseQuantity' => 100],
        );
        $pse = $this->defaultPseFor($product->getId());

        $this->dispatchAddItem($cart, $product->getId(), $pse->getId(), 1);
        $cartItem = CartItemQuery::create()->filterByCartId($cart->getId())->findOne();

        $delete = new CartEvent($cart);
        $delete->setCartItemId($cartItem->getId());
        $this->dispatch($delete, TheliaEvents::CART_DELETEITEM);

        self::assertSame(0, CartItemQuery::create()->filterByCartId($cart->getId())->count());
    }

    public function testClearDeletesTheCart(): void
    {
        $cart = $this->newEmptyCart();
        $cartId = $cart->getId();

        $clear = new CartEvent($cart);
        $this->dispatch($clear, TheliaEvents::CART_CLEAR);

        self::assertNull(CartQuery::create()->findPk($cartId));
    }

    public function testCreateEmptyCartAsksForTheCartCookieRemoval(): void
    {
        self::assertSame(1, (int) ConfigQuery::read('cart.use_persistent_cookie', 1));
        // The cookie of a cart the browser came with: a visitor who sent none has none to drop.
        $this->mainRequest()->cookies->set(ConfigQuery::read('cart.cookie_name', 'thelia_cart'), 'token-of-the-replaced-cart');

        $this->dispatch(new CartCreateEvent(), TheliaEvents::CART_CREATE_NEW);

        // An empty string is the signal ResponseListener reads to clear the cart cookie.
        self::assertSame('', $this->mainRequest()->getSession()->get('cart_use_cookie'));
    }

    public function testRestoreCurrentCartDuplicatesACartOwnedByAnotherCustomer(): void
    {
        $owner = $this->factory->customer($this->factory->customerTitle());
        $cart = $this->factory->cart($owner);
        $product = $this->factory->product(
            $this->factory->category(),
            $this->factory->taxRule(),
            $this->factory->currency(),
            ['baseQuantity' => 100],
        );
        $this->dispatchAddItem($cart, $product->getId(), $this->defaultPseFor($product->getId())->getId(), 1);

        $this->mainRequest()->cookies->set(
            ConfigQuery::read('cart.cookie_name', 'thelia_cart'),
            $cart->getToken(),
        );

        $event = new CartRestoreEvent();
        $this->dispatch($event, TheliaEvents::CART_RESTORE_CURRENT);

        $restored = $event->getCart();
        self::assertInstanceOf(Cart::class, $restored);
        self::assertNotSame($cart->getId(), $restored->getId());
        self::assertNull($restored->getCustomerId());
        // The duplicate carries a fresh token, which is also what ends up in the cookie.
        self::assertNotNull($restored->getToken());
        self::assertNotSame($cart->getToken(), $restored->getToken());
    }

    public function testRestoreCurrentCartAssignsAnAnonymousCartToACustomerWithoutDiscount(): void
    {
        // getDiscount() maps a DECIMAL column, so "no discount" reads as the string '0.000000'.
        $customer = $this->customerWithDiscount('0.000000');
        $cart = $this->anonymousCartWithOneItem();

        $restored = $this->restoreCartAsLoggedInCustomer($customer);

        // No discount to apply: the very same cart is handed over to the customer.
        self::assertSame($cart->getId(), $restored->getId());
        self::assertSame($customer->getId(), $restored->getCustomerId());
    }

    public function testRestoreCurrentCartDuplicatesAnAnonymousCartForACustomerWithADiscount(): void
    {
        $customer = $this->customerWithDiscount('10.000000');
        $cart = $this->anonymousCartWithOneItem();

        $restored = $this->restoreCartAsLoggedInCustomer($customer);

        // The discount has to be applied to the items, which requires a fresh cart.
        self::assertNotSame($cart->getId(), $restored->getId());
        self::assertSame($customer->getId(), $restored->getCustomerId());
    }

    public function testACartTakenOverByAnotherCustomerLeavesTheAddressesOfTheFirstOne(): void
    {
        $guest = $this->factory->guestCustomer($this->factory->customerTitle());
        $country = $this->factory->country();
        $address = $this->factory->cartAddress($this->factory->address($guest, $country), $country);
        $cart = $this->anonymousCartWithOneItem();
        $cart->setCustomerId($guest->getId())->setAddressDeliveryId($address->getId())->setAddressInvoiceId($address->getId())->save();

        $restored = $this->restoreCartAsLoggedInCustomer($this->customerWithDiscount('0.000000'));

        self::assertNotSame($cart->getId(), $restored->getId());
        self::assertCount(1, $restored->getCartItems());
        self::assertSame([null, null], [$restored->getAddressDeliveryId(), $restored->getAddressInvoiceId()], 'The order would be sent and billed to the guest.');
    }

    public function testAVisitorWhoSignsInKeepsTheAddressOfTheCart(): void
    {
        $customer = $this->customerWithDiscount('10.000000');
        $address = $this->factory->cartAddress(null, $this->factory->country());
        $cart = $this->anonymousCartWithOneItem();
        $cart->setAddressDeliveryId($address->getId())->setAddressInvoiceId($address->getId())->save();

        $restored = $this->restoreCartAsLoggedInCustomer($customer);

        self::assertNotSame($cart->getId(), $restored->getId());
        self::assertSame([$address->getId(), $address->getId()], [$restored->getAddressDeliveryId(), $restored->getAddressInvoiceId()]);
    }

    public function testACartCopiedForItsOwnCustomerKeepsTheAddresses(): void
    {
        $customer = $this->customerWithDiscount('10.000000');
        $country = $this->factory->country();
        $address = $this->factory->cartAddress($this->factory->address($customer, $country), $country);
        $cart = $this->anonymousCartWithOneItem();
        $cart->setCustomerId($customer->getId())->setAddressDeliveryId($address->getId())->setAddressInvoiceId($address->getId())->save();

        $copy = $cart->duplicate('copy-'.uniqid(), $customer, $cart->getCurrency(), $this->getService(EventDispatcherInterface::class), null, null, $this->getService(CartLinePricer::class));

        self::assertInstanceOf(Cart::class, $copy);
        self::assertSame([$address->getId(), $address->getId()], [$copy->getAddressDeliveryId(), $copy->getAddressInvoiceId()]);
    }

    public function testTheGiftWrappingAndItsNoteFollowTheCartOfTheirBuyerOnly(): void
    {
        $giftWrapping = (new GiftWrapping())->setCode('paper-'.uniqid())->setPrice('3')->setTaxRuleId((int) $this->factory->taxRule()->getId())->setActive(1);
        $giftWrapping->setLocale('en_US')->setTitle('Paper');
        $giftWrapping->save($this->getPropelConnection());

        $visitorCart = $this->anonymousCartWithOneItem();
        $visitorCart->setGiftWrappingId($giftWrapping->getId())->setGiftMessage('Happy birthday')->save();
        $restored = $this->restoreCartAsLoggedInCustomer($this->customerWithDiscount('10.000000'));

        self::assertNotSame($visitorCart->getId(), $restored->getId());
        self::assertSame([$giftWrapping->getId(), 'Happy birthday'], [$restored->getGiftWrappingId(), $restored->getGiftMessage()]);

        $guestCart = $this->anonymousCartWithOneItem();
        $guestCart->setCustomerId($this->factory->guestCustomer($this->factory->customerTitle())->getId())->setGiftWrappingId($giftWrapping->getId())->setGiftMessage('For Alex only')->save();
        $takenOver = $this->restoreCartAsLoggedInCustomer($this->customerWithDiscount('0.000000'));

        self::assertNotSame($guestCart->getId(), $takenOver->getId());
        self::assertSame([null, null], [$takenOver->getGiftWrappingId(), $takenOver->getGiftMessage()], 'The note belongs to who wrote it.');
    }

    public function testRestoreCurrentCartRealignsItemPricesWithTheCatalog(): void
    {
        $cart = $this->factory->cart();
        $product = $this->factory->product(
            $this->factory->category(),
            $this->factory->taxRule(),
            $this->factory->currency(),
            ['baseQuantity' => 100],
        );
        $pse = $this->defaultPseFor($product->getId());
        $this->dispatchAddItem($cart, $product->getId(), $pse->getId(), 1);

        // The item was added while the product was on a special offer, which has since ended.
        $item = CartItemQuery::create()->filterByCartId($cart->getId())->findOne();
        $item->setPromo(1)->setPromoPrice('4.44')->save();
        self::assertSame(4.44, $item->getRealPrice());

        $this->mainRequest()->cookies->set(
            ConfigQuery::read('cart.cookie_name', 'thelia_cart'),
            $cart->getToken(),
        );

        $this->dispatch(new CartRestoreEvent(), TheliaEvents::CART_RESTORE_CURRENT);

        $catalogPrice = $pse->getPricesByCurrency($cart->getCurrency(), 0);
        $item->reload();

        self::assertSame(0, (int) $item->getPromo());
        self::assertSame((float) $catalogPrice->getPromoPrice(), (float) $item->getPromoPrice());
        self::assertSame((float) $catalogPrice->getPrice(), $item->getRealPrice());
    }

    public function testDuplicateAcceptsANullTokenWhenTheCartCookieIsDisabled(): void
    {
        $cart = $this->newEmptyCart();
        $cart->save();

        $duplicate = $cart->duplicate(
            null,
            null,
            $this->factory->currency(),
            $this->getService(EventDispatcherInterface::class),
            null,
            null,
            $this->getService(CartLinePricer::class),
        );

        self::assertInstanceOf(Cart::class, $duplicate);
        self::assertNull($duplicate->getToken());
    }

    public function testDuplicateTakesTheArgumentsOf33ByPosition(): void
    {
        $cart = $this->anonymousCartWithOneItem();
        $line = $cart->getCartItems()->getFirst();
        $customer = $this->customerWithDiscount('10');
        $currency = $cart->getCurrency();

        $deprecations = [];
        set_error_handler(static function (int $level, string $message) use (&$deprecations): bool {
            $deprecations[] = $message;

            return true;
        }, \E_USER_DEPRECATED);

        try {
            // The call of a 3.3 module: five arguments by position, no line pricer.
            $copy = $cart->duplicate('bc-'.uniqid(), $customer, $currency, $this->getService(EventDispatcherInterface::class), null);
        } finally {
            restore_error_handler();
        }

        self::assertInstanceOf(Cart::class, $copy);
        $copiedLines = CartItemQuery::create()->filterByCartId($copy->getId())->find();
        self::assertCount(1, $copiedLines);

        // Priced as 3.3 priced it: the catalog price, less the discount of the customer.
        $catalogPrices = $line->getProductSaleElements()->getPricesByCurrency($currency, 10.0);
        self::assertEqualsWithDelta($catalogPrices->getPrice(), (float) $copiedLines->getFirst()->getPrice(), 0.000001);
        self::assertCount(1, array_filter($deprecations, static fn (string $message): bool => str_contains($message, 'duplicate() without a CartLinePricer is deprecated')));
    }

    public function testAnActionRedefiningDoAddItemWithThe33SignatureServesTheAddition(): void
    {
        $action = $this->actionOverridingDoAddItem();
        $cart = $this->newEmptyCart();
        $product = $this->factory->product(
            $this->factory->category(),
            $this->factory->taxRule(),
            $this->factory->currency(),
            ['baseQuantity' => 100],
        );
        $pse = $this->defaultPseFor($product->getId());

        $event = new CartEvent($cart);
        $event
            ->setProductId($product->getId())
            ->setProductSaleElementsId($pse->getId())
            ->setQuantity(2)
            ->setNewness(true)
            ->setAppend(true);
        $cart->save();
        $action->addItem($event, TheliaEvents::CART_ADDITEM, $this->getService(EventDispatcherInterface::class));

        $catalogPrices = $pse->getPricesByCurrency($cart->getCurrency(), 0.0);
        self::assertNotNull($action->receivedPrices, 'The redefined doAddItem() serves the addition.');
        self::assertSame($catalogPrices->getPrice(), $action->receivedPrices->getPrice(), 'It receives the catalog prices, as in 3.3.');
        self::assertNotNull($event->getCartItem());
        self::assertSame(2.0, (float) $event->getCartItem()->getQuantity());
        self::assertEqualsWithDelta($catalogPrices->getPrice(), (float) $event->getCartItem()->getPrice(), 0.000001);
    }

    /**
     * The action of the container, as a module extending it would build it: same dependencies.
     */
    private function actionOverridingDoAddItem(): CartActionOverridingDoAddItem
    {
        $service = $this->getService(CartAction::class);
        $action = (new \ReflectionClass(CartActionOverridingDoAddItem::class))->newInstanceWithoutConstructor();

        foreach ((new \ReflectionClass(CartAction::class))->getProperties() as $property) {
            if (!$property->isStatic() && $property->isInitialized($service)) {
                $property->setValue($action, $property->getValue($service));
            }
        }

        return $action;
    }

    private function mainRequest(): Request
    {
        return $this->getService(RequestStack::class)->getMainRequest();
    }

    private function customerWithDiscount(string $discount): Customer
    {
        $customer = $this->factory->customer($this->factory->customerTitle());
        $customer->setDiscount($discount)->save();

        return $customer;
    }

    /**
     * Creates a cart that belongs to nobody, holding a single item, and
     * points the cart cookie at it.
     */
    private function anonymousCartWithOneItem(): Cart
    {
        $cart = $this->factory->cart();
        $product = $this->factory->product(
            $this->factory->category(),
            $this->factory->taxRule(),
            $this->factory->currency(),
            ['baseQuantity' => 100],
        );
        $this->dispatchAddItem($cart, $product->getId(), $this->defaultPseFor($product->getId())->getId(), 1);

        $this->mainRequest()->cookies->set(
            ConfigQuery::read('cart.cookie_name', 'thelia_cart'),
            $cart->getToken(),
        );

        return $cart;
    }

    private function restoreCartAsLoggedInCustomer(Customer $customer): Cart
    {
        $this->getService(SecurityContext::class)->setCustomerUser($customer);

        $event = new CartRestoreEvent();
        $this->dispatch($event, TheliaEvents::CART_RESTORE_CURRENT);

        return $event->getCart();
    }

    private function newEmptyCart(): Cart
    {
        $event = new CartCreateEvent();
        $this->dispatch($event, TheliaEvents::CART_CREATE_NEW);

        return $event->getCart();
    }

    private function defaultPseFor(int $productId)
    {
        return ProductSaleElementsQuery::create()
            ->filterByProductId($productId)
            ->filterByIsDefault(true)
            ->findOne();
    }

    private function dispatchAddItem(Cart $cart, int $productId, int $pseId, int $quantity): CartEvent
    {
        $event = new CartEvent($cart);
        $event
            ->setProductId($productId)
            ->setProductSaleElementsId($pseId)
            ->setQuantity($quantity)
            ->setNewness(true)
            ->setAppend(true);
        $this->dispatch($event, TheliaEvents::CART_ADDITEM);

        return $event;
    }
}
