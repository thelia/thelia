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

namespace Thelia\Domain\Purchasing\SupplierOrder\Exception;

/**
 * The purchase order could not be rendered: the active PDF template has no supplier_order
 * template, or the PDF engine gave nothing back.
 */
final class SupplierOrderDocumentUnavailableException extends \RuntimeException
{
    public static function notRendered(): self
    {
        return new self('The purchase order could not be rendered: the active PDF template has no supplier_order template.');
    }
}
