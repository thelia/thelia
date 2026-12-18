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

namespace Thelia\Domain\Company\Checkout;

use Thelia\Domain\Checkout\Service\Step\CheckoutStepProviderInterface;
use Thelia\Domain\Checkout\Service\Step\CheckoutStepTitleProviderInterface;
use Thelia\Domain\Checkout\Service\Step\CheckoutStepViolationCollectorInterface;
use Thelia\Domain\Company\Checkout\Exception\CompanyOrderRefusedException;
use Thelia\Domain\Company\Checkout\Service\CompanySpendingJudge;
use Thelia\Domain\Company\DTO\CompanyMembership;
use Thelia\Domain\Company\Service\CompanyMembershipReader;
use Thelia\Model\Cart;

/**
 * What the company of a buyer lets them order: the company must be active, have a billing
 * address, and the role must allow the order.
 *
 * The limits of the buyer are not refusals here: an order that goes over one of them waits for
 * an approver of the company ({@see \Thelia\Domain\OrderApproval\Rule\OrderLimitRule},
 * {@see \Thelia\Domain\OrderApproval\Rule\PeriodLimitRule}), and only the placement, which
 * writes an order no approver accepted, still refuses it ({@see Service\CompanyPlacementGuard}).
 *
 * A cart whose buyer belongs to no company has nothing to settle here: the step is left out of
 * its tunnel and answers nothing.
 */
final readonly class CompanySpendingStepProvider implements CheckoutStepProviderInterface, CheckoutStepTitleProviderInterface, CheckoutStepViolationCollectorInterface
{
    public const string CODE = 'company.spending_limit';

    public function __construct(
        private CompanyMembershipReader $membershipReader,
        private CompanySpendingJudge $judge,
    ) {
    }

    public function code(): string
    {
        return self::CODE;
    }

    public function titles(): array
    {
        return [
            'de_DE' => 'Ausgabenlimit',
            'en_US' => 'Spending limit',
            'es_ES' => 'Límite de gasto',
            'fr_FR' => 'Plafond de dépenses',
            'it_IT' => 'Limite di spesa',
        ];
    }

    /**
     * Next to the delivery and before the payment.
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
        return null === $this->membershipOf($cart);
    }

    public function check(Cart $cart): void
    {
        $refusals = $this->collectRefusals($cart);

        if ([] !== $refusals) {
            throw $refusals[0];
        }
    }

    /**
     * @return list<CompanyOrderRefusedException>
     */
    public function collectRefusals(Cart $cart): array
    {
        $membership = $this->membershipOf($cart);

        return null === $membership ? [] : $this->judge->blockingRefusalsFor($membership);
    }

    public function componentName(): ?string
    {
        return null;
    }

    private function membershipOf(Cart $cart): ?CompanyMembership
    {
        $customerId = $cart->getCustomerId();

        return null === $customerId ? null : $this->membershipReader->membershipOf((int) $customerId);
    }
}
