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

namespace Thelia\Domain\Credit\Checkout;

use Propel\Runtime\Exception\PropelException;
use Thelia\Domain\Checkout\Service\Step\CheckoutStepProviderInterface;
use Thelia\Domain\Checkout\Service\Step\CheckoutStepTitleProviderInterface;
use Thelia\Domain\Checkout\Service\Step\CheckoutStepViolationCollectorInterface;
use Thelia\Domain\Credit\Checkout\Exception\CreditAccountBlockedException;
use Thelia\Domain\Credit\Checkout\Exception\CreditLimitExceededException;
use Thelia\Domain\Credit\Checkout\Exception\CreditOrderRefusedException;
use Thelia\Domain\Credit\Checkout\Exception\OnAccountNotEntitledException;
use Thelia\Domain\Credit\DTO\OnAccountStatus;
use Thelia\Domain\Credit\Service\OnAccountEligibility;
use Thelia\Domain\Credit\Service\OnAccountModules;
use Thelia\Model\Cart;

/**
 * What the credit account of a buyer lets them pay on account: the cart, once its payment module
 * is one on account, must be within what is left of their limit and their account must not be
 * blocked.
 *
 * A cart paid another way has nothing to settle here: the step is left out of its tunnel and
 * answers nothing. The placement asks it for every cart whatever is shown, and asks it once more,
 * locked, when it writes the order ({@see Service\CreditPlacementGuard}). The payment step already
 * refuses the module itself, since a module on account is not valid for a cart it cannot take;
 * this step is what gives the refusal its own code, for the theme and the API to branch on.
 * The refusals say nothing of the limit.
 */
final readonly class OnAccountCreditStepProvider implements CheckoutStepProviderInterface, CheckoutStepTitleProviderInterface, CheckoutStepViolationCollectorInterface
{
    public const string CODE = 'credit.on_account';

    public function __construct(
        private OnAccountModules $onAccountModules,
        private OnAccountEligibility $eligibility,
    ) {
    }

    public function code(): string
    {
        return self::CODE;
    }

    public function titles(): array
    {
        return [
            'de_DE' => 'Zahlung auf Kundenkonto',
            'en_US' => 'Payment on account',
            'es_ES' => 'Pago con cargo a cuenta',
            'fr_FR' => 'Paiement sur compte',
            'it_IT' => 'Pagamento su conto',
        ];
    }

    /**
     * With the company's limits, next to the delivery whose postage is part of the amount, before the payment.
     */
    public function defaultPosition(): int
    {
        return 2;
    }

    public function isMandatory(): bool
    {
        return true;
    }

    public function isSkippedFor(Cart $cart): bool
    {
        return !$this->onAccountModules->isOnAccount($cart->getPaymentModuleId());
    }

    public function check(Cart $cart): void
    {
        $refusals = $this->collectRefusals($cart);

        if ([] !== $refusals) {
            throw $refusals[0];
        }
    }

    /**
     * @return list<CreditOrderRefusedException>
     *
     * @throws PropelException
     */
    public function collectRefusals(Cart $cart): array
    {
        if ($this->isSkippedFor($cart)) {
            return [];
        }

        return match ($this->eligibility->decideForCart($cart)->status) {
            OnAccountStatus::Available => [],
            OnAccountStatus::NotEntitled => [new OnAccountNotEntitledException()],
            OnAccountStatus::Blocked => [new CreditAccountBlockedException()],
            OnAccountStatus::OverLimit => [new CreditLimitExceededException()],
        };
    }

    public function componentName(): ?string
    {
        return null;
    }
}
