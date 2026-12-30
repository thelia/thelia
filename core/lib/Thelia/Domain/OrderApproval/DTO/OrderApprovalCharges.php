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

use Thelia\Domain\OrderApproval\Service\OrderApprovalAmount;
use Thelia\Model\OrderApprovalRequest;

/**
 * What a request adds to its lines, as the buyer is charged it: the delivery and the gift wrapping,
 * taxes included. With the discount of the request, they account for its total.
 *
 * A request keeps the postage the cart quoted, taxes included, even for a buyer exempted of VAT.
 * Such a buyer pays it without its tax: it is the case when no line carries a tax and the total is
 * closer to the postage without tax than to the quoted one.
 */
final readonly class OrderApprovalCharges
{
    public function __construct(
        public string $deliveryAmount,
        public ?string $giftWrappingAmount,
        public ?string $giftWrappingTitle,
    ) {
    }

    /**
     * @param list<OrderApprovalLineView> $lines
     */
    public static function of(OrderApprovalRequest $request, array $lines): self
    {
        $wrapping = null === $request->getGiftWrapping() ? null : json_decode($request->getGiftWrapping(), true);
        $wrappingAmount = null;
        $wrappingTitle = null;

        if (\is_array($wrapping)) {
            $micros = array_sum(array_map(
                static fn (string $amount): int => OrderApprovalAmount::toMicros($amount),
                [(string) ($wrapping['price'] ?? '0'), ...array_column($wrapping['taxes'] ?? [], 'amount')],
            ));
            // To the cent, as the cart counts the wrapping in its total.
            $wrappingAmount = OrderApprovalAmount::fromMicros((int) round($micros / 10_000) * 10_000);
            $wrappingTitle = (string) ($wrapping['title'] ?? $wrapping['code'] ?? '');
        }

        return new self(self::deliveryOf($request, $lines, $wrappingAmount ?? OrderApprovalAmount::ZERO), $wrappingAmount, $wrappingTitle);
    }

    /**
     * @param list<OrderApprovalLineView> $lines
     */
    private static function deliveryOf(OrderApprovalRequest $request, array $lines, string $wrappingAmount): string
    {
        $quoted = OrderApprovalAmount::normalize($request->getPostage());
        $tax = OrderApprovalAmount::normalize($request->getPostageTax());

        if (OrderApprovalAmount::isZero($tax)) {
            return $quoted;
        }

        $goods = 0;

        foreach ($lines as $line) {
            if (OrderApprovalAmount::toMicros($line->frozenTaxedUnitPrice) !== OrderApprovalAmount::toMicros($line->frozenUnitPrice)) {
                return $quoted;
            }

            $goods += OrderApprovalAmount::toMicros($line->frozenTaxedTotal);
        }

        $goods = max(0, $goods - OrderApprovalAmount::toMicros(OrderApprovalAmount::normalize($request->getDiscount())));
        $delivery = OrderApprovalAmount::toMicros(OrderApprovalAmount::normalize($request->getTotalAmount()))
            - $goods
            - OrderApprovalAmount::toMicros($wrappingAmount);
        $untaxed = OrderApprovalAmount::subtract($quoted, $tax);

        return abs($delivery - OrderApprovalAmount::toMicros($untaxed)) < abs($delivery - OrderApprovalAmount::toMicros($quoted))
            ? $untaxed
            : $quoted;
    }
}
