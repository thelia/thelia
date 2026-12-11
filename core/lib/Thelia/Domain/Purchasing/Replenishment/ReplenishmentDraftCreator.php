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

namespace Thelia\Domain\Purchasing\Replenishment;

use Thelia\Domain\Purchasing\SupplierOrder\SupplierOrderService;
use Thelia\Model\Lang;
use Thelia\Model\SupplierOrder;

/**
 * Turns the quantities the merchant kept on the replenishment screen into one draft per
 * supplier, through the supplier order service: nothing is sent, the drafts wait to be read.
 */
final readonly class ReplenishmentDraftCreator
{
    public function __construct(private SupplierOrderService $orders)
    {
    }

    /**
     * @param array<int, array<int, int|float>> $quantitiesBySupplierThenPse quantities by supplier id, then by product sale element id;
     *                                                                       a quantity of zero or less is left out, a supplier left
     *                                                                       with nothing gets no draft
     * @param string|null                       $locale                      the language the titles of the lines are frozen in; null: the
     *                                                                       default language of the shop
     *
     * @return list<SupplierOrder> the drafts, in the order of the suppliers given
     */
    public function createDrafts(array $quantitiesBySupplierThenPse, ?string $locale = null): array
    {
        $locale ??= Lang::getDefaultLanguage()->getLocale();
        $drafts = [];

        foreach ($quantitiesBySupplierThenPse as $supplierId => $quantities) {
            $quantities = array_filter($quantities, static fn (int|float $quantity): bool => $quantity > 0);

            if ([] === $quantities) {
                continue;
            }

            $draft = $this->orders->createDraft((int) $supplierId);

            foreach ($quantities as $productSaleElementsId => $quantity) {
                $this->orders->addLine((int) $draft->getId(), (int) $productSaleElementsId, (float) $quantity, (string) $locale);
            }

            $drafts[] = $draft;
        }

        return $drafts;
    }
}
