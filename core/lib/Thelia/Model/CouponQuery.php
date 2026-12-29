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

namespace Thelia\Model;

use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Propel;
use Thelia\Model\Base\CouponQuery as BaseCouponQuery;
use Thelia\Model\Map\CouponCustomerCountTableMap;
use Thelia\Model\Map\CouponTableMap;

/**
 * Skeleton subclass for performing query and update operations on the 'coupon' table.
 *
 * You should add additional methods to this class to meet the
 * application requirements.  This class will only be generated as
 * long as it does not already exist in the output directory.
 */
class CouponQuery extends BaseCouponQuery
{
    /**
     * To call before a carrier is deleted. An empty list of carriers means every carrier: a promotion
     * that offered the postage on this one alone stops offering it, rather than offering it on them all.
     */
    public static function withdrawThePostageOfferedOnlyOnTheCarrier(int $moduleId, ?ConnectionInterface $connection = null): void
    {
        $couponIds = CouponModuleQuery::create()->filterByModuleId($moduleId)->select('CouponId')->find($connection)->getData();
        $stillLimited = CouponModuleQuery::create()->filterByCouponId($couponIds, Criteria::IN)->filterByModuleId($moduleId, Criteria::NOT_EQUAL)->select('CouponId')->find($connection)->getData();

        self::withdrawThePostageOf(array_diff($couponIds, $stillLimited), $connection);
    }

    /**
     * To call before a country is deleted, for the same reason: an empty list means every country.
     */
    public static function withdrawThePostageOfferedOnlyToTheCountry(int $countryId, ?ConnectionInterface $connection = null): void
    {
        $couponIds = CouponCountryQuery::create()->filterByCountryId($countryId)->select('CouponId')->find($connection)->getData();
        $stillLimited = CouponCountryQuery::create()->filterByCouponId($couponIds, Criteria::IN)->filterByCountryId($countryId, Criteria::NOT_EQUAL)->select('CouponId')->find($connection)->getData();

        self::withdrawThePostageOf(array_diff($couponIds, $stillLimited), $connection);
    }

    /**
     * @param array<int|string> $couponIds
     */
    private static function withdrawThePostageOf(array $couponIds, ?ConnectionInterface $connection): void
    {
        if ([] === $couponIds) {
            return;
        }

        foreach (self::create()->filterById($couponIds, Criteria::IN)->filterByIsRemovingPostage(true)->find($connection) as $coupon) {
            $coupon->setIsRemovingPostage(false)->save($connection);
        }
    }

    /**
     * Keeps the promotions a sale unit sells with: its own and the national ones
     * (no sale unit), which every unit falls back to. With no sale unit, the
     * national promotions alone: the promotions of a unit never leave it.
     */
    public function filterForSaleUnit(?int $saleUnitId): static
    {
        if (null === $saleUnitId) {
            return $this->filterBySaleUnitId(null, Criteria::ISNULL);
        }

        return $this
            ->condition('coupon_of_the_sale_unit', CouponTableMap::COL_SALE_UNIT_ID.' = ?', $saleUnitId, \PDO::PARAM_INT)
            ->condition('national_coupon', CouponTableMap::COL_SALE_UNIT_ID.' IS NULL')
            ->where(['coupon_of_the_sale_unit', 'national_coupon'], Criteria::LOGICAL_OR);
    }

    /**
     * The promotion a code names on a sale unit: the one of the unit when it has
     * one, the national one otherwise. Two units can give the same code to two
     * promotions, each with its own dates, conditions and effects.
     */
    public function findOneByCodeForSaleUnit(string $code, ?int $saleUnitId, ?ConnectionInterface $connection = null): ?Coupon
    {
        return $this
            ->filterByCode($code)
            ->filterForSaleUnit($saleUnitId)
            // NULL sorts first: descending, the promotion of the unit comes before the national one.
            ->orderBySaleUnitId(Criteria::DESC)
            ->findOne($connection);
    }

    /**
     * Whether another promotion already answers to this code in this scope: a sale
     * unit, or the national scope when there is none. The unique index cannot tell
     * for the national scope, the database counting each NULL as distinct.
     */
    public function isCodeTakenInSaleUnit(string $code, ?int $saleUnitId, ?int $exceptCouponId = null, ?ConnectionInterface $connection = null): bool
    {
        $this->filterByCode($code);

        if (null === $saleUnitId) {
            $this->filterBySaleUnitId(null, Criteria::ISNULL);
        } else {
            $this->filterBySaleUnitId($saleUnitId);
        }

        if (null !== $exceptCouponId) {
            $this->filterById($exceptCouponId, Criteria::NOT_EQUAL);
        }

        return $this->exists($connection);
    }

    /**
     * Takes one usage off a limited coupon, unless it has none left.
     *
     * The check and the write are a single statement: two orders paid at the
     * same time cannot both take the last usage.
     *
     * @return bool whether a usage was taken
     */
    public function takeOneUsage(int $couponId, ?ConnectionInterface $connection = null): bool
    {
        return 1 === $this->executeUsageUpdate(
            'UPDATE coupon SET max_usage = max_usage - 1 WHERE id = :id AND max_usage > 0',
            $couponId,
            $connection,
        );
    }

    /**
     * Gives one usage back to a limited coupon. An unlimited coupon is left as it is.
     *
     * @return bool whether a usage was given back
     */
    public function giveBackOneUsage(int $couponId, ?ConnectionInterface $connection = null): bool
    {
        return 1 === $this->executeUsageUpdate(
            'UPDATE coupon SET max_usage = max_usage + 1 WHERE id = :id AND max_usage >= 0',
            $couponId,
            $connection,
        );
    }

    /**
     * The usages the coupon has left, read from the database rather than from an
     * object loaded before the last update.
     */
    public function findMaxUsage(int $couponId, ?ConnectionInterface $connection = null): ?int
    {
        $connection ??= Propel::getWriteConnection(CouponTableMap::DATABASE_NAME);
        $statement = $connection->prepare('SELECT max_usage FROM coupon WHERE id = :id');
        $statement->execute([':id' => $couponId]);
        $maxUsage = $statement->fetchColumn();

        return false === $maxUsage ? null : (int) $maxUsage;
    }

    /**
     * Locks the coupon row until the end of the transaction, and refreshes the
     * usages left of the loaded coupon from it: what is read afterwards in the
     * same transaction cannot be changed by another order meanwhile.
     */
    public function lockForUsageCheck(Coupon $coupon, ConnectionInterface $connection): void
    {
        $statement = $connection->prepare('SELECT max_usage FROM coupon WHERE id = :id FOR UPDATE');
        $statement->execute([':id' => $coupon->getId()]);
        $maxUsage = $statement->fetchColumn();

        if (false !== $maxUsage) {
            $coupon->setMaxUsage((int) $maxUsage);
            $coupon->resetModified(CouponTableMap::COL_MAX_USAGE);
        }

        CouponCustomerCountTableMap::clearInstancePool();
    }

    private function executeUsageUpdate(string $sql, int $couponId, ?ConnectionInterface $connection): int
    {
        $connection ??= Propel::getWriteConnection(CouponTableMap::DATABASE_NAME);
        $statement = $connection->prepare($sql);
        $statement->execute([':id' => $couponId]);

        return $statement->rowCount();
    }
}

// CouponQuery
