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
 * What a customer still owes, by how long it is overdue, in the default currency of the shop.
 *
 * Every figure is a DECIMAL string. What is not due yet is what has a due date today or later,
 * or none (an order not invoiced yet); a bracket counts the days past the due date, the first
 * day after it being day 1.
 */
final readonly class OutstandingAgeing
{
    public function __construct(
        public string $notDue,
        public string $from1To30Days,
        public string $from31To60Days,
        public string $from61To90Days,
        public string $over90Days,
    ) {
    }
}
