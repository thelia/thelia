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

use Thelia\Domain\Accounting\InvoiceTaxBreakdown;
use Thelia\Model\OrderQuery;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * The taxes of an order by rate, for the templates that print them, the invoice first.
 */
final class OrderTaxExtension extends AbstractExtension
{
    public function __construct(
        private readonly InvoiceTaxBreakdown $breakdown,
    ) {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('order_tax_breakdown', $this->orderTaxBreakdown(...)),
            new TwigFunction('order_split_postage_taxes', $this->orderSplitPostageTaxes(...)),
            new TwigFunction('order_line_tax_rates', $this->orderLineTaxRates(...)),
            new TwigFunction('order_fixed_taxes_in_base', $this->orderFixedTaxesInBase(...)),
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
