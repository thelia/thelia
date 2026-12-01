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

namespace Thelia\Domain\OrderApproval;

use Thelia\Model\Admin;
use Thelia\Model\Customer;

/**
 * Who acts on a request: a customer of the shop (the buyer, an approver of the company), an
 * administrator deciding in place of an approver, or the shop itself (expiry, reminder, a buyer
 * leaving the company). The name is kept as it is now, so that the history still reads once the
 * account is gone.
 */
final readonly class OrderApprovalActor
{
    public const string CUSTOMER = 'customer';
    public const string ADMIN = 'admin';
    public const string SYSTEM = 'system';

    private function __construct(
        public string $type,
        public ?int $customerId,
        public ?int $adminId,
        public ?string $name,
    ) {
    }

    public static function customer(Customer $customer): self
    {
        return new self(self::CUSTOMER, (int) $customer->getId(), null, trim($customer->getFirstname().' '.$customer->getLastname()));
    }

    public static function admin(Admin $admin): self
    {
        return new self(self::ADMIN, null, (int) $admin->getId(), trim($admin->getFirstname().' '.$admin->getLastname()));
    }

    public static function system(): self
    {
        return new self(self::SYSTEM, null, null, null);
    }

    public function isCustomer(): bool
    {
        return self::CUSTOMER === $this->type;
    }

    public function isAdmin(): bool
    {
        return self::ADMIN === $this->type;
    }
}
