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

namespace Thelia\Domain\DataTransfer\Export;

/**
 * An export that lists what the shop pays for its goods next to figures anyone who runs it may
 * read: the cost columns are written only when the administrator who asked for the export holds
 * the right on the purchase prices and margins. ExportHandler::export() tells it before the file
 * is written; an export nobody told leaves the cost columns out.
 */
interface PurchasePriceScopedExportInterface
{
    public function allowPurchasePrices(bool $allowed): void;
}
