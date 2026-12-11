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

use Thelia\Domain\Purchasing\Replenishment\OverstockCalculator;

/**
 * An export that computes the overstock and is handed the calculator the container wires, which
 * follows the sales forecast the shop chose. ExportHandler::export() hands it over before the
 * file is written; without it the export builds the default calculator itself.
 */
interface OverstockCalculatorAwareInterface
{
    public function useCalculator(OverstockCalculator $calculator): void;
}
