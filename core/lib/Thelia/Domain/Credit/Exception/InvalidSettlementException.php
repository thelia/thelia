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

namespace Thelia\Domain\Credit\Exception;

/**
 * A settlement the shop refuses: an amount that is not a positive amount, one more precise than the currency or above the balance, a missing method, a
 * missing reason, a text too long for its column, an order that does not exist or that is cancelled
 * or refunded, or a settlement already cancelled.
 */
final class InvalidSettlementException extends CreditException
{
    public static function amountIsNotPositive(string $amount): self
    {
        return new self(\sprintf('A settlement must be a positive amount, "%s" is not.', $amount));
    }

    public static function amountIsTooPrecise(string $amount, string $currencyCode, int $decimals): self
    {
        return new self(\sprintf('The amount %s is more precise than the currency %s, which has %d decimals.', $amount, $currencyCode, $decimals));
    }

    public static function amountExceedsTheBalance(string $amount, string $balance, int $orderId): self
    {
        return new self(\sprintf('The settlement of %s exceeds the %s left to settle on order %d.', $amount, $balance, $orderId));
    }

    public static function missing(string $field): self
    {
        return new self(\sprintf('A settlement needs its %s.', $field));
    }

    public static function tooLong(string $field, int $maximum): self
    {
        return new self(\sprintf('The %s of a settlement holds %d characters at most.', $field, $maximum));
    }

    public static function orderIsClosed(int $orderId): self
    {
        return new self(\sprintf('The order %d is cancelled or refunded: nothing is left to settle on it.', $orderId));
    }

    public static function unknownOrder(int $orderId): self
    {
        return new self(\sprintf('There is no order %d to settle.', $orderId));
    }

    public static function unknownSettlement(int $settlementId): self
    {
        return new self(\sprintf('There is no settlement %d.', $settlementId));
    }

    public static function alreadyCancelled(int $settlementId): self
    {
        return new self(\sprintf('The settlement %d is already cancelled.', $settlementId));
    }
}
