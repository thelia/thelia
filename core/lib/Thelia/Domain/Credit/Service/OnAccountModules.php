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

namespace Thelia\Domain\Credit\Service;

use Symfony\Contracts\Service\ResetInterface;
use Thelia\Model\ModuleQuery;
use Thelia\Module\OnAccountPaymentModuleInterface;

/**
 * Whether a payment module is one on account ({@see OnAccountPaymentModuleInterface}), read once
 * per module for the request.
 */
final class OnAccountModules implements ResetInterface
{
    /** @var array<int, bool> */
    private array $memo = [];

    public function isOnAccount(?int $moduleId): bool
    {
        if (null === $moduleId || $moduleId <= 0) {
            return false;
        }

        return $this->memo[$moduleId] ??= is_a(ModuleQuery::create()->findPk($moduleId)?->getFullNamespace() ?? '', OnAccountPaymentModuleInterface::class, true);
    }

    public function reset(): void
    {
        $this->memo = [];
    }
}
