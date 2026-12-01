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
 * A page of the orders still to be settled, with what the whole selection adds to the outstanding
 * (default currency), not only the page.
 */
final readonly class DuePaymentsPage
{
    /**
     * @param list<DuePayment> $rows
     */
    public function __construct(
        public array $rows,
        public int $total,
        public string $remainingTotal,
        public int $page,
        public int $lastPage,
    ) {
    }
}
