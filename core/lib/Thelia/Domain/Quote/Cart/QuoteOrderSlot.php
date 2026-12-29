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

namespace Thelia\Domain\Quote\Cart;

use Propel\Runtime\Propel;
use Thelia\Domain\Order\Sql\OrderStatusSql;
use Thelia\Model\Cart;
use Thelia\Model\Map\OrderTableMap;
use Thelia\Model\OrderStatus;

/**
 * A quote gives one order at most (the order names it, once), and an order that was cancelled is
 * no order: the buyer whose payment failed, or who chose another way to pay, places the order again.
 * The cancelled order lets go of the quote first, so that the one that follows can name it.
 */
final readonly class QuoteOrderSlot
{
    public function releaseFromCancelledOrders(Cart $cart): void
    {
        $quoteId = $cart->getQuoteId();

        if (null === $quoteId) {
            return;
        }

        // The status is judged by the write itself: an order that comes back to life meanwhile keeps the quote.
        $release = Propel::getWriteConnection(OrderTableMap::DATABASE_NAME)->prepare(
            'UPDATE `order` INNER JOIN `order_status` ON `order_status`.`id` = `order`.`status_id` '
            .'SET `order`.`quote_id` = NULL '
            .'WHERE `order`.`quote_id` = :quote AND '.OrderStatusSql::effectiveCode('`order_status`').' = :cancelled',
        );
        $release->bindValue(':quote', $quoteId, \PDO::PARAM_INT);
        $release->bindValue(':cancelled', OrderStatus::CODE_CANCELED);
        $release->execute();

        OrderTableMap::clearInstancePool();
    }
}
