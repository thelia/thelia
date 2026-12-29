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

namespace Thelia\Domain\Order\Twig;

use Thelia\Domain\Accounting\CreditNoteTaxBreakdown;
use Thelia\Domain\Accounting\InvoiceTaxBreakdown;
use Thelia\Model\OrderQuery;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * The taxes of an order or of a credit note by rate, for the documents that print them.
 */
final class OrderTaxExtension extends AbstractExtension
{
    public function __construct(
        private readonly InvoiceTaxBreakdown $breakdown,
        private readonly CreditNoteTaxBreakdown $creditNoteBreakdown,
    ) {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('order_tax_breakdown', $this->orderTaxBreakdown(...)),
            new TwigFunction('order_split_postage_taxes', $this->orderSplitPostageTaxes(...)),
            new TwigFunction('order_line_tax_rates', $this->orderLineTaxRates(...)),
            new TwigFunction('order_fixed_taxes_in_base', $this->orderFixedTaxesInBase(...)),
            new TwigFunction('order_line_totals', $this->orderLineTotals(...)),
            new TwigFunction('credit_note_amounts', $this->creditNoteAmounts(...)),
        ];
    }

    /**
     * Base and tax of each rate, highest rate first, as `['rate' => …, 'base' => …, 'tax' => …]`.
     * An empty list for an unknown order.
     *
     * @return list<array{rate: float, base: float, tax: float}>
     */
    public function orderTaxBreakdown(int|string|null $orderId): array
    {
        $order = null === $orderId || '' === $orderId ? null : OrderQuery::create()->findPk((int) $orderId);

        return null === $order ? [] : $this->breakdown->ofOrder($order);
    }

    /**
     * What the bases of the breakdown hold of the taxes of a fixed amount.
     */
    public function orderFixedTaxesInBase(int|string|null $orderId): float
    {
        $order = null === $orderId || '' === $orderId ? null : OrderQuery::create()->findPk((int) $orderId);

        return null === $order ? 0.0 : $this->breakdown->fixedTaxesInBaseOfOrder($order);
    }

    /**
     * The tax rate of each line, by order line id.
     *
     * @return array<int, float>
     */
    public function orderLineTaxRates(int|string|null $orderId): array
    {
        $order = null === $orderId || '' === $orderId ? null : OrderQuery::create()->findPk((int) $orderId);

        return null === $order ? [] : $this->breakdown->lineRatesOfOrder($order);
    }

    /**
     * The total without tax of each line, by order line id: they add up to the total of the items.
     *
     * @return array<int, float>
     */
    public function orderLineTotals(int|string|null $orderId): array
    {
        $order = null === $orderId || '' === $orderId ? null : OrderQuery::create()->findPk((int) $orderId);

        return null === $order ? [] : $this->breakdown->lineTotalsOfOrder($order);
    }

    /**
     * The lines, the totals and the rates of a credit note of the CreditNote module; null for an unknown one.
     *
     * @return array{lines: array<int, array{rate: float, untaxed: float, taxed: float}>, rates: list<array{rate: float, base: float, tax: float}>, rates_before_discount: bool, fixed_taxes: float, gross: float, untaxed_discount: float, untaxed: float, tax: float, taxed: float}|null
     */
    public function creditNoteAmounts(int|string|null $creditNoteId): ?array
    {
        return null === $creditNoteId || '' === $creditNoteId ? null : $this->creditNoteBreakdown->ofCreditNote((int) $creditNoteId);
    }

    /**
     * The shares of a postage taxed at more than one rate; empty when it has one rate.
     *
     * @return list<array{rate: float, base: float, tax: float}>
     */
    public function orderSplitPostageTaxes(int|string|null $orderId): array
    {
        $order = null === $orderId || '' === $orderId ? null : OrderQuery::create()->findPk((int) $orderId);

        return null === $order ? [] : $this->breakdown->splitPostageOfOrder($order);
    }
}
