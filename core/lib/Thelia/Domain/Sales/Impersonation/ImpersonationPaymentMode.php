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

namespace Thelia\Domain\Sales\Impersonation;

/**
 * What an administrator acting on behalf of a customer may pay with, read from
 * `impersonation_payment_mode`. Anything else than the three values reads as forbidden: a typo
 * must not open the payment.
 */
enum ImpersonationPaymentMode: string
{
    case Allowed = 'allowed';
    case Forbidden = 'forbidden';
    case Deferred = 'deferred';

    public const string CONFIG_KEY = 'impersonation_payment_mode';

    public static function fromConfig(?string $value): self
    {
        return self::tryFrom(strtolower(trim((string) $value))) ?? self::Forbidden;
    }
}
