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

namespace Thelia\Domain\Checkout\Exception;

use Thelia\Core\Translation\Translator;

/**
 * The shop raised the total of an order left unpaid, which the payment step does not show: the buyer
 * is given the new amount before anything is charged, and confirms it by paying again.
 */
final class OrderTotalRaisedException extends InvalidPaymentException
{
    public function __construct(string $formattedAmount)
    {
        parent::__construct(Translator::getInstance()->trans(
            'The shop changed your order: the amount to pay is now %amount. Pay again to accept it.',
            ['%amount' => $formattedAmount],
        ));
    }
}
