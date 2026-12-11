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

namespace Thelia\Domain\Purchasing\Exception;

final class SupplierLinkNotFoundException extends \RuntimeException
{
    public static function withId(int $id): self
    {
        return new self(\sprintf('Supplier link %d not found.', $id));
    }

    public static function forSaleElements(int $productSaleElementsId): self
    {
        return new self(\sprintf('Product sale elements %d not found.', $productSaleElementsId));
    }
}
