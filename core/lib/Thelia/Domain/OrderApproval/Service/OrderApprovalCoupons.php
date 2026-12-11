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
use Thelia\Domain\Pricing\MoneyRounding;
use Thelia\Domain\Promotion\Coupon\Exception\CouponNoUsageLeftException;
use Thelia\Domain\Promotion\Coupon\Service\CouponManager;
use Thelia\Domain\Promotion\Coupon\Service\OrderCouponWriter;
use Thelia\Domain\Promotion\Coupon\Type\CouponAbstract;
use Thelia\Model\Coupon;
use Thelia\Model\CouponQuery;
use Thelia\Model\Order;
use Thelia\Model\OrderApprovalRequestCoupon;
use Thelia\Model\OrderApprovalRequestCouponQuery;

/**
 * The coupons whose discount a request freezes.
 *
 * The coupon is not played again when the cart is rebuilt: the discount stays the one the
 * approver saw. A request waiting for a decision, or accepted and not ordered yet, holds a usage
 * of each limited coupon it froze, as an unpaid order does: another cart cannot spend it in the
 * meantime. The order placed from the request writes the coupons with their frozen amounts, and
 * their usage is counted when it is paid, like the coupons of any order. A request rejected,
 * expired or closed holds nothing.
 */
final readonly class OrderApprovalCoupons
{
    public function __construct(
        private CouponManager $couponManager,
        private OrderCouponWriter $orderCouponWriter,
    ) {
    }

    /**
     * The coupons the checkout keeps for the cart being paid, with what each takes off it. Read
     * before the cart is emptied.
     *
     * @return list<array{couponId: int, code: string|null, amount: string}>
     */
    public function keptForTheCart(): array
    {
        $kept = [];

        foreach ($this->couponManager->getCouponsKept() as $coupon) {
            if (!$coupon instanceof CouponAbstract || null === $coupon->getCouponModelId()) {
                continue;
            }

            $kept[] = [
                'couponId' => (int) $coupon->getCouponModelId(),
                'code' => '' === (string) $coupon->getCode() ? null : (string) $coupon->getCode(),
                'amount' => OrderApprovalAmount::fromFloat(MoneyRounding::toTheCent($coupon->exec())),
            ];
        }

        return $kept;
    }

    /**
     * Inside the transaction of the request: a limited coupon is read under a lock on its row, and
     * the request is refused when another order or request took its last usage meanwhile.
     *
     * @param list<array{couponId: int, code: string|null, amount: string}> $coupons
     *
     * @throws CouponNoUsageLeftException
     * @throws PropelException
     */
    public function freeze(int $requestId, int $customerId, int $cartId, array $coupons, ConnectionInterface $connection): void
    {
        foreach ($coupons as $frozen) {
            $coupon = CouponQuery::create()->findPk($frozen['couponId'], $connection);

            if (null === $coupon) {
                continue;
            }

            $this->refuseWithoutAUsageLeft($coupon, $customerId, $cartId, $connection);

            (new OrderApprovalRequestCoupon())
                ->setOrderApprovalRequestId($requestId)
                ->setCouponId((int) $coupon->getId())
                ->setCode($frozen['code'])
                ->setAmount(null)->setAmount($frozen['amount'])
                ->save($connection);
        }
    }

    /**
     * Inside the transaction of the order, once the request is claimed by it: the request no
     * longer holds the usages, the order does, through the coupons it now names.
     *
     * @throws CouponNoUsageLeftException
     * @throws PropelException
     */
    public function recordOn(Order $order, int $requestId, ?string $locale, ConnectionInterface $connection): void
    {
        $frozenCoupons = OrderApprovalRequestCouponQuery::create()
            ->filterByOrderApprovalRequestId($requestId)
            ->orderById()
            ->find($connection);

        foreach ($frozenCoupons as $frozen) {
            $coupon = null === $frozen->getCouponId() ? null : CouponQuery::create()->findPk($frozen->getCouponId(), $connection);

            // Deleted since: nothing left to count a usage of; the discount stays frozen.
            if (null === $coupon) {
                continue;
            }

            $this->refuseWithoutAUsageLeft($coupon, (int) $order->getCustomerId(), null, $connection);
            $this->orderCouponWriter->write($order, $coupon, OrderApprovalAmount::normalize($frozen->getAmount()), $locale, $connection);
        }
    }

    /**
     * @throws CouponNoUsageLeftException
     */
    private function refuseWithoutAUsageLeft(Coupon $coupon, int $customerId, ?int $cartId, ConnectionInterface $connection): void
    {
        if ($coupon->isUsageUnlimited()) {
            return;
        }

        CouponQuery::create()->lockForUsageCheck($coupon, $connection);

        if ($coupon->getUsagesLeftForANewOrder($customerId, $cartId) <= 0) {
            throw new CouponNoUsageLeftException((string) ($coupon->getCode() ?: $coupon->getTitle()));
        }
    }
}
