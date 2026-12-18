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
 * An export that counts the whole shop and that no portfolio can narrow, such as the conversion
 * funnel, whose carts are mostly anonymous. A sales representative never runs it:
 * ExportHandler::export() refuses it when a portfolio bounds the export, and the back office hides it.
 */
interface ShopWideExportInterface
{
}
