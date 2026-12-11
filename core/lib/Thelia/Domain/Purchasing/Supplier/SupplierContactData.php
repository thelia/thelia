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

namespace Thelia\Domain\Purchasing\Supplier;

/**
 * A person to talk to at a supplier.
 */
final readonly class SupplierContactData
{
    public function __construct(
        public string $name,
        public ?string $role = null,
        public ?string $email = null,
        public ?string $phone = null,
        public ?int $position = null,
    ) {
    }
}
