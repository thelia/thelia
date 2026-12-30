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

namespace Thelia\Domain\TradeTerms;

use Symfony\Contracts\Service\ResetInterface;
use Thelia\Model\Customer;
use Thelia\Model\ModuleQuery;
use Thelia\Model\TradeTermsModuleQuery;
use Thelia\Module\BaseModule;

/**
 * Which payment and delivery modules the trade terms of a customer leave open to them.
 *
 * A module the terms deny is closed. Once the terms allow at least one module of a kind (payment
 * or delivery), only the modules of that kind they allow stay open; the other kind is left alone.
 * Deleting the last module they allow opens nothing: the kind stays closed until one is allowed again.
 * The delivery the shop sets by itself on a cart of virtual products is closed by a deny only.
 * A customer with no terms, a visitor and a guest are not restricted. It comes on top of the
 * restriction by customer group, which stays what it is.
 *
 * The module is given as an id or as a closure that reads it: nothing is read for a customer whose terms close nothing.
 * The modules of a set are read once per request and per set, whatever the number of modules asked about.
 */
final class TradeTermsModuleFilter implements ResetInterface
{
    /** @var array<int, array{denied: list<int>, allowed: array<int, list<int>>}> by id of the set; allowed by module type */
    private array $rules = [];

    private ?int $virtualDeliveryModuleId = null;

    public function __construct(
        private readonly TradeTermsResolver $resolver,
    ) {
    }

    public function isPaymentModuleAllowed(int|\Closure $moduleId, ?Customer $customer): bool
    {
        return $this->isAllowed($moduleId, BaseModule::PAYMENT_MODULE_TYPE, $customer);
    }

    public function isDeliveryModuleAllowed(int|\Closure $moduleId, ?Customer $customer): bool
    {
        return $this->isAllowed($moduleId, BaseModule::DELIVERY_MODULE_TYPE, $customer);
    }

    public function reset(): void
    {
        $this->rules = [];
        $this->virtualDeliveryModuleId = null;
    }

    private function isAllowed(int|\Closure $moduleId, int $moduleType, ?Customer $customer): bool
    {
        $applicable = $this->resolver->for($customer);

        if (null === $applicable) {
            return true;
        }

        $rules = $this->rules[(int) $applicable->terms->getId()] ??= $this->load((int) $applicable->terms->getId());

        $allowed = $rules['allowed'][$moduleType] ?? [];

        $isRestricted = [] !== $allowed || $applicable->terms->restrictsModulesOfType($moduleType);

        if ([] === $rules['denied'] && !$isRestricted) {
            return true;
        }

        $moduleId = $moduleId instanceof \Closure ? $moduleId() : $moduleId;

        if (\in_array($moduleId, $rules['denied'], true)) {
            return false;
        }

        return !$isRestricted
            || \in_array($moduleId, $allowed, true)
            || (BaseModule::DELIVERY_MODULE_TYPE === $moduleType && $moduleId === $this->virtualDeliveryModuleId());
    }

    /**
     * The delivery the shop sets by itself on a cart of virtual products: the buyer never chooses it.
     */
    private function virtualDeliveryModuleId(): int
    {
        return $this->virtualDeliveryModuleId ??= (int) ModuleQuery::create()->filterByCode('VirtualProductDelivery')->select('Id')->findOne();
    }

    /**
     * @return array{denied: list<int>, allowed: array<int, list<int>>}
     */
    private function load(int $termsId): array
    {
        $rules = ['denied' => [], 'allowed' => []];

        $rows = TradeTermsModuleQuery::create()
            ->filterByTradeTermsId($termsId)
            ->joinModule()
            ->select(['ModuleId', 'Access', 'Module.Type'])
            ->find();

        foreach ($rows as $row) {
            $moduleId = (int) $row['ModuleId'];

            if (TradeTermsModuleAccess::Deny->value === $row['Access']) {
                $rules['denied'][] = $moduleId;

                continue;
            }

            $rules['allowed'][(int) $row['Module.Type']][] = $moduleId;
        }

        return $rules;
    }
}
