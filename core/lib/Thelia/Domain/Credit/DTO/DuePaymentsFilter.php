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
 * What narrows the orders still to be settled: a customer, a company (the orders placed for it) and
 * a bracket of ageing, and the portfolio of a sales representative (the id of their administrator: only
 * the orders of the customers they see), and the sale units an administrator is restricted to (a national order is
 * then left out). No field set: every order that counts in an outstanding.
 */
final readonly class DuePaymentsFilter
{
    /**
     * @param list<int>|null $saleUnitIds
     */
    public function __construct(
        public ?int $customerId = null,
        public ?int $companyId = null,
        public ?AgeingBracket $bracket = null,
        public ?int $portfolioOfAdminId = null,
        public ?array $saleUnitIds = null,
    ) {
    }
}
