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
 * Where the sales to consumers of other member states stand against the yearly threshold.
 */
enum ThresholdState: string
{
    case BELOW = 'below';

    /** At or above OneStopShopThreshold::APPROACHING_SHARE of the threshold, not above it. */
    case APPROACHING = 'approaching';

    /** Above the threshold: the VAT of the consumer's country is due on the sales that follow. */
    case CROSSED = 'crossed';
}
