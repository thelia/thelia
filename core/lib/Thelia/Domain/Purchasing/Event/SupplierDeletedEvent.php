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

namespace Thelia\Domain\Purchasing\Event;

use Symfony\Contracts\EventDispatcher\Event;

/**
 * A supplier was deleted, with its contacts, its closures and its links.
 */
final class SupplierDeletedEvent extends Event
{
    public function __construct(
        private readonly int $supplierId,
    ) {
    }

    public function getSupplierId(): int
    {
        return $this->supplierId;
    }
}
