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

namespace Thelia\Domain\Taxation\TaxEngine;

use Propel\Runtime\Propel;
use Thelia\Core\Event\Tax\CartTaxCalculatorEvent;
use Thelia\Core\Event\Tax\TaxCalculatorEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Model\Cart;
use Thelia\Model\Currency;
use Thelia\Model\Map\TaxTableMap;

/**
 * Obtains a tax calculator from a call site that has no container.
 *
 * Propel models, export types built with `new` and module base classes cannot
 * receive a TaxCalculatorFactoryInterface through autowiring. They reach the
 * factory through the event dispatcher carried by the Propel connection, the
 * same route Model\Tax::getTypeInstance() already uses for tax types.
 */
trait TaxCalculatorResolverTrait
{
    /**
     * @param Currency|null $currency the one of the amounts to tax, the default one when null
     */
    protected function createTaxCalculator(?Currency $currency = null): TaxCalculatorInterface
    {
        $connection = Propel::getServiceContainer()->getWriteConnection(TaxTableMap::DATABASE_NAME);

        // No dispatcher outside of a booted kernel (install scripts, standalone CLI).
        if (!method_exists($connection, 'getEventDispatcher') || null === $eventDispatcher = $connection->getEventDispatcher()) {
            return (new Calculator())->inCurrency($currency);
        }

        $event = new TaxCalculatorEvent();
        $eventDispatcher->dispatch($event, TheliaEvents::TAX_GET_CALCULATOR);

        return Calculator::forCurrency($event->getTaxCalculator() ?? new Calculator(), $currency);
    }

    /**
     * The calculator for one cart, which a listener can swap to price a buyer
     * who accounts for the VAT himself - every entry point pricing a cart line
     * or a cart-level amount (discount, postage) must resolve through here
     * rather than through {@see createTaxCalculator()}, or it silently ignores
     * the exemption.
     */
    protected function createCartTaxCalculator(Cart $cart): TaxCalculatorInterface
    {
        $connection = Propel::getServiceContainer()->getWriteConnection(TaxTableMap::DATABASE_NAME);

        // No dispatcher outside of a booted kernel (install scripts, standalone CLI).
        if (!method_exists($connection, 'getEventDispatcher') || null === $eventDispatcher = $connection->getEventDispatcher()) {
            return $this->createTaxCalculator($cart->getCurrency());
        }

        $event = new CartTaxCalculatorEvent($cart);
        $eventDispatcher->dispatch($event, TheliaEvents::TAX_GET_CART_CALCULATOR);

        return Calculator::forCurrency($event->getTaxCalculator() ?? $this->createTaxCalculator(), $cart->getCurrency());
    }
}
