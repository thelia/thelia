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
 * A one-off overrun of the credit limit that ends in the past: it would grant nothing, and look
 * like a grant in the trace.
 */
final class InvalidCreditOverrideException extends CreditException
{
    public static function endsInThePast(\DateTimeImmutable $until): self
    {
        return new self(\sprintf('A one-off overrun must end in the future, %s is past.', $until->format('Y-m-d H:i:s')));
    }
}
