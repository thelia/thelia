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

namespace Thelia\Domain\Cart\Service;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Thelia\Domain\Cart\DTO\PricedCartLine;
use Thelia\Model\Currency;
use Thelia\Model\Customer;

/**
 * Says what a module adds to the unit price of a cart line: a paid option, an engraving.
 *
 * {@see CartLinePricer} asks every provider each time it works out what a line costs, to write
 * it or to compare it: the supplement survives a price that moves, and never makes a line look
 * out of date. A class that implements this interface is registered by autoconfiguration.
 *
 * A line that is not saved yet has no id: a module that keeps its data by line id has nothing
 * to say about it, and is asked again once the line is saved.
 */
#[AutoconfigureTag(self::TAG)]
interface CartLineSupplementProviderInterface
{
    public const TAG = 'thelia.cart_line_supplement';

    /**
     * Called once for all the lines of a pricing, and also for a mere comparison: it reads, it
     * never writes.
     *
     * @param array<int, PricedCartLine> $lines the lines the core could price
     *
     * @return array<int, float> untaxed amount for one unit, in the given currency, by the key of
     *                           the line; a line without supplement is left out
     */
    public function supplementsOf(array $lines, Currency $currency, ?Customer $customer): array;
}
