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

namespace Thelia\Domain\Taxation\OneStopShop;

/**
 * Where a sale stands for the VAT return, from the country whose rules taxed it.
 */
enum SaleScope: string
{
    /** Taxed in the country of the shop. */
    case DOMESTIC = 'domestic';

    /** Taxed in another member state of the European Union: what the one-stop shop return declares. */
    case OTHER_MEMBER_STATE = 'other_member_state';

    /** A business of another member state that gave a verified VAT number: no VAT, reverse charge. */
    case INTRA_COMMUNITY_EXEMPT = 'intra_community_exempt';

    /** Taxed, or not, under the rules of a country out of the European Union. */
    case OUTSIDE_UNION = 'outside_union';
}
