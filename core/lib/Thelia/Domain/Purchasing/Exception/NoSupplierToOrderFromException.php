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

use Thelia\Domain\Shared\Translation\RefusalMessage;

/**
 * A sale element was asked to be ordered from its supplier at each sale while no active supplier
 * still ordered from is linked to it: there would be nobody to order from.
 */
final class NoSupplierToOrderFromException extends \InvalidArgumentException
{
    public static function forSaleElement(?int $productSaleElementsId): self
    {
        return new self(null === $productSaleElementsId
            ? RefusalMessage::translate('The new combination has no supplier to order from: link an active supplier still ordered from to it before ordering from the supplier at each sale.')
            : RefusalMessage::translate(
                'The combination %combination has no supplier to order from: link an active supplier still ordered from to it before ordering from the supplier at each sale.',
                ['%combination' => '#'.$productSaleElementsId],
            ));
    }
}
