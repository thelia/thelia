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

namespace Thelia\Domain\Purchasing\SupplierOrder;

use Thelia\Model\CountryQuery;
use Thelia\Model\CurrencyQuery;
use Thelia\Model\OrderQuery;
use Thelia\Model\SupplierOrder;
use Thelia\Model\SupplierOrderLineQuery;
use Thelia\Model\SupplierQuery;

/**
 * The variables of the purchase order document and of the e-mail that carries it. Nothing of the
 * customer of an order the supplier order came from goes out but its reference.
 *
 * Amounts are decimals of scale 6 in the currency of the order, dates are Y-m-d.
 */
final readonly class SupplierOrderDocumentContext
{
    /**
     * @return array<string, mixed>
     */
    public function build(SupplierOrder $order, string $locale, ?string $customMessage = null): array
    {
        $supplier = SupplierQuery::create()->findPk($order->getSupplierId());
        $country = null === $supplier?->getCountryId() ? null : CountryQuery::create()->findPk($supplier->getCountryId());
        // The customer orders the sales asked the lines for, one reference after the other.
        $sourceOrderRefs = array_values(array_unique(array_map(strval(...), OrderQuery::create()
            ->useSupplierOrderLineOrderQuery()
                ->useSupplierOrderLineQuery()
                    ->filterBySupplierOrderId((int) $order->getId())
                ->endUse()
            ->endUse()
            ->orderById()
            ->select(['Ref'])
            ->find()
            ->getData())));
        $sourceOrderRef = [] === $sourceOrderRefs ? null : implode(', ', $sourceOrderRefs);
        $lines = [];
        $totalInMillionths = 0;

        foreach (SupplierOrderLineQuery::create()->filterBySupplierOrderId($order->getId())->orderByPosition()->orderById()->find() as $line) {
            $quantity = (float) $line->getQuantity();
            $unitPrice = $line->getUnitPrice();
            $total = null;

            if (null !== $unitPrice) {
                $lineTotalInMillionths = (int) round($quantity * (float) $unitPrice * 1_000_000);
                $totalInMillionths += $lineTotalInMillionths;
                $total = self::decimal($lineTotalInMillionths);
            }

            $lines[] = [
                'position' => \count($lines) + 1,
                'supplier_ref' => $line->getSupplierRef(),
                'ref' => (string) $line->getProductSaleElementsRef(),
                'title' => (string) $line->getTitle(),
                'quantity' => $quantity,
                'unit_price' => null === $unitPrice ? null : self::decimal((int) round((float) $unitPrice * 1_000_000)),
                'total' => $total,
                'expected_on' => self::date($line->getConfirmedOn() ?? $line->getExpectedOn()),
            ];
        }

        $context = [
            'supplier_order' => [
                'id' => (int) $order->getId(),
                'ref' => (string) $order->getRef(),
                'state' => (string) $order->getState(),
                'currency_code' => (string) CurrencyQuery::create()->findPk($order->getCurrencyId())?->getCode(),
                'sent_at' => self::date($order->getSentAt()),
                'expected_on' => self::date($order->getExpectedOn()),
                'acknowledgement_ref' => $order->getAcknowledgementRef(),
                'source_order_ref' => $sourceOrderRef,
                'payment_terms' => $supplier?->getPaymentTerms(),
            ],
            'supplier' => [
                'name' => (string) $supplier?->getName(),
                'order_email' => $supplier?->getOrderEmail(),
                'address1' => $supplier?->getAddress1(),
                'address2' => $supplier?->getAddress2(),
                'zipcode' => $supplier?->getZipcode(),
                'city' => $supplier?->getCity(),
                'country' => null === $country ? null : (string) $country->setLocale($locale)->getTitle(),
                'phone' => $supplier?->getPhone(),
            ],
            'lines' => $lines,
            'totals' => [
                'total_excluding_taxes' => self::decimal($totalInMillionths),
                'line_count' => \count($lines),
            ],
            'locale' => $locale,
            'document_locale' => $locale,
            // For the subject of the e-mail, a flat variable as the other messages have.
            'supplier_order_ref' => (string) $order->getRef(),
        ];

        if (null !== $customMessage) {
            $context['custom_message'] = $customMessage;
        }

        return $context;
    }

    private static function decimal(int $millionths): string
    {
        $sign = $millionths < 0 ? '-' : '';
        $millionths = abs($millionths);

        return \sprintf('%s%d.%06d', $sign, intdiv($millionths, 1_000_000), $millionths % 1_000_000);
    }

    private static function date(mixed $date): ?string
    {
        return $date instanceof \DateTimeInterface ? $date->format('Y-m-d') : null;
    }
}
