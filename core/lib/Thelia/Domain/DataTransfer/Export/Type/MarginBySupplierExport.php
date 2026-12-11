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

namespace Thelia\Domain\DataTransfer\Export\Type;

use Thelia\Domain\Purchasing\Enum\MarginGrouping;

/**
 * The margin of the period by the main supplier the combination sold has today, largest first, the lines without cost counted apart.
 */
class MarginBySupplierExport extends AbstractMarginReportExport
{
    public const FILE_NAME = 'margin_by_supplier';

    protected function grouping(): MarginGrouping
    {
        return MarginGrouping::Supplier;
    }
}
