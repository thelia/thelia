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

namespace Thelia\Domain\Credit\DTO;

/**
 * Whether a customer may pay an amount on account.
 */
enum OnAccountStatus: string
{
    case Available = 'available';

    /** No right to pay on account (no trade terms, no credit limit, a visitor or a guest): nothing is to be said about it. */
    case NotEntitled = 'not_entitled';

    /** The account is blocked by the shop. */
    case Blocked = 'blocked';

    /** The amount would take the outstanding over the limit. */
    case OverLimit = 'over_limit';
}
