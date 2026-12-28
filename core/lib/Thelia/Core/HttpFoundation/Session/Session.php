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

namespace Thelia\Core\HttpFoundation\Session;

use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Flash\FlashBagInterface;
use Symfony\Component\HttpFoundation\Session\Session as BaseSession;
use Symfony\Component\HttpFoundation\Session\SessionBagInterface;
use Symfony\Component\HttpFoundation\Session\Storage\SessionStorageInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Service\Attribute\Required;
use Thelia\Core\Event\Cart\CartCreateEvent;
use Thelia\Core\Event\Cart\CartEvent;
use Thelia\Core\Event\Cart\CartRestoreEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Core\HttpFoundation\Request;
use Thelia\Core\Security\CredentialMark;
use Thelia\Core\Security\User\UserInterface;
use Thelia\Domain\Localization\Service\LangService;
use Thelia\Domain\Shipping\ProductRule\ShippingCartScope;
use Thelia\Model\Admin;
use Thelia\Model\Cart;
use Thelia\Model\CartQuery;
use Thelia\Model\Currency;
use Thelia\Model\Customer;
use Thelia\Model\Lang;
use Thelia\Model\LangQuery;
use Thelia\Model\Order;
use Thelia\Model\OrderQuery;
use Thelia\Tools\TokenProvider;
use Thelia\Tools\URL;

class Session extends BaseSession
{
    protected static ?Cart $transientCart = null;
    public const SESSION_CART_ID_NAME = 'thelia.cart_id';

    /**
     * Whether each cart read in this request has been paid for, with the order write
     * generation the answer was drawn at — see hasBeenPaidFor().
     *
     * @var array<int, array{int, bool}>
     */
    private array $paidForByCartId = [];

    /**
     * @deprecated the guest state is carried by customer.is_guest; nothing writes this
     *             key any more, and clearCustomerUser() only drops it from older sessions
     */
    public const SESSION_CUSTOMER_IS_GUEST = 'thelia.customer_is_guest';

    /** The CredentialMark the administrator and the customer signed in with, by id: see SessionCredentialListener. */
    public const ADMIN_CREDENTIAL = 'thelia.admin_credential';
    public const CUSTOMER_CREDENTIAL = 'thelia.customer_credential';

    #[Required]
    public ?LangService $langService = null;

    /**
     * Lets the session built by the container, which is not the session of the request,
     * read and write through the session of the request instead of opening its own.
     */
    #[Required]
    public ?RequestStack $requestStack = null;

    /**
     * Whether the browser came with the cookie of a session. Null when nobody said so (a
     * session built by hand, a console command): such a session starts as soon as it is
     * read, as it always did.
     */
    private ?bool $browserSentCookie = null;

    /**
     * Set on the session of a request of the shop that may hold one (KernelListener): it is
     * started by its first write, and what reads or writes it must not wait for a start.
     */
    private bool $usable = false;

    /**
     * Set once the storage has been opened in this request. The session listener saves and closes
     * it before the response is sent, isStarted() is false again, and what reads it after that
     * (a terminate listener, a streamed response) still has a session to read.
     */
    private bool $openedInThisRequest = false;

    /**
     * The language and the currency of this request when they are only what the request
     * gives anyway (the language of the domain, the default currency): kept for the
     * request, never written, so that reading a page opens no session. Only their ids are
     * kept, see copyOfItsOwn().
     */
    private ?int $requestLangId = null;
    private ?int $requestCurrencyId = null;

    /**
     * Told by SessionFactory, from the request the session is made for.
     */
    public function setBrowserSentCookie(bool $sent): void
    {
        $this->browserSentCookie = $sent;
    }

    /**
     * Marks the session of a request that may have one: a page of the shop, the back office.
     * Not an API call, a preflight or a sub request on its own.
     */
    public function markUsable(): void
    {
        $this->usable = true;
    }

    /**
     * Whether the request may read and write this session: started already, or to be started
     * by its first write. Code that used to ask isStarted() to tell a request of the shop from
     * an API call or a console command asks this: a request of the shop no longer starts its
     * session before something is written.
     */
    public function isUsable(): bool
    {
        return $this->isStarted() || $this->usable;
    }

    /**
     * Whether this visitor has a session at all: one started during this request, or one the
     * browser came back with. A visitor who has none gets none by reading: a session is
     * started by the first write.
     */
    public function exists(): bool
    {
        return !$this->hasNothingToRead();
    }

    public function get(string $name, mixed $default = null): mixed
    {
        return $this->hasNothingToRead() ? $default : parent::get($name, $default);
    }

    public function has(string $name): bool
    {
        return !$this->hasNothingToRead() && parent::has($name);
    }

    public function all(): array
    {
        return $this->hasNothingToRead() ? [] : parent::all();
    }

    public function remove(string $name): mixed
    {
        return $this->hasNothingToRead() ? null : parent::remove($name);
    }

    public function clear(): void
    {
        if ($this->hasNothingToRead()) {
            return;
        }

        parent::clear();
    }

    public function count(): int
    {
        return $this->hasNothingToRead() ? 0 : parent::count();
    }

    public function getIterator(): \ArrayIterator
    {
        return $this->hasNothingToRead() ? new \ArrayIterator([]) : parent::getIterator();
    }

    /**
     * Every page reads the flash messages. Read before the visitor has a session, they are
     * none, and a message added starts the session as it always did.
     */
    public function getFlashBag(): FlashBagInterface
    {
        if (!$this->hasNothingToRead()) {
            return parent::getFlashBag();
        }

        return new DeferredFlashBag(
            fn (): FlashBagInterface => parent::getFlashBag(),
            $this->exists(...),
        );
    }

    /**
     * The session built by the container has a storage of its own. Opened on its own, it would
     * start a second php session, saved apart from the session of the request and never sent
     * back to the browser by the session listener. It joins the session of the request
     * instead: once that one is started, php serves both from the same data.
     */
    public function getBag(string $name): SessionBagInterface
    {
        $session = $this->sessionOfTheRequest();

        if ($session !== $this && !$this->isStarted() && !$session->isStarted()) {
            $session->startItsOwnStorage();
        }

        $bag = parent::getBag($name);
        $this->openedInThisRequest = true;

        return $bag;
    }

    /**
     * Starting the session built by the container starts the session of the request, and reads
     * the php session that one opened: starting its own storage would open a second one.
     */
    public function start(): bool
    {
        $session = $this->sessionOfTheRequest();

        if ($session !== $this && !$this->isStarted()) {
            if (!$session->isStarted()) {
                $session->startItsOwnStorage();
            }

            if (\PHP_SESSION_ACTIVE === session_status()) {
                $this->getBag('attributes');

                return true;
            }
        }

        return $this->startItsOwnStorage();
    }

    /**
     * The session of the request is asked about itself only, never about the session of its own
     * request: a session kept from a previous kernel may be bound to a stack whose main request
     * carries the session that asks, and the two would ask each other forever.
     */
    private function startItsOwnStorage(): bool
    {
        $started = parent::start();
        $this->openedInThisRequest = true;

        return $started;
    }

    /**
     * The language and the currency the session holds no copy of are answered with a copy of
     * their own, with no relation loaded, as the session handed back once it had stored them.
     * The default language and currency are objects shared by the whole process, and so is
     * an object of the instance pool: every cart or order created with them would be added
     * to their relations, request after request, for as long as the process lives.
     *
     * @template T of Lang|Currency
     *
     * @param T $model
     *
     * @return T
     */
    private static function copyOfItsOwn(Lang|Currency $model): Lang|Currency
    {
        $copy = new ($model::class)();
        $copy->fromArray($model->toArray());
        $copy->setNew(false);
        $copy->resetModified();

        return $copy;
    }

    private function hasNothingToRead(): bool
    {
        if ($this->isStarted() || $this->openedInThisRequest) {
            return false;
        }

        return $this->sessionOfTheRequest()->hasNothingOfItsOwnToRead();
    }

    private function hasNothingOfItsOwnToRead(): bool
    {
        if ($this->isStarted() || $this->openedInThisRequest) {
            return false;
        }

        return false === $this->browserSentCookie;
    }

    private function sessionOfTheRequest(): self
    {
        $request = $this->requestStack?->getMainRequest();

        if (null === $request || !$request->hasSession(true)) {
            return $this;
        }

        $session = $request->getSession();

        return $session instanceof self ? $session : $this;
    }

    public function getLang(bool $forceDefault = true): ?Lang
    {
        if (Request::$isAdminEnv) {
            return $this->getAdminLang();
        }

        $stored = $this->get('thelia.current.lang');

        if (null !== $stored) {
            return $stored;
        }

        $requestLangId = $this->sessionOfTheRequest()->requestLangId;
        $lang = null !== $requestLangId ? LangQuery::create()->findPk($requestLangId) : null;

        if (null === $lang && $forceDefault) {
            $lang = Lang::getDefaultLanguage();
        }

        return null !== $lang ? self::copyOfItsOwn($lang) : null;
    }

    /**
     * The language of this request, when it is the one the request gives anyway: the session
     * answers it for the rest of the request and writes nothing. LangService decides.
     */
    public function setRequestLang(Lang $lang): static
    {
        $this->sessionOfTheRequest()->requestLangId = $lang->getId();

        return $this;
    }

    public function setLang(Lang $lang): static
    {
        $this->set('thelia.current.lang', $lang);

        return $this;
    }

    public function getAdminLang(): Lang
    {
        if (null !== $lang = $this->get('thelia.current.admin_lang')) {
            return $lang;
        }

        $adminUser = $this->getAdminUser();

        if ($adminUser instanceof Admin && null !== $this->langService) {
            $lang = $this->langService->resolveAdminLanguageFromAdmin($adminUser);
            $this->setAdminLang($lang);

            return $lang;
        }

        $lang = Lang::getDefaultLanguage();
        $this->setAdminLang($lang);

        return $lang;
    }

    public function setAdminLang(Lang $lang): static
    {
        $this->set('thelia.current.admin_lang', $lang);

        return $this;
    }

    /**
     * Only the id of the current sale unit is kept: the row is read and its
     * activity checked again on every request by SessionSaleUnitResolver, so a
     * sale unit turned off in the back office stops being served immediately.
     */
    public function setSaleUnitId(?int $saleUnitId): static
    {
        if (null === $saleUnitId) {
            $this->remove('thelia.current.sale_unit_id');

            return $this;
        }

        $this->set('thelia.current.sale_unit_id', $saleUnitId);

        return $this;
    }

    public function getSaleUnitId(): ?int
    {
        return $this->get('thelia.current.sale_unit_id');
    }

    /**
     * The default currency is what a session without a currency answers: it is kept for the
     * request and not written, unless the visitor had chosen another one, which it replaces.
     */
    public function setCurrency(Currency $currency): void
    {
        if (!$this->has('thelia.current.currency') && $currency->getId() === Currency::getDefaultCurrency()->getId()) {
            $this->sessionOfTheRequest()->requestCurrencyId = $currency->getId();

            return;
        }

        $this->set('thelia.current.currency', $currency);
    }

    public function getCurrency(bool $forceDefault = true): Currency
    {
        $currency = $this->get('thelia.current.currency');
        $requestCurrencyId = $this->sessionOfTheRequest()->requestCurrencyId;

        if (null === $currency && (null !== $requestCurrencyId || $forceDefault)) {
            $currency = self::copyOfItsOwn(Currency::getDefaultCurrency());
        }

        return $currency;
    }

    public function getAdminEditionCurrency(): Currency
    {
        $currency = $this->get('thelia.admin.edition.currency', null);

        if (null === $currency) {
            $currency = Currency::getDefaultCurrency();
        }

        return $currency;
    }

    public function setAdminEditionCurrency(Currency $currency): static
    {
        $this->set('thelia.admin.edition.currency', $currency);

        return $this;
    }

    public function getAdminEditionLang(): Lang
    {
        $lang = $this->get('thelia.admin.edition.lang');

        if (null === $lang) {
            $lang = Lang::getDefaultLanguage();
        }

        return $lang;
    }

    public function setAdminEditionLang(Lang $lang): self
    {
        $this->set('thelia.admin.edition.lang', $lang);

        return $this;
    }

    public function setCustomerUser(?UserInterface $user): static
    {
        if (null !== $user) {
            // An admin already signed in on this browser owns the form token: a customer logging in
            // on the storefront in another tab must not void the back office forms open in the first.
            $this->renewIdOnAuthentication($this->getCustomerUser(), $user, keepFormToken: null !== $this->getAdminUser());
        }

        $this->markCredential(self::CUSTOMER_CREDENTIAL, $this->getCustomerUser(), $user);
        $this->set('thelia.customer_user', $user);

        return $this;
    }

    public function getCustomerUser(): mixed
    {
        return $this->get('thelia.customer_user');
    }

    public function clearCustomerUser(): mixed
    {
        // Only to drop the key sessions created before the guest state moved onto the
        // customer row. Nothing writes it any more.
        $this->remove(self::SESSION_CUSTOMER_IS_GUEST);
        $this->remove(self::CUSTOMER_CREDENTIAL);

        return $this->remove('thelia.customer_user');
    }

    /**
     * Kept so that callers written against the session flag still run. It does nothing.
     *
     * Whether the session customer is a guest is read off the row it points at, and the
     * row is the only thing entitled to say so: `customer.is_guest` stays 1 until the
     * activation code is answered. A flag anyone could set to false would take a guest
     * row straight into the account pages, which is exactly what it used to do.
     *
     * Sign a real customer in — TheliaEvents::CUSTOMER_LOGIN — and this answers false on
     * its own, because the session then points at an account.
     *
     * @deprecated the guest state is carried by customer.is_guest; this setter has no effect
     */
    public function setCustomerGuest(bool $isGuest): static
    {
        return $this;
    }

    /**
     * Whether the customer this session points at ordered without an account.
     */
    public function isCustomerGuest(): bool
    {
        $customer = $this->getCustomerUser();

        return $customer instanceof Customer && $customer->isGuest();
    }

    public function setAdminUser(UserInterface $user): static
    {
        $this->renewIdOnAuthentication($this->getAdminUser(), $user);
        $this->markCredential(self::ADMIN_CREDENTIAL, $this->getAdminUser(), $user);
        $this->set('thelia.admin_user', $user);

        return $this;
    }

    /**
     * A session that authenticates someone new gets a new id: the id the browser carried
     * before the login was chosen before anyone was trusted, and may not have been chosen
     * by this browser at all. Refreshing the same user in place (revalidation on every
     * admin request) keeps the id, so parallel requests of that user stay on one session.
     *
     * The form token goes with the old id: it holds for the whole session, so one drawn
     * before the login, or for the previous user of the browser, must not sign the requests
     * of the user who just logged in.
     */
    private function renewIdOnAuthentication(mixed $previous, UserInterface $user, bool $keepFormToken = false): void
    {
        if ($previous instanceof UserInterface && $previous->getId() === $user->getId()) {
            return;
        }

        if (!$this->isStarted()) {
            $this->start();
        }

        $this->migrate();

        if (!$keepFormToken) {
            $this->remove(TokenProvider::SESSION_KEY);
        }
    }

    /**
     * Keeps the mark of the password someone signs in with. The same user set again, as the
     * revalidation of the administrator does on every request, keeps the mark of the sign-in:
     * a password changed meanwhile must still end the session.
     */
    private function markCredential(string $key, mixed $previous, ?UserInterface $user): void
    {
        // A guest has no password to be held to.
        if ((!$user instanceof Admin && !$user instanceof Customer) || ($user instanceof Customer && $user->isGuest())) {
            return;
        }

        $alreadySignedIn = ($previous instanceof Admin || ($previous instanceof Customer && !$previous->isGuest()))
            && $previous->getId() === $user->getId();

        if (!$alreadySignedIn) {
            $this->set($key, [$user->getId() => CredentialMark::of($user)]);
        }
    }

    public function getAdminUser(): mixed
    {
        return $this->get('thelia.admin_user');
    }

    public function clearAdminUser(): mixed
    {
        $this->remove(self::ADMIN_CREDENTIAL);

        return $this->remove('thelia.admin_user');
    }

    public function setReturnToUrl($url): static
    {
        $this->set('thelia.return_to_url', $url);

        return $this;
    }

    public function getReturnToUrl(): mixed
    {
        return $this->get('thelia.return_to_url', URL::getInstance()->getIndexPage());
    }

    public function setReturnToCatalogLastUrl($url): static
    {
        $this->set('thelia.return_to_catalog_last_url', $url);

        return $this;
    }

    public function getReturnToCatalogLastUrl(): mixed
    {
        return $this->get('thelia.return_to_catalog_last_url', URL::getInstance()->getIndexPage());
    }

    /**
     * Drops the cart kept in memory for a visitor who has not saved one yet.
     *
     * Every Session object of a request shares that cart: the one the request
     * carries and the autowired service. A process that serves several requests in
     * a row empties it between two of them (TransientCartReset), so that a visitor
     * never starts with the cart of the previous one.
     */
    public static function forgetTransientCart(): void
    {
        self::$transientCart = null;
    }

    public function setSessionCart(?Cart $cart = null): self
    {
        if (!$cart instanceof Cart || $cart->isNew()) {
            self::$transientCart = $cart;
            $this->remove(self::SESSION_CART_ID_NAME);

            return $this;
        }
        self::$transientCart = null;
        $this->set(self::SESSION_CART_ID_NAME, $cart->getId());

        return $this;
    }

    /**
     * Will return the Cart stored in session,
     * try to restore if exists in context or create a new one if none is found (not persisted).
     */
    public function getSessionCart(EventDispatcherInterface $dispatcher): Cart
    {
        // A carrier pricing the cart without its offered lines reads that cart.
        if (null !== $shippingCart = ShippingCartScope::cart()) {
            return $shippingCart;
        }

        $cartId = $this->get(self::SESSION_CART_ID_NAME);
        $cart = null !== $cartId
            ? CartQuery::create()->findPk($cartId)
            : self::$transientCart;

        // A cart that has been deleted is no cart at all. The transient cart is held
        // in a static, so nothing invalidates it when the cart it points at goes:
        // handing it back gives the caller an object every save() on it rejects.
        if (null !== $cart && $cart->isDeleted()) {
            self::$transientCart = null;
            $this->remove(self::SESSION_CART_ID_NAME);
            $cart = null;
        }

        if (null !== $cart && $this->isValidCart($cart)) {
            return $this->hasBeenPaidFor($cart) ? $this->consume($cart, $dispatcher) : $this->followSaleUnit($cart, $dispatcher);
        }
        $cartEvent = new CartRestoreEvent();

        if (null !== $cart) {
            $cartEvent->setCart($cart);
        }

        $dispatcher->dispatch($cartEvent, TheliaEvents::CART_RESTORE_CURRENT);
        if (null === $cart = $cartEvent->getCart()) {
            throw new \LogicException('Unable to get a Cart.');
        }

        // The persistent cookie restores a cart by its token, and that token may well
        // name a cart whose order was paid while the session was gone.
        if (!$cart->isNew() && $this->hasBeenPaidFor($cart)) {
            return $this->consume($cart, $dispatcher);
        }

        $this->setSessionCart($cart);

        $cart = $this->followSaleUnit($cart, $dispatcher);

        // Lines taken out while the cart was restored: what depends on them is priced now that
        // the session holds the cart, the listeners of the discount and of the postage read it.
        if ($cartEvent->haveLinesBeenRemoved()) {
            $dispatcher->dispatch(new CartEvent($cart), TheliaEvents::CART_LINES_REMOVED);
        }

        return $cart;
    }

    /**
     * The cart is handed out for the sale unit the visitor buys from: a cart last
     * priced and stocked for another one is checked again first (Action\Cart). A
     * cart already on the current unit, and every cart of a single shop, costs a
     * comparison of two ids and no query.
     */
    private function followSaleUnit(Cart $cart, EventDispatcherInterface $dispatcher): Cart
    {
        $dispatcher->dispatch(new CartEvent($cart), TheliaEvents::CART_FOLLOW_SALE_UNIT);

        return $cart;
    }

    /**
     * Whether an order placed from this cart has been paid, in the sense of the status
     * flow: paid, processing, sent or refunded, a status of the shop's own that stands
     * for one of them included.
     *
     * This is where the cart is consumed, rather than at the placement: it covers the
     * buyer coming back, the notification of the payment provider arriving on its own
     * and the tab closed on the payment page, without depending on any of them. One
     * query, on the index of `order.cart_id`, with the statuses hydrated alongside.
     *
     * The session cart is read several times in a request, and the answer only changes
     * when an order row is written: it is kept per cart for as long as no order has been
     * saved or deleted since, so a page costs one lookup, not one per read.
     */
    private function hasBeenPaidFor(Cart $cart): bool
    {
        $cartId = $cart->getId();

        if (null === $cartId) {
            return false;
        }

        $generation = Order::writeGeneration();
        $known = $this->paidForByCartId[$cartId] ?? null;

        if (null !== $known && $known[0] === $generation) {
            return $known[1];
        }

        $paid = $this->anOrderOfTheCartIsPaid($cartId);
        $this->paidForByCartId[$cartId] = [$generation, $paid];

        return $paid;
    }

    private function anOrderOfTheCartIsPaid(int $cartId): bool
    {
        $orders = OrderQuery::create()
            ->filterByCartId($cartId)
            ->joinWithOrderStatus()
            ->find();

        foreach ($orders as $order) {
            if ($order->isPaymentSecured()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Hands the session a new empty cart in place of one that has been paid for.
     *
     * The paid cart stays the row its order names, and is never handed back: the new
     * cart replaces it in the session and the persistent cookie is dropped with it.
     * A guest was put in the session only to carry that order through, and the order is
     * paid: leaving them there would hand the next person on this browser an identity
     * nobody signed into, so they are retired here, before the new cart is created with
     * nobody to attach it to.
     */
    private function consume(Cart $paidCart, EventDispatcherInterface $dispatcher): Cart
    {
        if ($this->isCustomerGuest()) {
            $this->clearCustomerUser();
        }

        $event = new CartCreateEvent();
        $dispatcher->dispatch($event, TheliaEvents::CART_CREATE_NEW);

        $newCart = $event->getCart() ?? throw new \LogicException('Unable to get a new empty Cart.');

        if ($newCart->getId() === $paidCart->getId()) {
            throw new \LogicException('The cart that replaces a paid cart cannot be the paid cart itself.');
        }

        return $newCart;
    }

    public function clearSessionCart(EventDispatcherInterface $dispatcher): void
    {
        $event = new CartCreateEvent();

        $dispatcher->dispatch($event, TheliaEvents::CART_CREATE_NEW);

        if (null === $event->getCart()) {
            throw new \LogicException('Unable to get a new empty Cart.');
        }
    }

    protected function isValidCart(Cart $cart): bool
    {
        $customer = $this->getCustomerUser();

        return (null !== $customer && $cart->getCustomerId() === $customer->getId())
            || null === $cart->getCustomerId();
    }

    public function setOrder(Order $order): static
    {
        $this->set('thelia.order', $order);

        return $this;
    }

    public function getOrder(): Order
    {
        $order = $this->get('thelia.order');

        if (null === $order) {
            $order = new Order();
            $this->setOrder($order);
        }

        return $order;
    }

    public function setConsumedCoupons(array $couponsCode): self
    {
        $this->set('thelia.consumed_coupons', $couponsCode);

        return $this;
    }

    public function getConsumedCoupons(): mixed
    {
        return $this->get('thelia.consumed_coupons', []);
    }

    public function getFormErrorInformation(): mixed
    {
        return $this->get('thelia.form-errors', []);
    }

    public function setFormErrorInformation(array $formInformation): static
    {
        $this->set('thelia.form-errors', $formInformation);

        return $this;
    }

    public function getStorage(): SessionStorageInterface
    {
        return $this->storage;
    }
}
