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

namespace Thelia\Domain\Order\Sql;

/**
 * The code a status stands for, written in SQL: {@see \Thelia\Model\OrderStatus::getEffectiveCode()}
 * is the reference the expression mirrors. A status of the shop's own that stands for cancelled
 * then counts as cancelled, as it does everywhere the model is read.
 */
final class OrderStatusSql
{
    /**
     * @param string $orderStatusAlias the order_status table or its alias in the statement
     */
    public static function effectiveCode(string $orderStatusAlias): string
    {
        return 'CASE WHEN '.$orderStatusAlias.'.protected_status = 1 THEN '.$orderStatusAlias.'.code'
            .' ELSE COALESCE(NULLIF('.$orderStatusAlias.'.equivalent_code, \'\'), '.$orderStatusAlias.'.code) END';
    }
}
