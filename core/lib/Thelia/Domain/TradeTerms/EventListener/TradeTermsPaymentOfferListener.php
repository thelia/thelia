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

namespace Thelia\Domain\TradeTerms\EventListener;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Thelia\Core\Event\Payment\IsValidPaymentEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Domain\Credit\Service\OnAccountEligibility;
use Thelia\Domain\TradeTerms\TradeTermsModuleFilter;
use Thelia\Module\OnAccountPaymentModuleInterface;

/**
 * Takes out of the payment options of a customer what their trade terms close to them.
 *
 * A module the terms deny, or leave out once they allow others, is not valid. A module on account
 * is valid only for a customer who may pay the cart on account ({@see OnAccountEligibility}).
 * It refuses and stops the propagation, as the subscription does, at a priority above the judge
 * of the core (Action\Payment) and the listeners of the modules: the answer holds whatever the
 * module would say. It never says a module is valid; the judge does. The options of the checkout
 * (API and loop) and the guard of the placement (CartGuard::checkValidPayment) are built on this event.
 */
final readonly class TradeTermsPaymentOfferListener
{
    public function __construct(
        private TradeTermsModuleFilter $moduleFilter,
        private OnAccountEligibility $onAccountEligibility,
    ) {
    }

    #[AsEventListener(event: TheliaEvents::MODULE_PAYMENT_IS_VALID, priority: 1024)]
    public function closeWhatTheTermsClose(IsValidPaymentEvent $event): void
    {
        $cart = $event->getCart();
        $module = $event->getModule();

        if (!$this->moduleFilter->isPaymentModuleAllowed(static fn (): int => (int) $module->getModuleModel()->getId(), $cart->getCustomer())) {
            $this->refuse($event);

            return;
        }

        if ($module instanceof OnAccountPaymentModuleInterface && !$this->onAccountEligibility->decideForCart($cart, paymentModuleId: (int) $module->getModuleModel()->getId())->isAvailable()) {
            $this->refuse($event);
        }
    }

    private function refuse(IsValidPaymentEvent $event): void
    {
        $event->setValidModule(false);
        $event->stopPropagation();
    }
}
