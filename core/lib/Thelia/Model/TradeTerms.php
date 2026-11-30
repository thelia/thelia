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

use Thelia\Domain\TradeTerms\PaymentDelayStart;
use Thelia\Model\Base\TradeTerms as BaseTradeTerms;

class TradeTerms extends BaseTradeTerms
{
    /**
     * Where the payment delay counts from; a value the column should not hold counts from the invoice date.
     */
    public function paymentDelayStart(): PaymentDelayStart
    {
        return PaymentDelayStart::tryFrom((string) $this->getPaymentDelayStart()) ?? PaymentDelayStart::InvoiceDate;
    }
}
