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

namespace Thelia\Domain\Promotion\Coupon\Service;

use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Exception\PropelException;
use Thelia\Model\Coupon;
use Thelia\Model\CouponCountryQuery;
use Thelia\Model\CouponModuleQuery;
use Thelia\Model\Order;
use Thelia\Model\OrderCoupon;
use Thelia\Model\OrderCouponCountry;
use Thelia\Model\OrderCouponModule;

/**
 * Writes the copy of a coupon an order keeps: what the coupon was when the order took it, the
 * amount it took off, and the countries and carriers its free delivery covered.
 *
 * Its usage is not counted here: the line is written uncounted, and counted once the order is
 * paid ({@see OrderCouponUsageManager}).
 */
final readonly class OrderCouponWriter
{
    /**
     * @param string $amount what the coupon took off the order, in the currency of the order
     *
     * @throws PropelException
     */
    public function write(Order $order, Coupon $coupon, string $amount, ?string $locale, ?ConnectionInterface $connection = null): OrderCoupon
    {
        // A coupon not translated in the language of the order still gives the order its copy:
        // named by its code, its descriptions left empty.
        $coupon->setLocale($locale);

        $orderCoupon = new OrderCoupon();
        $orderCoupon->setOrder($order)
            ->setUsageCanceled(1)
            ->setCouponId($coupon->getId())
            ->setCode($coupon->getCode())
            ->setType($coupon->getType())
            ->setAmount($amount)
            ->setTitle($coupon->getTitle() ?? (string) $coupon->getCode())
            ->setShortDescription($coupon->getShortDescription() ?? '')
            ->setDescription($coupon->getDescription() ?? '')
            ->setStartDate($coupon->getStartDate())
            ->setExpirationDate($coupon->getExpirationDate())
            ->setIsCumulative($coupon->getIsCumulative())
            ->setIsRemovingPostage($coupon->getIsRemovingPostage())
            ->setIsAvailableOnSpecialOffers($coupon->getIsAvailableOnSpecialOffers())
            ->setSerializedConditions($coupon->getSerializedConditions())
            ->setSerializedEffects($coupon->getSerializedEffects())
            ->setPerCustomerUsageCount($coupon->getPerCustomerUsageCount());
        $orderCoupon->save($connection);

        foreach (CouponCountryQuery::create()->filterByCouponId($coupon->getId())->find($connection) as $couponCountry) {
            (new OrderCouponCountry())
                ->setCouponId($orderCoupon->getId())
                ->setCountryId($couponCountry->getCountryId())
                ->save($connection);
        }

        foreach (CouponModuleQuery::create()->filterByCouponId($coupon->getId())->find($connection) as $couponModule) {
            (new OrderCouponModule())
                ->setCouponId($orderCoupon->getId())
                ->setModuleId($couponModule->getModuleId())
                ->save($connection);
        }

        return $orderCoupon;
    }
}
