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
 * The buyer has no right to pay on account: no trade terms with a credit limit, or a visitor.
 */
final class OnAccountNotEntitledException extends CreditOrderRefusedException
{
    public const string VIOLATION_CODE = 'credit-on-account-not-entitled';

    public function __construct(?\Throwable $previous = null)
    {
        parent::__construct('Payment on account is not available: choose another payment method.', 0, $previous);
    }

    public function violationCode(): string
    {
        return self::VIOLATION_CODE;
    }
}
