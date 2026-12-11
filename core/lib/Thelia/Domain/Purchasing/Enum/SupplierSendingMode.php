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

namespace Thelia\Domain\Purchasing\Enum;

/**
 * What happens to the supplier orders created when a customer order is paid.
 */
enum SupplierSendingMode: string
{
    /** The orders are left as drafts for the shop to check and send. */
    case Manual = 'manual';

    /** The orders are sent to the supplier at once. */
    case Automatic = 'automatic';

    /**
     * The mode stored on a supplier; an unknown value falls back on the manual mode,
     * which never sends anything on its own.
     */
    public static function fromStored(?string $value): self
    {
        return self::tryFrom((string) $value) ?? self::Manual;
    }
}
