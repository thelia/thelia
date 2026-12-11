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

namespace Thelia\Domain\Purchasing\Forecast;

use Propel\Runtime\Propel;
use Thelia\Domain\Purchasing\Enum\SalesForecastMode;
use Thelia\Domain\Purchasing\Replenishment\ReplenishmentSettings;
use Thelia\Model\Map\OrderProductTableMap;
use Thelia\Model\OrderProduct;
use Thelia\Model\OrderStatusQuery;

/**
 * The average daily sales of the last `replenishment_forecast_days` days, today included, whatever
 * the horizon: what sold lately sells on.
 *
 * A sale is a line of an order placed in the period whose status counts as paid. The lines of the
 * components of a bundle count for their own product sale element, as they took its stock; the
 * priced line of a bundle and the services do not.
 */
final readonly class SimpleSalesForecast implements SalesForecastInterface
{
    /** Product sale elements read per query: the list of ids stays a few kilobytes long. */
    private const int BATCH = 5000;

    public function __construct(private ReplenishmentSettings $settings)
    {
    }

    public function forecast(array $horizonDaysByPseId, \DateTimeImmutable $today): array
    {
        if ([] === $horizonDaysByPseId) {
            return [];
        }

        $days = $this->settings->forecastDays();
        $sold = $this->soldOver($days, $today, array_keys($horizonDaysByPseId));
        $forecasts = [];

        foreach (array_keys($horizonDaysByPseId) as $id) {
            $forecasts[$id] = new SalesForecast(max(0.0, ($sold[$id] ?? 0.0) / $days), SalesForecastMode::Simple);
        }

        return $forecasts;
    }

    /**
     * @param list<int> $ids
     *
     * @return array<int, float> the quantity sold in the period, by product sale element; a missing key sold nothing
     */
    private function soldOver(int $days, \DateTimeImmutable $today, array $ids): array
    {
        $paidStatuses = array_map(intval(...), OrderStatusQuery::getPaidStatusIdList());

        if ([] === $paidStatuses) {
            return [];
        }

        $end = $today->setTime(0, 0)->modify('+1 day');
        $start = $end->modify(\sprintf('-%d days', $days));
        $connection = Propel::getServiceContainer()->getReadConnection(OrderProductTableMap::DATABASE_NAME);
        $sold = [];

        foreach (array_chunk($ids, self::BATCH) as $batch) {
            $statement = $connection->prepare(\sprintf(
                'SELECT `line`.`product_sale_elements_id`, SUM(`line`.`quantity`)
                FROM `order_product` `line`
                INNER JOIN `order` ON `order`.`id` = `line`.`order_id`
                WHERE `line`.`product_sale_elements_id` IN (%s)
                    AND `line`.`line_type` IN (:product, :component)
                    AND `order`.`created_at` >= :start AND `order`.`created_at` < :end
                    AND `order`.`status_id` IN (%s)
                GROUP BY `line`.`product_sale_elements_id`',
                implode(', ', array_map(intval(...), $batch)),
                implode(', ', $paidStatuses),
            ));
            $statement->bindValue(':product', OrderProduct::LINE_TYPE_PRODUCT);
            $statement->bindValue(':component', OrderProduct::LINE_TYPE_BUNDLE_COMPONENT);
            $statement->bindValue(':start', $start->format('Y-m-d H:i:s'));
            $statement->bindValue(':end', $end->format('Y-m-d H:i:s'));
            $statement->execute();

            /** @var array{0: int|string, 1: int|float|string|null} $row */
            foreach ($statement->fetchAll(\PDO::FETCH_NUM) as $row) {
                $sold[(int) $row[0]] = (float) $row[1];
            }
        }

        return $sold;
    }
}
