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
use Thelia\Module\BaseModule;

class TradeTerms extends BaseTradeTerms
{
    /**
     * Where the payment delay counts from; a value the column should not hold counts from the invoice date.
     */
    public function paymentDelayStart(): PaymentDelayStart
    {
        return PaymentDelayStart::tryFrom((string) $this->getPaymentDelayStart()) ?? PaymentDelayStart::InvoiceDate;
    }

    /**
     * Whether the modules of a kind these terms do not allow stay closed although the list of the
     * allowed ones is empty: the last one was deleted.
     */
    public function restrictsModulesOfType(int $moduleType): bool
    {
        return 1 === match ($moduleType) {
            BaseModule::PAYMENT_MODULE_TYPE => (int) $this->getRestrictsPaymentModules(),
            BaseModule::DELIVERY_MODULE_TYPE => (int) $this->getRestrictsDeliveryModules(),
            default => 0,
        };
    }

    public function restrictModulesOfType(int $moduleType, bool $restricted): static
    {
        match ($moduleType) {
            BaseModule::PAYMENT_MODULE_TYPE => $this->setRestrictsPaymentModules($restricted ? 1 : 0),
            BaseModule::DELIVERY_MODULE_TYPE => $this->setRestrictsDeliveryModules($restricted ? 1 : 0),
            default => null,
        };

        return $this;
    }
}
