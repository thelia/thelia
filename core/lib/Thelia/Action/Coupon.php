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

namespace Thelia\Action;

use Propel\Runtime\Exception\PropelException;
use Propel\Runtime\Propel;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Contracts\EventDispatcher\Event;
use Thelia\Condition\ConditionCollection;
use Thelia\Condition\ConditionFactory;
use Thelia\Condition\Implementation\MatchForEveryone;
use Thelia\Core\Event\Cart\CartEvent;
use Thelia\Core\Event\Cart\CartItemQuantityAdjustedEvent;
use Thelia\Core\Event\Cart\CartSaleUnitSwitchedEvent;
use Thelia\Core\Event\Coupon\CouponConsumeEvent;
use Thelia\Core\Event\Coupon\CouponCreateOrUpdateEvent;
use Thelia\Core\Event\Coupon\CouponDeleteEvent;
use Thelia\Core\Event\Order\OrderEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Core\HttpFoundation\Session\Session;
use Thelia\Domain\Checkout\Service\UnpaidOrderCoupons;
use Thelia\Domain\OrderApproval\Exception\OrderApprovalCouponRefusedException;
use Thelia\Domain\OrderApproval\Service\OrderApprovalPlacement;
use Thelia\Domain\Pricing\MoneyRounding;
use Thelia\Domain\Promotion\Coupon\CouponFactory;
use Thelia\Domain\Promotion\Coupon\Exception\CouponCodeAlreadyUsedException;
use Thelia\Domain\Promotion\Coupon\Exception\CouponNoUsageLeftException;
use Thelia\Domain\Promotion\Coupon\Service\CouponExclusionWriter;
use Thelia\Domain\Promotion\Coupon\Service\CouponManager;
use Thelia\Domain\Promotion\Coupon\Service\OfferedCartLineService;
use Thelia\Domain\Promotion\Coupon\Service\OrderCouponUsageManager;
use Thelia\Domain\Promotion\Coupon\Service\OrderCouponWriter;
use Thelia\Domain\Promotion\Coupon\Type\CouponAbstract;
use Thelia\Domain\Promotion\Coupon\Type\CouponInterface;
use Thelia\Domain\Quote\Cart\QuoteCartGuard;
use Thelia\Domain\Quote\Cart\QuoteCartLockedException;
use Thelia\Domain\Shipping\ProductRule\ProductShippingRuleQuoter;
use Thelia\Log\Tlog;
use Thelia\Model\Cart;
use Thelia\Model\CartItemQuery;
use Thelia\Model\CartQuery;
use Thelia\Model\Coupon as CouponModel;
use Thelia\Model\CouponQuery;
use Thelia\Model\Event\AddressEvent;
use Thelia\Model\Map\CouponTableMap;
use Thelia\Model\Map\OrderCouponTableMap;
use Thelia\Model\OrderApprovalRequestQuery;
use Thelia\Model\OrderPostage;

/**
 * Process Coupon Events.
 *
 * @author  Guillaume MOREL <gmorel@openstudio.fr>, Franck Allimant <franck@cqfdev.fr>
 */
class Coupon extends BaseAction implements EventSubscriberInterface
{
    private const DISCOUNT_PRICED_FOR = 'thelia.coupon.discount_priced_for';

    protected readonly CouponExclusionWriter $couponExclusionWriter;

    protected readonly OrderCouponWriter $orderCouponWriter;

    /** @var array<int, true> the carts the rules adjusted while they were being restored */
    private array $adjustedWhileRestored = [];

    public function __construct(
        protected RequestStack $requestStack,
        protected CouponFactory $couponFactory,
        protected CouponManager $couponManager,
        protected OrderCouponUsageManager $couponUsageManager,
        protected MatchForEveryone $noConditionRule,
        protected ConditionFactory $conditionFactory,
        protected EventDispatcherInterface $dispatcher,
        protected OfferedCartLineService $offeredCartLineService,
        protected ?ProductShippingRuleQuoter $productShippingRuleQuoter = null,
        ?CouponExclusionWriter $couponExclusionWriter = null,
        protected ?QuoteCartGuard $quoteCartGuard = null,
        ?OrderCouponWriter $orderCouponWriter = null,
        protected ?OrderApprovalPlacement $orderApprovalPlacement = null,
    ) {
        // Last and optional so that a module building the action itself keeps its call.
        $this->couponExclusionWriter = $couponExclusionWriter ?? new CouponExclusionWriter();
        $this->orderCouponWriter = $orderCouponWriter ?? new OrderCouponWriter();
    }

    private function surchargeLeftByTheCoupon(Cart $cart): ?OrderPostage
    {
        return $this->productShippingRuleQuoter?->surchargeLeftOnTheCart($cart);
    }

    /**
     * Occurring when a Coupon is about to be created.
     *
     * @param CouponCreateOrUpdateEvent $event Event creation or update Coupon
     */
    public function create(CouponCreateOrUpdateEvent $event, $eventName, EventDispatcherInterface $dispatcher): void
    {
        $coupon = new CouponModel();

        $this->createOrUpdate($coupon, $event, $dispatcher);
    }

    /**
     * Occurring when a Coupon is about to be updated.
     *
     * @param CouponCreateOrUpdateEvent $event Event creation or update Coupon
     */
    public function update(CouponCreateOrUpdateEvent $event, $eventName, EventDispatcherInterface $dispatcher): void
    {
        $coupon = $event->getCouponModel();

        $this->createOrUpdate($coupon, $event, $dispatcher);
    }

    public function delete(CouponDeleteEvent $event): void
    {
        $coupon = $event->getCoupon();

        if (!$coupon instanceof CouponModel) {
            throw new \InvalidArgumentException('The coupon should not be null');
        }

        $coupon->delete();

        $event->setCoupon(null);
    }

    /**
     * Occurring when a Coupon condition is about to be updated.
     *
     * @param CouponCreateOrUpdateEvent $event Event creation or update Coupon condition
     */
    public function updateCondition(CouponCreateOrUpdateEvent $event, $eventName, EventDispatcherInterface $dispatcher): void
    {
        $modelCoupon = $event->getCouponModel();

        $this->createOrUpdateCondition($modelCoupon, $event, $dispatcher);
    }

    /**
     * Clear all coupons in session.
     */
    public function clearAllCoupons(Event $event, $eventName, EventDispatcherInterface $dispatcher): void
    {
        // Tell coupons to clear any data they may have stored
        $this->couponManager->clear();

        $this->getSession()?->setConsumedCoupons([]);

        $this->updateOrderDiscount($event, $eventName, $dispatcher);
    }

    /**
     * Occurring when a Coupon condition is about to be consumed.
     *
     * @param CouponConsumeEvent $event Event consuming Coupon
     *
     * @throws QuoteCartLockedException            when the cart of the session is the cart of a quote
     * @throws OrderApprovalCouponRefusedException when the cart of the session still holds what an approver accepted
     */
    public function consume(CouponConsumeEvent $event, $eventName, EventDispatcherInterface $dispatcher): void
    {
        // The cart the session holds, if it holds one: a refusal does not create a cart.
        $sessionCartId = $this->getSession()?->get(Session::SESSION_CART_ID_NAME);
        $sessionCart = null === $sessionCartId ? null : CartQuery::create()->findPk($sessionCartId);

        if ($sessionCart instanceof Cart) {
            $this->quoteCartGuard?->refuseCoupon($sessionCart);

            if (true === $this->orderApprovalPlacement?->isStillApproved($sessionCart)) {
                throw new OrderApprovalCouponRefusedException();
            }
        }

        $totalDiscount = 0;

        $coupon = $this->couponFactory->buildCouponFromCode($event->getCode());

        $isValid = $coupon->isMatching();
        if ($isValid) {
            // The code of the coupon, not the one typed: the database reads them the same whatever the case.
            $this->couponManager->pushCouponInSession($coupon->getCode());
            $totalDiscount = $this->couponManager->getDiscount();

            $this->getSession()?->getSessionCart($dispatcher)
                ->setDiscount((string) $totalDiscount)
                ->save();

            $this->getSession()?->getOrder()
                ->setDiscount((string) $totalDiscount);
        }

        $event->setIsValid($isValid);
        $event->setDiscount($totalDiscount);
    }

    public function updateOrderDiscount(Event $event, $eventName, EventDispatcherInterface $dispatcher): void
    {
        $session = $this->getSession();

        if (!$session instanceof Session || !$session->isUsable()) {
            return;
        }

        // The cart just changed: the coupons memoised for this request are stale.
        $this->couponManager->invalidateCurrentCoupons();

        $cart = $session->getSessionCart($dispatcher);

        // The discount of a quote is the one that was agreed: no promotion prices it again, and none
        // puts a gift on its lines.
        if ($this->quoteCartGuard?->isQuoteCart($cart)) {
            return;
        }

        // Nor is the discount of a cart rebuilt from an accepted approval request, while the cart
        // holds what was approved: the order carries the discount the approver saw and records the
        // coupons frozen with the request. A cart changed since is priced like any other.
        if ($cart instanceof Cart && true === $this->orderApprovalPlacement?->isStillApproved($cart)) {
            return;
        }

        if (null !== $cart) {
            // Put the offered lines in line with what the kept promotions ask for,
            // BEFORE pricing the discount on what the cart now holds.
            $this->offeredCartLineService->reconcile($this->couponManager->getCouponsKept(), $cart);
        }

        $discount = $this->couponManager->getDiscount();

        $pricedCart = $session->getSessionCart($dispatcher);
        $pricedCart
            ->setDiscount((string) $discount)
            ->save();
        $session->set(self::DISCOUNT_PRICED_FOR, [$pricedCart->getId(), $pricedCart->isVatExempted()]);

        $session->getOrder()
            ->setDiscount((string) $discount);
    }

    /**
     * The cart moved to another sale unit: every code the visitor typed is read again
     * there while the discount is priced. A code names the promotion of the new unit,
     * else the national one; a code that names nothing there leaves the cart, and the
     * event tells which ones did.
     */
    public function resolveCouponsOnTheNewSaleUnit(CartSaleUnitSwitchedEvent $event, $eventName, EventDispatcherInterface $dispatcher): void
    {
        $codesBefore = $event->getCouponCodesBeforeTheSwitch()
            ?? array_values($this->getSession()?->getConsumedCoupons() ?? []);

        $this->updateOrderDiscount($event, $eventName, $dispatcher);

        if ([] === $codesBefore) {
            return;
        }

        $codesAfter = array_values($this->getSession()?->getConsumedCoupons() ?? []);

        // The promotion of the new unit may spell the code its own way: it is the same code.
        $event->setRemovedCouponCodes(array_values(array_udiff(
            $codesBefore,
            $codesAfter,
            static fn (string $before, string $after): int => CouponManager::readCode($before) <=> CouponManager::readCode($after),
        )));
    }

    /**
     * A line the rules of its combination brought down or removed, on a cart read back:
     * the buyer did not touch it, the discount is priced again all the same. A cart being
     * restored is not in the session yet, and every coupon reads the cart of the session:
     * asking for it would restore it a second time, and a cart duplicated at sign-in would
     * be restored from a cookie whose cart is deleted. That cart is priced once the session
     * holds it (priceACartAdjustedWhileRestored()).
     */
    public function updateDiscountOfAnAdjustedCart(CartItemQuantityAdjustedEvent $event, $eventName, EventDispatcherInterface $dispatcher): void
    {
        $cartId = (int) $event->getCartItem()->getCartId();
        $session = $this->getSession();

        if ($session instanceof Session && (int) $session->get(Session::SESSION_CART_ID_NAME) !== $cartId) {
            $this->adjustedWhileRestored[$cartId] = true;

            return;
        }

        $this->updateOrderDiscount($event, $eventName, $dispatcher);
    }

    /**
     * Session::getSessionCart() hands every cart out through CART_FOLLOW_SALE_UNIT, a
     * restored one once the session holds it.
     */
    public function priceACartAdjustedWhileRestored(CartEvent $event, $eventName, EventDispatcherInterface $dispatcher): void
    {
        $cartId = (int) $event->getCart()->getId();

        if (!isset($this->adjustedWhileRestored[$cartId])) {
            return;
        }

        unset($this->adjustedWhileRestored[$cartId]);
        $this->updateOrderDiscount($event, $eventName, $dispatcher);
    }

    public function reconcileWithVatExemption(): void
    {
        $session = $this->getSession();

        if (!$session instanceof Session || !$session->isUsable()) {
            return;
        }

        $cart = $session->getSessionCart($this->dispatcher);

        if (null === $cart || !$this->couponsCanExplainTheDiscount($cart)) {
            return;
        }

        if ($session->get(self::DISCOUNT_PRICED_FOR) === [$cart->getId(), $cart->isVatExempted()]) {
            return;
        }

        $this->updateOrderDiscount(new Event(), 'thelia.coupon.reconcile_with_vat_exemption', $this->dispatcher);
    }

    /**
     * Last chance to price the promotions before the order is written.
     *
     * The buyer can sit on the payment page long after the last cart change, and
     * a promotion can stop applying in the meantime: disabled by the merchant,
     * expired, out of stock for the product it offers, or used up by someone else.
     * Without this pass the order is billed with a discount nothing explains, and
     * no order_coupon row is written for it.
     *
     * Only carts the coupon machinery has a say in are touched: a discount put on
     * a cart by something else is left where it is.
     */
    public function reconcileBeforeOrder(Event $event, $eventName, EventDispatcherInterface $dispatcher): void
    {
        $session = $this->getSession();

        if (!$session instanceof Session || !$session->isUsable()) {
            return;
        }

        if (!$this->couponsCanExplainTheDiscount($session->getSessionCart($dispatcher))) {
            return;
        }

        $this->updateOrderDiscount($event, $eventName, $dispatcher);
    }

    /**
     * Whether the discount carried by this cart can be the work of a coupon: a code
     * the buyer typed, a line a promotion offered, or an automatic promotion the shop
     * declares — disabled ones included, since a promotion withdrawn since the last
     * cart change is exactly the case to catch.
     */
    private function couponsCanExplainTheDiscount(?Cart $cart): bool
    {
        if ([] !== ($this->getSession()?->getConsumedCoupons() ?? [])) {
            return true;
        }

        if (null !== $cart
            && null !== CartItemQuery::create()
                ->filterByCartId($cart->getId())
                ->filterByIsOffered(1)
                ->findOne()
        ) {
            return true;
        }

        return CouponQuery::create()
            ->filterByTriggerMode(CouponModel::TRIGGER_MODE_AUTOMATIC)
            ->count() > 0;
    }

    /**
     * Call the Model and delegate the create or delete action
     * Feed the Event with the updated model.
     *
     * @param CouponModel               $coupon Model to save
     * @param CouponCreateOrUpdateEvent $event  Event containing data
     *
     * @throws \Exception
     */
    protected function createOrUpdate(CouponModel $coupon, CouponCreateOrUpdateEvent $event, EventDispatcherInterface $dispatcher): void
    {
        // Set default condition if none found
        $noConditionRule = $this->noConditionRule;
        $conditionFactory = $this->conditionFactory;
        $couponRuleCollection = new ConditionCollection();
        $couponRuleCollection[] = $noConditionRule;
        $defaultSerializedRule = $conditionFactory->serializeConditionCollection(
            $couponRuleCollection,
        );

        // An automatic promotion applies on its own: it carries no code.
        $isAutomatic = CouponModel::TRIGGER_MODE_AUTOMATIC === $event->getTriggerMode();

        // Read before the transaction is opened, locked as its first statement: see CouponExclusionWriter.
        $rowsToLock = null === $event->getExcludedCouponIds()
            ? []
            : $this->couponExclusionWriter->rowsToLock($coupon->isNew() ? null : $coupon->getId(), $event->getExcludedCouponIds());

        $connection = Propel::getWriteConnection(CouponTableMap::DATABASE_NAME);
        $connection->beginTransaction();

        try {
            $this->couponExclusionWriter->lockRows($rowsToLock);

            if ($event->hasSaleUnitId()) {
                $coupon->setSaleUnitId($event->getSaleUnitId());
            }

            $code = $isAutomatic ? null : $event->getCode();
            $saleUnitId = null === $coupon->getSaleUnitId() ? null : (int) $coupon->getSaleUnitId();

            // A code names one promotion per sale unit, and one national promotion. The unique
            // index holds the first rule only: the database counts each NULL as distinct.
            if (null !== $code && '' !== $code
                && CouponQuery::create()->isCodeTakenInSaleUnit($code, $saleUnitId, $coupon->isNew() ? null : (int) $coupon->getId(), $connection)
            ) {
                throw new CouponCodeAlreadyUsedException($code, $saleUnitId);
            }

            $coupon->createOrUpdate(
                $code,
                $event->getTitle(),
                $event->getEffects(),
                $event->getServiceId(),
                $event->isRemovingPostage(),
                $event->getShortDescription(),
                $event->getDescription(),
                $event->isEnabled(),
                $event->getExpirationDate(),
                $event->isAvailableOnSpecialOffers(),
                $event->isCumulative(),
                $event->getMaxUsage(),
                $defaultSerializedRule,
                $event->getLocale(),
                $event->getFreeShippingForCountries(),
                $event->getFreeShippingForMethods(),
                $event->getPerCustomerUsageCount(),
                $event->getStartDate(),
                $event->getTriggerMode(),
                $event->hasPriority() ? $event->getPriority() : null,
                $event->hasStopProcessing() ? $event->isStopProcessing() : null,
            );

            if (null !== $event->getExcludedCouponIds()) {
                $this->couponExclusionWriter->replace($coupon->getId(), $event->getExcludedCouponIds());
            }

            $connection->commit();
        } catch (\Throwable $throwable) {
            $connection->rollBack();

            throw $throwable;
        }

        $event->setCouponModel($coupon);
    }

    /**
     * Call the Model and delegate the create or delete action
     * Feed the Event with the updated model.
     *
     * @param CouponModel               $coupon Model to save
     * @param CouponCreateOrUpdateEvent $event  Event containing data
     *
     * @throws \Exception
     */
    protected function createOrUpdateCondition(CouponModel $coupon, CouponCreateOrUpdateEvent $event, EventDispatcherInterface $dispatcher): void
    {
        $conditionFactory = $this->conditionFactory;

        $coupon->createOrUpdateConditions(
            $conditionFactory->serializeConditionCollection($event->getConditions()),
            $event->getLocale(),
        );

        $event->setCouponModel($coupon);
    }

    public function checkFreePostage(OrderEvent $event): void
    {
        $cart = $this->getSession()?->getSessionCart($this->dispatcher);

        if ($cart instanceof Cart && $this->couponManager->isCouponRemovingPostage($cart)) {
            // The coupon offers the carrier; the surcharges of the products stay due.
            $surcharge = $this->surchargeLeftByTheCoupon($cart);

            $cart->setPostage(null !== $surcharge ? (string) $surcharge->getAmount() : null)
                ->setPostageTax(null !== $surcharge ? (string) $surcharge->getAmountTax() : null)
                ->setPostageTaxRuleTitle($surcharge?->getTaxRuleTitle())
                ->save();

            $event->stopPropagation();
        }
    }

    public function forceFreePostage(mixed $event): void
    {
        $cart = $this->getSession()?->getSessionCart($this->dispatcher);

        if ($cart instanceof Cart && !$this->quoteCartGuard?->isQuoteCart($cart) && $this->couponManager->isCouponRemovingPostage($cart)) {
            // The coupon offers the carrier; the surcharges of the products stay due.
            $surcharge = $this->surchargeLeftByTheCoupon($cart);

            $cart->setPostage(null !== $surcharge ? (string) $surcharge->getAmount() : null)
                ->setPostageTax(null !== $surcharge ? (string) $surcharge->getAmountTax() : null)
                ->setPostageTaxRuleTitle($surcharge?->getTaxRuleTitle())
                ->save();

            $event->stopPropagation();
        }
    }

    /**
     * @throws \Exception if something goes wrong
     */
    public function afterOrder(OrderEvent $event, $eventName, EventDispatcherInterface $dispatcher): void
    {
        // An order placed from a quote carries the discount of the quote, never a coupon.
        if (null !== $event->getOrder()->getQuoteId()) {
            return;
        }

        $consumedCoupons = $this->couponManager->getCouponsKept();

        if ([] === $consumedCoupons) {
            return;
        }

        // Nor is a coupon of the session played again on an order placed from an approval request:
        // it carries the coupons frozen with the request, recorded when it was placed. Asked only
        // when the session holds a coupon, so an order without one reads nothing more.
        if (OrderApprovalRequestQuery::create()->filterByOrderId($event->getOrder()->getId())->exists()) {
            return;
        }
        $con = Propel::getWriteConnection(OrderCouponTableMap::DATABASE_NAME);
        $con->beginTransaction();

        $order = $event->getOrder();
        $refusedCoupon = null;

        try {
            $couponsToRecord = [];
            $orderSaleUnitId = null === $order->getSaleUnitId() ? null : (int) $order->getSaleUnitId();

            foreach ($consumedCoupons as $consumedCoupon) {
                $couponModel = $this->resolveCouponModel($consumedCoupon, $orderSaleUnitId);

                if (null === $couponModel) {
                    Tlog::getInstance()->warning(
                        \sprintf('Coupon "%s" could not be resolved when recording the order coupons', $consumedCoupon->getCode()),
                    );

                    continue;
                }

                // The checkout read the usages left before the order existed, and so
                // did any other checkout placing an order at the same time. They are
                // read again under a lock on the coupon row, held until the lines
                // below are written: the next order to record this coupon waits, then
                // sees the usage this one holds.
                if (!$couponModel->isUsageUnlimited()) {
                    CouponQuery::create()->lockForUsageCheck($couponModel, $con);

                    if ($couponModel->getUsagesLeftForANewOrder($order->getCustomerId()) <= 0) {
                        $refusedCoupon = $couponModel;

                        break;
                    }
                }

                $couponsToRecord[] = [$consumedCoupon, $couponModel];
            }

            if (null !== $refusedCoupon) {
                $couponsToRecord = [];
            }

            foreach ($couponsToRecord as [$consumedCoupon, $couponModel]) {
                /* memorize coupon. Its usage is not counted yet: this is done when the order is paid. */
                $this->orderCouponWriter->write(
                    $order,
                    $couponModel,
                    (string) MoneyRounding::toTheCent($consumedCoupon->exec()),
                    $this->getSession()?->getLang()?->getLocale(),
                );
            }

            $con->commit();
        } catch (\Throwable $ex) {
            $con->rollBack();

            throw $ex;
        }

        if (null !== $refusedCoupon) {
            // The order was priced with a coupon it can no longer have: it does not
            // go to the payment.
            $order->setCancelled($dispatcher);

            throw new CouponNoUsageLeftException((string) ($refusedCoupon->getCode() ?: $refusedCoupon->getTitle()));
        }

        // Clear all coupons.
        $dispatcher->dispatch(new Event(), TheliaEvents::COUPON_CLEAR_ALL);
    }

    /**
     * Counts the usage of the coupons of an order as soon as the order is paid, and gives it back to
     * the coupons when the order is no longer paid: canceled, refunded, or back to the "not paid" status.
     *
     * Any other status, a custom one for example, leaves the coupon usage count unchanged.
     *
     * @throws \Exception
     * @throws PropelException
     */
    public function orderStatusChange(OrderEvent $event, string $eventName, EventDispatcherInterface $dispatcher): void
    {
        $order = $event->getOrder();

        // The order is no longer paid ?
        if ($order->isNotPaid() || $order->isCancelled() || $order->isRefunded()) {
            $this->couponUsageManager->release($order);
        } elseif ($order->isPaid(false)) {
            $this->couponUsageManager->consume($order);
        }
    }

    /**
     * The coupon row a coupon built for the checkout came from: by id when the
     * instance carries one, by code otherwise, on the sale unit of the order. An
     * automatic promotion has no code, so the id is the only reliable link.
     */
    protected function resolveCouponModel(CouponInterface $coupon, ?int $saleUnitId = null): ?CouponModel
    {
        if ($coupon instanceof CouponAbstract && null !== $coupon->getCouponModelId()) {
            return CouponQuery::create()->findPk($coupon->getCouponModelId());
        }

        if ('' !== $coupon->getCode()) {
            return CouponQuery::create()->findOneByCodeForSaleUnit($coupon->getCode(), $saleUnitId);
        }

        return null;
    }

    /**
     * The codes given back to the buyer of an unpaid order are for the cart of that order: they do
     * not follow the buyer to the next one, once the order is paid or its cart let go.
     */
    public function leaveTheCodesOfAnUnpaidOrder(): void
    {
        $session = $this->getSession();
        $givenBack = $session?->get(UnpaidOrderCoupons::GIVEN_BACK_SESSION_KEY);

        if (null === $givenBack) {
            return;
        }

        $session->setConsumedCoupons(array_diff($session->getConsumedCoupons() ?? [], $givenBack['codes']));
        $session->remove(UnpaidOrderCoupons::GIVEN_BACK_SESSION_KEY);
        $this->couponManager->invalidateCurrentCoupons();
    }

    public static function getSubscribedEvents(): array
    {
        return [
            TheliaEvents::COUPON_CREATE => ['create', 128],
            TheliaEvents::COUPON_UPDATE => ['update', 128],
            TheliaEvents::COUPON_DELETE => ['delete', 128],
            TheliaEvents::COUPON_CONSUME => ['consume', 128],
            TheliaEvents::COUPON_CLEAR_ALL => ['clearAllCoupons', 128],
            TheliaEvents::COUPON_CONDITION_UPDATE => ['updateCondition', 128],
            // After Action\Cart::createEmptyCart() (128): the session holds the next cart.
            TheliaEvents::CART_CREATE_NEW => ['leaveTheCodesOfAnUnpaidOrder', 10],
            TheliaEvents::ORDER_SET_POSTAGE => ['forceFreePostage', 132],
            TheliaEvents::CART_SET_POSTAGE => ['forceFreePostage', 132],
            // Before Action\Order::orderBeforePayment (128): an order refused for a
            // coupon it can no longer have sends no confirmation e-mail.
            TheliaEvents::ORDER_BEFORE_PAYMENT => ['afterOrder', 130],
            TheliaEvents::ORDER_UPDATE_STATUS => ['orderStatusChange', 10],
            TheliaEvents::CART_ADDITEM => ['updateOrderDiscount', 10],
            TheliaEvents::CART_UPDATEITEM => ['updateOrderDiscount', 10],
            // A line the rules of its combination brought down or removed, on a cart
            // read back (restored, checked before the checkout): the buyer did not touch it.
            TheliaEvents::CART_ITEM_QUANTITY_ADJUSTED => ['updateDiscountOfAnAdjustedCart', 10],
            // After Action\Cart::followSaleUnit() (128), which may reprice the cart.
            TheliaEvents::CART_FOLLOW_SALE_UNIT => ['priceACartAdjustedWhileRestored', 10],
            TheliaEvents::CART_DELETEITEM => ['updateOrderDiscount', 10],
            // After the lines took the stock and the prices of the new unit, before the
            // summary of the switch is written (0).
            TheliaEvents::CART_SALE_UNIT_SWITCHED => ['resolveCouponsOnTheNewSaleUnit', 10],
            TheliaEvents::CART_LINES_REPRICED => ['updateOrderDiscount', 10],
            TheliaEvents::CART_LINES_REMOVED => ['updateOrderDiscount', 10],
            TheliaEvents::CUSTOMER_LOGIN => ['updateOrderDiscount', 10],
            // After Action\Cart::updateCart() (128) wrote the lines in the new currency.
            TheliaEvents::CHANGE_DEFAULT_CURRENCY => ['updateOrderDiscount', 10],
            AddressEvent::POST_UPDATE => ['updateOrderDiscount', 10],
            // The promotions conditioned on the shipping choice (MatchDeliveryModules,
            // delivery country) must follow the checkout selections. Priority 10 runs
            // after Action\Cart (128) has written the selection on the cart.
            TheliaEvents::CART_SET_DELIVERY_MODULE => ['updateOrderDiscount', 10],
            TheliaEvents::CART_SET_DELIVERY_ADDRESS => ['updateOrderDiscount', 10],
            TheliaEvents::CART_SET_DELIVERY_ADDRESS_MANUAL => ['updateOrderDiscount', 10],
            TheliaEvents::CART_SET_INVOICE_ADDRESS => ['updateOrderDiscount', 10],
            TheliaEvents::CART_SET_INVOICE_ADDRESS_MANUAL => ['updateOrderDiscount', 10],
            // The buyer can sit on the payment page long after the last cart change,
            // and an automatic promotion can stop applying in the meantime: disabled
            // by the merchant, expired, or out of stock for its offered product.
            // 200 runs before Action\Order::create (128), so the order is built from a
            // cart whose discount and offered lines are the ones that still hold.
            TheliaEvents::ORDER_PAY => ['reconcileBeforeOrder', 200],
            // A verification answer can flip the exemption of the cart already priced:
            // 10 runs after Action\VatVerification::record (128) has written it.
            TheliaEvents::VAT_NUMBER_VERIFIED => ['reconcileWithVatExemption', 10],
        ];
    }

    /**
     * Returns the session from the current request, and nothing at all when the request
     * has none.
     *
     * A request with no session is not the same thing as a session that has not started,
     * and Request::getSession() throws on the first rather than answering null. The front
     * API is stateless, so every coupon listener on the path of a cart change used to end
     * a perfectly valid request in "Session has not been set" instead of in the nothing
     * they have to do without one.
     */
    protected function getSession(): ?Session
    {
        $request = $this->requestStack->getMainRequest();

        if (null === $request || !$request->hasSession()) {
            return null;
        }

        $session = $request->getSession();

        return $session instanceof Session ? $session : null;
    }
}
