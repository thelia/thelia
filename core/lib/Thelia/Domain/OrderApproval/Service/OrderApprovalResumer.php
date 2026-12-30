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

use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Map\TableMap;
use Propel\Runtime\Propel;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Thelia\Domain\Catalog\Stock\StockReservationService;
use Thelia\Domain\OrderApproval\Exception\OrderApprovalInProgressException;
use Thelia\Domain\OrderApproval\Exception\OrderApprovalLinesUnavailableException;
use Thelia\Domain\OrderApproval\Exception\OrderApprovalResumeRefusedException;
use Thelia\Domain\OrderApproval\OrderApprovalActor;
use Thelia\Domain\OrderApproval\OrderApprovalEventAction;
use Thelia\Domain\OrderApproval\OrderApprovalStatus;
use Thelia\Model\AddressQuery;
use Thelia\Model\Cart;
use Thelia\Model\CartAddress;
use Thelia\Model\CartQuery;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Customer;
use Thelia\Model\CustomerPaymentMethodQuery;
use Thelia\Model\CustomerTitleQuery;
use Thelia\Model\DeliverySlotQuery;
use Thelia\Model\GiftWrappingQuery;
use Thelia\Model\Map\OrderApprovalRequestTableMap;
use Thelia\Model\OrderApprovalRequest;
use Thelia\Model\OrderApprovalRequestItemQuery;
use Thelia\Model\OrderApprovalRequestQuery;

/**
 * Rebuilds the cart of an accepted request from the signed link mailed to the buyer, at the
 * frozen prices, for the buyer to pay it.
 *
 * The link is the only way in, and it is refused the same way whatever is wrong with it: a
 * signature forged or altered, a link expired, a request of another buyer, a request that is not
 * accepted or already ordered. The amounts are read from the request, never from the link.
 *
 * Used twice, the link hands back the cart it rebuilt the first time, as long as that cart still
 * holds what was approved: one request, one cart, and the placement claims the request so that it
 * gives one order (see {@see OrderApprovalPlacement::claim()}). Works without a session: the theme
 * puts the cart in its session and sends the buyer to the payment step.
 */
final readonly class OrderApprovalResumer
{
    private const float LOCK_TTL_SECONDS = 30.0;

    public function __construct(
        private OrderApprovalLinks $links,
        private OrderApprovalLineInspector $lineInspector,
        private OrderApprovalPlacement $placement,
        private OrderApprovalHistory $history,
        private LockFactory $lockFactory,
        private ClockInterface $clock,
        private RequestStack $requestStack,
        #[Autowire(service: 'limiter.order_approval_resume_per_client')]
        private ?RateLimiterFactoryInterface $perClientLimiter = null,
        private ?StockReservationService $stockReservation = null,
    ) {
    }

    /**
     * @param string $signedUrl the whole URL the buyer followed, query included
     *
     * @throws OrderApprovalResumeRefusedException    whatever is wrong with the link
     * @throws OrderApprovalLinesUnavailableException a product of the request is no longer sold
     * @throws OrderApprovalInProgressException       the same link is being followed at this very moment
     */
    public function resume(string $signedUrl, Customer $customer): Cart
    {
        // Spent before the signature is checked: a caller pays the same whether or not the link holds.
        $clientIp = $this->requestStack->getMainRequest()?->getClientIp();

        if (null !== $clientIp && null !== $this->perClientLimiter && !$this->perClientLimiter->create($clientIp)->consume()->isAccepted()) {
            throw new OrderApprovalResumeRefusedException();
        }

        $requestId = $this->links->requestIdOfResumeUrl($signedUrl) ?? throw new OrderApprovalResumeRefusedException();

        $lock = $this->lockFactory->createLock('thelia.order_approval.'.$requestId, self::LOCK_TTL_SECONDS);

        if (!$lock->acquire()) {
            throw new OrderApprovalInProgressException();
        }

        try {
            $request = OrderApprovalRequestQuery::create()->findPk($requestId);
            $request?->reload();

            if (null === $request
                || (int) $request->getCustomerId() !== (int) $customer->getId()
                || OrderApprovalStatus::Accepted->value !== $request->getStatus()
                || null !== $request->getOrderId()
            ) {
                throw new OrderApprovalResumeRefusedException();
            }

            $cart = $this->cartAlreadyRebuiltFrom($request) ?? $this->rebuild($request, $customer);
            $this->releaseTheStockTheBuyerHolds($request, $customer);

            return $cart;
        } finally {
            $lock->release();
        }
    }

    /**
     * What the ordinary carts of the buyer hold of the approved lines would refuse them the payment.
     */
    private function releaseTheStockTheBuyerHolds(OrderApprovalRequest $request, Customer $customer): void
    {
        if (null === $this->stockReservation || !$this->stockReservation->isActive()) {
            return;
        }

        $saleElementIds = OrderApprovalRequestItemQuery::create()
            ->filterByOrderApprovalRequestId((int) $request->getId())
            ->filterByProductSaleElementsId(null, Criteria::ISNOTNULL)
            ->select(['ProductSaleElementsId'])
            ->find()
            ->getData();

        $connection = Propel::getWriteConnection(OrderApprovalRequestTableMap::DATABASE_NAME);
        $connection->beginTransaction();

        try {
            $this->stockReservation->releaseOrdinaryCartsOf((int) $customer->getId(), array_values(array_unique(array_map('intval', $saleElementIds))), [], $connection);
            $connection->commit();
        } catch (\Throwable $throwable) {
            $connection->rollBack();

            throw $throwable;
        }
    }

    private function cartAlreadyRebuiltFrom(OrderApprovalRequest $request): ?Cart
    {
        $cart = CartQuery::create()
            ->filterByOrderApprovalRequestId((int) $request->getId())
            ->filterByCustomerId((int) $request->getCustomerId())
            ->orderById(Criteria::DESC)
            ->findOne();

        if (null === $cart) {
            return null;
        }

        if ($this->placement->isStillApproved($cart)) {
            return $cart;
        }

        $this->placement->releaseAtTodaysPrices($cart);

        return null;
    }

    private function rebuild(OrderApprovalRequest $request, Customer $customer): Cart
    {
        $unavailable = array_values(array_filter($this->lineInspector->linesOf($request), static fn ($line): bool => null === $line->productSaleElementsId || null === $line->productId));

        if ([] !== $unavailable) {
            throw new OrderApprovalLinesUnavailableException($unavailable);
        }

        $connection = Propel::getWriteConnection(OrderApprovalRequestTableMap::DATABASE_NAME);
        $connection->beginTransaction();

        try {
            $delivery = $this->address($request->getDeliveryAddress(), $connection);
            $invoice = $this->address($request->getInvoiceAddress(), $connection);

            $cart = (new Cart())
                ->setToken(bin2hex(random_bytes(32)))
                ->setCustomerId((int) $customer->getId())
                ->setCurrencyId((int) $request->getCurrencyId())
                ->setAddressDeliveryId($delivery?->getId())
                ->setAddressInvoiceId($invoice?->getId())
                ->setDeliveryModuleId($request->getDeliveryModuleId())
                ->setPaymentModuleId($request->getPaymentModuleId())
                ->setCustomerPaymentMethodId($this->existing($request->getCustomerPaymentMethodId(), CustomerPaymentMethodQuery::class))
                // Through null first: a value equal to the default of the model would otherwise be left
                // out of the insert, and the column of the table, which has no default, would stay empty.
                ->setPostage(null)->setPostage(OrderApprovalAmount::normalize($request->getPostage()))
                ->setPostageTax(null)->setPostageTax(OrderApprovalAmount::normalize($request->getPostageTax()))
                ->setPostageTaxRuleTitle($request->getPostageTaxRuleTitle())
                ->setDiscount(null)->setDiscount(OrderApprovalAmount::normalize($request->getDiscount()))
                ->setGiftWrappingId($this->existing($request->getGiftWrappingId(), GiftWrappingQuery::class))
                ->setGiftMessage($request->getGiftMessage())
                ->setDeliveryDate($request->getDeliveryDate())
                ->setDeliverySlotId($this->existing($request->getDeliverySlotId(), DeliverySlotQuery::class))
                ->setQuoteId($request->getQuoteId())
                ->setQuoteRevision($request->getQuoteRevision())
                ->setSaleUnitId($request->getSaleUnitId())
                ->setOrderApprovalRequestId((int) $request->getId());
            $cart->save($connection);

            $this->insertLines($request, (int) $cart->getId(), $connection);
            $this->history->record((int) $request->getId(), OrderApprovalEventAction::Resumed, OrderApprovalActor::customer($customer), null, $connection);

            $connection->commit();
        } catch (\Throwable $throwable) {
            $connection->rollBack();

            throw $throwable;
        }

        return $cart;
    }

    /**
     * The frozen lines, written to the cart in one statement, at the frozen prices.
     */
    private function insertLines(OrderApprovalRequest $request, int $cartId, ConnectionInterface $connection): void
    {
        $items = OrderApprovalRequestItemQuery::create()
            ->filterByOrderApprovalRequestId((int) $request->getId())
            ->orderByPosition()
            ->orderById()
            ->find($connection);

        if (0 === $items->count()) {
            return;
        }

        $now = $this->clock->now();
        $endOfLife = $now->modify(\sprintf('+%d seconds', (int) ConfigQuery::read('cart.priceEOF', 60 * 60 * 24 * 30)))->format('Y-m-d H:i:s');
        $columns = ['cart_id', 'product_id', 'quantity', 'product_sale_elements_id', 'price', 'promo_price', 'price_end_of_life', 'promo', 'is_offered', 'offered_by_coupon_id', 'bundle_composition', 'price_list_id', 'subscription_plan_id', 'quote_item_id', 'created_at', 'updated_at'];
        $row = '('.implode(', ', array_fill(0, \count($columns), '?')).')';
        $values = [];

        foreach ($items as $item) {
            array_push(
                $values,
                $cartId,
                (int) $item->getProductId(),
                (float) $item->getQuantity(),
                (int) $item->getProductSaleElementsId(),
                OrderApprovalAmount::normalize($item->getPrice()),
                OrderApprovalAmount::normalize($item->getPromoPrice()),
                $endOfLife,
                (int) $item->getPromo(),
                (int) $item->getIsOffered(),
                $item->getOfferedByCouponId(),
                $item->getBundleComposition(),
                $item->getPriceListId(),
                $item->getSubscriptionPlanId(),
                $item->getQuoteItemId(),
                $now->format('Y-m-d H:i:s'),
                $now->format('Y-m-d H:i:s'),
            );
        }

        $connection->prepare('INSERT INTO cart_item ('.implode(', ', $columns).') VALUES '.implode(', ', array_fill(0, $items->count(), $row)))->execute($values);
    }

    /**
     * A copy of a frozen address for the rebuilt cart; the address of the book it was copied from
     * is named only while it still exists.
     */
    private function address(?string $snapshot, ConnectionInterface $connection): ?CartAddress
    {
        $fields = null === $snapshot ? null : json_decode($snapshot, true);

        if (!\is_array($fields) || !isset($fields['country_id'])) {
            return null;
        }

        $address = new CartAddress();
        $address->fromArray($fields, TableMap::TYPE_FIELDNAME);
        $address->setAddressId($this->existing($address->getAddressId(), AddressQuery::class));
        $address->setCustomerTitleId($this->existing($address->getCustomerTitleId(), CustomerTitleQuery::class));
        $address->save($connection);

        return $address;
    }

    /**
     * @param class-string $queryClass a Propel query class
     */
    private function existing(?int $id, string $queryClass): ?int
    {
        if (null === $id) {
            return null;
        }

        /** @var \Propel\Runtime\ActiveQuery\ModelCriteria $query */
        $query = $queryClass::create();

        return null === $query->findPk($id) ? null : $id;
    }
}
