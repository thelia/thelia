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

use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Exception\PropelException;
use Thelia\Model\Coupon;
use Thelia\Model\CouponCountryQuery;
use Thelia\Model\CouponI18n;
use Thelia\Model\CouponI18nQuery;
use Thelia\Model\CouponModuleQuery;
use Thelia\Model\Lang;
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
        $coupon->setLocale($locale);
        $wording = $this->wordingOf($coupon, $locale);

        $orderCoupon = new OrderCoupon();
        $orderCoupon->setOrder($order)
            ->setUsageCanceled(1)
            ->setCouponId($coupon->getId())
            ->setCode($coupon->getCode())
            ->setType($coupon->getType())
            ->setAmount($amount)
            ->setTitle($wording?->getTitle() ?? (string) $coupon->getCode())
            ->setShortDescription($wording?->getShortDescription() ?? '')
            ->setDescription($wording?->getDescription() ?? '')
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

    /**
     * The wording an order keeps of a coupon: in the language of the buyer, or else in the
     * default one, or else in any language it was written in. A coupon is often written in
     * one language only, and an order cannot be recorded without its title.
     */
    private function wordingOf(Coupon $coupon, ?string $locale): ?CouponI18n
    {
        foreach ([$locale, Lang::getDefaultLanguage()->getLocale()] as $candidate) {
            $wording = null === $candidate ? null : CouponI18nQuery::create()->findPk([$coupon->getId(), $candidate]);

            if ($wording instanceof CouponI18n && '' !== (string) $wording->getTitle()) {
                return $wording;
            }
        }

        return CouponI18nQuery::create()
            ->filterById($coupon->getId())
            ->filterByTitle('', Criteria::GREATER_THAN)
            ->orderByLocale()
            ->findOne();
    }
}
