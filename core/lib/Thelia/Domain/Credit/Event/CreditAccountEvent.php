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

namespace Thelia\Domain\Credit\Event;

use Symfony\Contracts\EventDispatcher\Event;
use Thelia\Model\Admin;
use Thelia\Model\Customer;

/**
 * The credit account of a customer was changed by an administrator and the change is written.
 *
 * Sent after the write, once per operation. The date is the end of the one-off overrun when it
 * is granted, null for the other operations.
 */
final class CreditAccountEvent extends Event
{
    public function __construct(
        private readonly Customer $customer,
        private readonly Admin $admin,
        private readonly ?\DateTimeImmutable $overrideUntil = null,
    ) {
    }

    public function getCustomer(): Customer
    {
        return $this->customer;
    }

    public function getAdmin(): Admin
    {
        return $this->admin;
    }

    public function getOverrideUntil(): ?\DateTimeImmutable
    {
        return $this->overrideUntil;
    }
}
