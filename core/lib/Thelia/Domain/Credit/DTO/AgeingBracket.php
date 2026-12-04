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
 * The brackets of the ageing of what is owed, by days past the due date: the same ones as
 * {@see OutstandingAgeing}.
 */
enum AgeingBracket: string
{
    case NotDue = 'not_due';
    case From1To30Days = '1_30';
    case From31To60Days = '31_60';
    case From61To90Days = '61_90';
    case Over90Days = 'over_90';

    /**
     * The condition on a due date column and a day literal (digits and dashes only).
     */
    public function condition(string $dueDateColumn, string $dayLiteral): string
    {
        $late = 'DATEDIFF('.$dayLiteral.', '.$dueDateColumn.')';

        return match ($this) {
            self::NotDue => '('.$dueDateColumn.' IS NULL OR '.$dueDateColumn.' >= '.$dayLiteral.')',
            self::From1To30Days => $late.' BETWEEN 1 AND 30',
            self::From31To60Days => $late.' BETWEEN 31 AND 60',
            self::From61To90Days => $late.' BETWEEN 61 AND 90',
            self::Over90Days => $late.' > 90',
        };
    }
}
