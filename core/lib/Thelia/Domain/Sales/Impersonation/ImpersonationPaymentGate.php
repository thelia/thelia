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

namespace Thelia\Domain\Sales\Impersonation;

use Symfony\Contracts\Service\ResetInterface;
use Thelia\Model\ModuleQuery;
use Thelia\Module\DeferredPaymentModuleInterface;

/**
 * Which payment modules an administrator acting on behalf of a customer may pay with, after
 * `impersonation_payment_mode`: all of them, none (the default: the representative prepares the
 * cart, the customer pays it), or the deferred ones only ({@see DeferredPaymentModuleInterface}).
 * Outside an impersonation it allows everything and reads nothing.
 */
final class ImpersonationPaymentGate implements ResetInterface
{
    /** @var array<int, bool> */
    private array $deferred = [];

    public function __construct(private readonly ImpersonationService $impersonation)
    {
    }

    public function allows(int $moduleId): bool
    {
        if (null === $this->impersonation->current()) {
            return true;
        }

        return match ($this->impersonation->paymentMode()) {
            ImpersonationPaymentMode::Allowed => true,
            ImpersonationPaymentMode::Forbidden => false,
            ImpersonationPaymentMode::Deferred => $this->deferred[$moduleId] ??= is_a(ModuleQuery::create()->findPk($moduleId)?->getFullNamespace() ?? '', DeferredPaymentModuleInterface::class, true),
        };
    }

    public function reset(): void
    {
        $this->deferred = [];
    }
}
