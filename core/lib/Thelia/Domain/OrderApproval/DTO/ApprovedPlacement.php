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

namespace Thelia\Domain\OrderApproval\DTO;

use Thelia\Model\CartItem;
use Thelia\Model\Currency;
use Thelia\Model\OrderProductTax;

/**
 * The order being placed from a cart rebuilt from an accepted request: the request it claims,
 * the currency it was frozen in, and the taxes frozen for each of its lines. The order carries
 * those amounts whatever the currency or the tax rules became since.
 */
final readonly class ApprovedPlacement
{
    /**
     * @param array<int, list<array{title: string|null, description: string|null, amount: string, promo_amount: string}>> $taxesByCartItemId
     */
    public function __construct(
        public int $requestId,
        public Currency $currency,
        private array $taxesByCartItemId,
    ) {
    }

    /**
     * The frozen taxes of one line, as the rows the order writes; null for a line the request does not hold.
     *
     * @return list<OrderProductTax>|null
     */
    public function taxesOf(CartItem $cartItem): ?array
    {
        $taxes = $this->taxesByCartItemId[(int) $cartItem->getId()] ?? null;

        if (null === $taxes) {
            return null;
        }

        return array_map(
            static fn (array $tax): OrderProductTax => (new OrderProductTax())
                ->setTitle((string) $tax['title'])
                ->setDescription($tax['description'])
                ->setAmount($tax['amount'])
                ->setPromoAmount($tax['promo_amount']),
            $taxes,
        );
    }
}
