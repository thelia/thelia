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
 * What a set of trade terms says of a payment or delivery module.
 */
enum TradeTermsModuleAccess: string
{
    /** The module is closed to the customer, whatever else the terms allow. */
    case Deny = 'deny';

    /** The module stays open; once a set allows one module of a kind, only those allowed stay. */
    case Allow = 'allow';
}
