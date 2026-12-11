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

/**
 * The supplier is already linked to the combination: its link is changed, not created again.
 */
final class SupplierAlreadyLinkedException extends \RuntimeException
{
    public static function forLink(int $supplierId, int $productSaleElementsId): self
    {
        return new self(\sprintf('The supplier %d is already linked to the product sale elements %d.', $supplierId, $productSaleElementsId));
    }
}
