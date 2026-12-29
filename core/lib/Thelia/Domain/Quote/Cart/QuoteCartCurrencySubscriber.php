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

namespace Thelia\Domain\Quote\Cart;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Thelia\Core\Event\Currency\CurrencyChangeEvent;
use Thelia\Core\Event\TheliaEvents;

/**
 * A buyer who picks another currency while they pay a quote goes on reading the shop in the
 * currency of the quote: its amounts would otherwise be shown with the sign of the other one.
 */
final readonly class QuoteCartCurrencySubscriber implements EventSubscriberInterface
{
    /**
     * After the cart had its say on the change (128).
     */
    public const int PRIORITY = 64;

    public function __construct(
        private QuoteCartSwitcher $switcher,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            TheliaEvents::CHANGE_DEFAULT_CURRENCY => ['keepTheCurrencyOfTheQuote', self::PRIORITY],
        ];
    }

    public function keepTheCurrencyOfTheQuote(CurrencyChangeEvent $event): void
    {
        $this->switcher->keepTheCurrencyOfTheCart($event->getRequest());
    }
}
