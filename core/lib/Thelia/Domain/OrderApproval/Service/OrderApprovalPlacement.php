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

namespace Thelia\Domain\OrderApproval\Service;

use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Exception\PropelException;
use Thelia\Domain\Cart\Service\CartLinePricer;
use Thelia\Domain\Catalog\Stock\StockReservationService;
use Thelia\Domain\OrderApproval\DTO\ApprovedPlacement;
use Thelia\Domain\OrderApproval\Exception\OrderApprovalAlreadyDecidedException;
use Thelia\Domain\OrderApproval\OrderApprovalActor;
use Thelia\Domain\OrderApproval\OrderApprovalEventAction;
use Thelia\Domain\OrderApproval\OrderApprovalStatus;
use Thelia\Domain\Promotion\Coupon\Exception\CouponNoUsageLeftException;
use Thelia\Domain\SaleUnit\SaleUnitContext;
use Thelia\Model\Cart;
use Thelia\Model\CartItem;
use Thelia\Model\CartItemQuery;
use Thelia\Model\CartQuery;
use Thelia\Model\Currency;
use Thelia\Model\Order;
use Thelia\Model\OrderApprovalRequest;
use Thelia\Model\OrderApprovalRequestItem;
use Thelia\Model\OrderApprovalRequestItemQuery;
use Thelia\Model\OrderApprovalRequestQuery;
use Thelia\Model\OrderQuery;

/**
 * What the placement of an order asks about a cart rebuilt from an accepted request.
 *
 * A cart that names no request — every cart but those — costs nothing here: the column is read
 * off the cart already loaded. A cart that names one is still approved while it holds exactly the
 * frozen lines, at the frozen prices and discount, in the frozen currency, shipped by the frozen carrier to the
 * frozen delivery address, under the VAT regime it was frozen in, and while the request is accepted
 * and not ordered from another cart. Its order is then written in the frozen currency with the frozen taxes,
 * and claims the request inside its own transaction: a second order of the same request is
 * refused by the database, whatever the server it runs on.
 *
 * A cart the buyer changed since is no longer approved: it loses the request and is ordered
 * like any other cart, its prices settled again and the limits of the buyer judged again. The
 * delivery counts as much as the lines: the approver decided on where the order goes, and the
 * frozen postage and taxes were quoted for that address and that carrier.
 */
final readonly class OrderApprovalPlacement
{
    public function __construct(
        private OrderApprovalHistory $history,
        private OrderApprovalCoupons $coupons,
        private ?StockReservationService $stockReservation = null,
        private ?CartLinePricer $cartLinePricer = null,
        private ?SaleUnitContext $saleUnitContext = null,
    ) {
    }

    /**
     * @throws PropelException
     */
    public function prepare(Cart $cart): ?ApprovedPlacement
    {
        if (null === $cart->getOrderApprovalRequestId()) {
            return null;
        }

        $request = $this->stillApprovedRequestOf($cart);

        if (null === $request) {
            $this->release($cart);

            return null;
        }

        $taxes = [];
        $items = $this->itemsOf($request);

        foreach ($this->linesOf($cart) as $index => $line) {
            /** @var list<array{title: string|null, description: string|null, amount: string, promo_amount: string, tax_rate?: string|null, tax_country?: string|null}> $frozen */
            $frozen = json_decode((string) $items[$index]->getTaxes(), true) ?: [];
            $taxes[(int) $line->getId()] = $frozen;
        }

        $giftWrapping = null === $request->getGiftWrapping() ? null : json_decode($request->getGiftWrapping(), true);

        return new ApprovedPlacement(
            (int) $request->getId(),
            $request->getCurrency() ?? throw new \LogicException('A request is frozen in a currency.'),
            $taxes,
            OrderApprovalAmount::normalize($request->getPostage()),
            OrderApprovalAmount::normalize($request->getPostageTax()),
            $request->getPostageTaxRuleTitle(),
            \is_array($giftWrapping) ? $giftWrapping : null,
        );
    }

    /**
     * Whether the cart still holds what its request approved; a cart naming no request is not approved.
     *
     * @throws PropelException
     */
    public function isStillApproved(Cart $cart): bool
    {
        return null !== $cart->getOrderApprovalRequestId() && null !== $this->stillApprovedRequestOf($cart);
    }

    /**
     * The cart no longer stands for its request: its prices are settled again from now on, and what
     * was frozen for the request alone leaves it. The coupons of the session were let go when the
     * request was made: a discount, an offered line or a free delivery left on the cart would be
     * explained by nothing. The promotions that still apply give theirs back when the cart is priced.
     * The cart of a quote keeps the discount and the delivery that were agreed.
     *
     * @throws PropelException
     */
    public function release(Cart $cart, ?ConnectionInterface $connection = null): void
    {
        if (null === $cart->getOrderApprovalRequestId()) {
            return;
        }

        $cart->setOrderApprovalRequestId(null);

        if (null === $cart->getQuoteId()) {
            foreach (CartItemQuery::create()->filterByCartId((int) $cart->getId())->filterByIsOffered(1)->find($connection) as $gift) {
                $held = $this->stockReservation?->heldLinesOf((int) $cart->getId(), (int) $gift->getId()) ?? [];
                $gift->delete($connection);
                $this->stockReservation?->announceReleased((int) $cart->getId(), $held);
            }

            $cart->clearCartItems();
            $cart->setDiscount('0');

            // No postage at all is what makes the payment quote the delivery again.
            if (OrderApprovalAmount::isZero(OrderApprovalAmount::normalize($cart->getPostage()))) {
                $cart->setPostage(null)->setPostageTax(null)->setPostageTaxRuleTitle(null);
            }
        }

        $cart->save($connection);
    }

    /**
     * {@see release()} away from the payment, which would have priced the lines again: the cart goes
     * back to its buyer as an ordinary one, so its lines leave their frozen prices here, for those of
     * the sale unit it is bought on.
     *
     * @throws PropelException
     */
    public function releaseAtTodaysPrices(Cart $cart): void
    {
        $this->release($cart);
        $this->priceAtTodaysPrices($cart);
    }

    /**
     * @throws PropelException
     */
    public function priceAtTodaysPrices(Cart $cart): void
    {
        $cart->clearCartItems();

        $currentSaleUnit = $this->saleUnitContext?->getSaleUnit();
        $saleUnit = $cart->getSaleUnit();
        $this->saleUnitContext?->setSaleUnit(true === $saleUnit?->getActive() ? $saleUnit : null);

        try {
            $this->cartLinePricer?->reprice($cart, $cart->getCurrency() ?? Currency::getDefaultCurrency(), $cart->getCustomer());
        } finally {
            $this->saleUnitContext?->setSaleUnit($currentSaleUnit);
        }
    }

    /**
     * {@see release()} for every cart rebuilt from the request, which the caller prices again once
     * its transaction is over ({@see priceAtTodaysPrices()}).
     *
     * @return list<Cart>
     *
     * @throws PropelException
     */
    public function releaseCartsOf(int $requestId, ConnectionInterface $connection): array
    {
        $carts = [...CartQuery::create()->filterByOrderApprovalRequestId($requestId)->find($connection)];

        foreach ($carts as $cart) {
            $this->release($cart, $connection);
        }

        return $carts;
    }

    /**
     * Inside the transaction of the order, before its reference is taken: the request is the
     * order's, once. A second order of the same request — another node, a link used twice — finds
     * it claimed and is rolled back.
     *
     * @throws OrderApprovalAlreadyDecidedException
     * @throws CouponNoUsageLeftException           a frozen coupon lost its last usage since, which only a change of the coupon by the shop can do
     */
    public function claim(ApprovedPlacement $placement, Order $order, ConnectionInterface $connection): void
    {
        $statement = $connection->prepare(
            'UPDATE order_approval_request SET order_id = :order_id, updated_at = NOW()
            WHERE id = :id AND order_id IS NULL AND status = :accepted',
        );
        $statement->bindValue(':order_id', (int) $order->getId(), \PDO::PARAM_INT);
        $statement->bindValue(':id', $placement->requestId, \PDO::PARAM_INT);
        $statement->bindValue(':accepted', OrderApprovalStatus::Accepted->value);
        $statement->execute();

        if (1 !== $statement->rowCount()) {
            throw new OrderApprovalAlreadyDecidedException(OrderApprovalStatus::Accepted);
        }

        $this->history->record($placement->requestId, OrderApprovalEventAction::Ordered, OrderApprovalActor::system(), (string) $order->getId(), $connection);

        // The coupons frozen with the request, at their frozen amounts: the usages the request held
        // are the order's from now on, counted when it is paid.
        $this->coupons->recordOn($order, $placement->requestId, $order->getLang()?->getLocale(), $connection);
    }

    /**
     * @throws PropelException
     */
    private function stillApprovedRequestOf(Cart $cart): ?OrderApprovalRequest
    {
        $request = OrderApprovalRequestQuery::create()->findPk((int) $cart->getOrderApprovalRequestId());

        if (null === $request) {
            return null;
        }

        $request->reload();

        if (OrderApprovalStatus::Accepted->value !== $request->getStatus()
            || !$this->isOrderedByNoOtherCart($request, $cart)
            || !$this->holdsWhatWasFrozen($cart, $request)
        ) {
            return null;
        }

        return $request;
    }

    /**
     * Whether the cart, rebuilt from the request or not, says what the request froze.
     *
     * @throws PropelException
     */
    public function holdsWhatWasFrozen(Cart $cart, OrderApprovalRequest $request): bool
    {
        return !((int) $request->getCustomerId() !== (int) $cart->getCustomerId()
            || (int) $request->getCurrencyId() !== (int) $cart->getCurrencyId()
            || (int) $request->getDeliveryModuleId() !== (int) $cart->getDeliveryModuleId()
            || OrderApprovalAmount::normalize($request->getDiscount()) !== OrderApprovalAmount::normalize($cart->getDiscount())
            || (1 === (int) $request->getVatExempted()) !== $cart->isVatExempted()
            || !$this->isShippedToTheFrozenAddress($cart, $request))
            && $this->holdsTheFrozenLines($cart, $this->itemsOf($request));
    }

    /**
     * The order of the request placed from this very cart does not take its approval away: the buyer
     * whose payment did not go through pays again, and that order is presented again or replaced. One
     * order per cart is what the placement itself holds.
     */
    private function isOrderedByNoOtherCart(OrderApprovalRequest $request, Cart $cart): bool
    {
        if (null === $request->getOrderId()) {
            return true;
        }

        return (int) OrderQuery::create()->findPk((int) $request->getOrderId())?->getCartId() === (int) $cart->getId();
    }

    /**
     * Compared field by field, as the request froze it: a cart pointed to another address of the
     * book, or whose address was edited, is no longer shipped where the approver saw. The link to
     * the address of the book is left out: the copy of the rebuilt cart loses it once that address
     * is deleted, and the address itself has not moved.
     */
    private function isShippedToTheFrozenAddress(Cart $cart, OrderApprovalRequest $request): bool
    {
        return self::comparableAddress(OrderApprovalSubmitter::snapshot($cart->getCartAddressRelatedByAddressDeliveryId()))
            === self::comparableAddress($request->getDeliveryAddress());
    }

    /**
     * @return array<string, string|null>|null
     */
    private static function comparableAddress(?string $snapshot): ?array
    {
        $fields = null === $snapshot ? null : json_decode($snapshot, true);

        if (!\is_array($fields)) {
            return null;
        }

        unset($fields['address_id']);
        ksort($fields);

        return array_map(static fn (mixed $value): ?string => null === $value || '' === $value ? null : (string) $value, $fields);
    }

    /**
     * @param list<OrderApprovalRequestItem> $items
     */
    private function holdsTheFrozenLines(Cart $cart, array $items): bool
    {
        $lines = $this->linesOf($cart);

        if (\count($lines) !== \count($items)) {
            return false;
        }

        foreach ($lines as $index => $line) {
            $item = $items[$index];

            if ((int) $line->getProductSaleElementsId() !== (int) $item->getProductSaleElementsId()
                || abs((float) $line->getQuantity() - (float) $item->getQuantity()) > 1e-9
                || OrderApprovalAmount::normalize($line->getPrice()) !== OrderApprovalAmount::normalize($item->getPrice())
                || OrderApprovalAmount::normalize($line->getPromoPrice()) !== OrderApprovalAmount::normalize($item->getPromoPrice())
                || (int) $line->getPromo() !== (int) $item->getPromo()
                || (int) $line->getIsOffered() !== (int) $item->getIsOffered()
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return list<OrderApprovalRequestItem>
     */
    private function itemsOf(OrderApprovalRequest $request): array
    {
        return [...OrderApprovalRequestItemQuery::create()
            ->filterByOrderApprovalRequestId((int) $request->getId())
            ->orderByPosition()
            ->orderById()
            ->find()];
    }

    /**
     * @return list<CartItem>
     */
    private function linesOf(Cart $cart): array
    {
        return [...CartItemQuery::create()
            ->filterByCartId((int) $cart->getId())
            ->orderById()
            ->find()];
    }
}
