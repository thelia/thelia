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

namespace Thelia\Domain\TradeTerms;

use Thelia\Model\TradeTerms;

/**
 * The trade terms that apply to a customer and what assigns them to the customer.
 */
final readonly class ApplicableTradeTerms
{
    public function __construct(
        public TradeTerms $terms,
        public TradeTermsOrigin $origin,
    ) {
    }
}
