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
 * The suppliers of these product sale elements changed: a link was added, changed,
 * removed or made the main one.
 */
final class SupplierLinksChangedEvent extends Event
{
    /**
     * @param list<int> $productSaleElementsIds
     */
    public function __construct(
        private readonly array $productSaleElementsIds,
    ) {
    }

    /**
     * @return list<int>
     */
    public function getProductSaleElementsIds(): array
    {
        return $this->productSaleElementsIds;
    }
}
