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

namespace Thelia\Domain\OrderApproval\Rule;

use Thelia\Domain\Company\DTO\CompanyMembership;
use Thelia\Model\Cart;

/**
 * What a rule is asked about: the cart about to be paid, the buyer as a member of their company,
 * and what the order costs in the default currency, the one the limits and the threshold are
 * written in. What the buyer already spent over the period is read only by the rule that needs
 * it, once.
 */
final class OrderApprovalContext
{
    private ?string $spentInPeriod = null;

    /**
     * @param string|null        $total               what the order costs, taxes, delivery and gift wrapping included,
     *                                                in the default currency; null while the cart is not priced yet
     * @param \Closure(): string $spentInPeriodReader what the buyer's orders of the current period already cost,
     *                                                in the default currency
     */
    public function __construct(
        public readonly Cart $cart,
        public readonly CompanyMembership $membership,
        public readonly ?string $total,
        private readonly \Closure $spentInPeriodReader,
    ) {
    }

    public function spentInPeriod(): string
    {
        return $this->spentInPeriod ??= ($this->spentInPeriodReader)();
    }
}
