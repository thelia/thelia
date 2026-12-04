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

namespace Thelia\Domain\Credit\Checkout\DTO;

/**
 * The buyer of an order paid on account that is about to be placed.
 *
 * `judged` is true for a placement made for a buyer at the keyboard, whose order is judged against
 * their credit under the lock of their account; the others (the back office, the installment of
 * a subscription) are not bound by the credit, and only have their order counted in the outstanding.
 */
final readonly class CreditPlacementHold
{
    public function __construct(
        public int $customerId,
        public bool $judged,
    ) {
    }
}
