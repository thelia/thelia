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

namespace Thelia\Tests\Support\DataTransfer;

use Propel\Runtime\ActiveQuery\ModelCriteria;
use Thelia\Domain\DataTransfer\Export\ArrayAbstractExport;
use Thelia\Domain\DataTransfer\Export\OverstockCalculatorAwareInterface;
use Thelia\Domain\Purchasing\Replenishment\OverstockCalculator;

/**
 * An export that keeps the calculator it was handed, to see ExportHandler hand it over.
 */
final class CalculatorProbeExport extends ArrayAbstractExport implements OverstockCalculatorAwareInterface
{
    public static ?OverstockCalculator $received = null;

    protected array $orderAndAliases = ['one' => 'One'];

    public function useCalculator(OverstockCalculator $calculator): void
    {
        self::$received = $calculator;
    }

    protected function getData(): array|string|ModelCriteria
    {
        return [['one' => 1]];
    }
}
