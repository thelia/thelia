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

/**
 * What a set of trade terms is assigned to, for a customer: in the order of the tie-break of
 * the priority, the customer first, then their company, then their customer group.
 */
enum TradeTermsOrigin: string
{
    case Customer = 'customer';

    case Company = 'company';

    case CustomerGroup = 'customer_group';
}
