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

namespace Thelia\Domain\Shipping;

use Thelia\Model\Country;
use Thelia\Model\State;

/**
 * The state a postage is quoted for, while it is quoted.
 *
 * A delivery module builds its quote with buildOrderPostage(), which only knows the country:
 * the state that goes with it is read here, so that a carrier taxes its postage at the rate
 * of the state without a change to the modules that call or override that method.
 */
final class PostageStateScope
{
    private static ?State $state = null;

    /**
     * @template T
     *
     * @param callable(): T $call
     *
     * @return T
     */
    public static function within(?State $state, callable $call): mixed
    {
        $previousState = self::$state;
        self::$state = $state;

        try {
            return $call();
        } finally {
            self::$state = $previousState;
        }
    }

    /**
     * Null outside a quote, and for another country than the one of the state.
     */
    public static function stateOf(Country $country): ?State
    {
        return (int) self::$state?->getCountryId() === (int) $country->getId() ? self::$state : null;
    }
}
