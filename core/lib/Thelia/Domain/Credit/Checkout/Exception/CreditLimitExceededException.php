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

namespace Thelia\Domain\Credit\Checkout\Exception;

/**
 * The order would take the outstanding of the buyer over their limit, and no one-off overrun is running.
 */
final class CreditLimitExceededException extends CreditOrderRefusedException
{
    public const string VIOLATION_CODE = 'credit-limit-exceeded';

    public function __construct(?\Throwable $previous = null)
    {
        parent::__construct('Payment on account is not available for this order: choose another payment method.', 0, $previous);
    }

    public function violationCode(): string
    {
        return self::VIOLATION_CODE;
    }
}
