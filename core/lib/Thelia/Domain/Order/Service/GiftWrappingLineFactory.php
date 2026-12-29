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

namespace Thelia\Domain\Order\Service;

use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Exception\PropelException;
use Thelia\Domain\Checkout\Service\GiftWrappingProvider;
use Thelia\Domain\Taxation\TaxEngine\Calculator;
use Thelia\Domain\Taxation\TaxEngine\OrderProductTaxCollection;
use Thelia\Domain\Taxation\TaxEngine\TaxCalculatorFactoryInterface;
use Thelia\Model\Cart as CartModel;
use Thelia\Model\Country;
use Thelia\Model\Currency;
use Thelia\Model\GiftWrapping;
use Thelia\Model\Order as ModelOrder;
use Thelia\Model\OrderProduct;
use Thelia\Model\OrderProductTax;
use Thelia\Model\State;
use Thelia\Model\TaxRule;

/**
 * Turns the gift wrapping a cart carries into a line of the order.
 *
 * A line, and not a column beside the postage: an order line already knows how to hold a
 * price, a tax and a wording frozen at the moment of the sale, and everything downstream
 * — the invoice, the credit note, the accounting export, the totals — already walks the
 * lines. A column would have to be taught to each of them, one at a time, and forgotten
 * by the next one written.
 *
 * What is frozen is what the buyer was shown: the wording in the language of the order,
 * the price as it stood, and the name of the tax rule that was applied. Renaming or
 * repricing the service afterwards, or deleting it outright, leaves the invoice saying
 * what it said the day it was issued.
 */
readonly class GiftWrappingLineFactory
{
    public function __construct(
        private GiftWrappingProvider $giftWrappingProvider,
        private TranslationProvider $translationProvider,
        private TaxCalculatorFactoryInterface $taxCalculatorFactory,
    ) {
    }

    /**
     * Writes the service line and its taxes, and answers null when there is nothing to
     * write — which is the normal case: no wrapping picked, or one the shop stopped
     * offering while the cart was sitting there.
     *
     * @throws PropelException
     */
    public function createFor(
        ModelOrder $placedOrder,
        CartModel $cart,
        Country $taxCountry,
        ?State $taxState,
        string $locale,
        ConnectionInterface $connection,
        bool $vatExempted = false,
    ): ?OrderProduct {
        $frozen = $this->freeze($cart, $taxCountry, $taxState, $locale, $vatExempted);

        return null === $frozen ? null : $this->createFrozen($placedOrder, $frozen, $connection);
    }

    /**
     * The line the wrapping of the cart would be, as plain data: what an order approval
     * request keeps, so that the order placed once it is accepted carries the wrapping at the
     * price and with the taxes the approver saw, whatever the shop changed since. Null when
     * the cart names no wrapping the shop still offers.
     *
     * @return array{code: string, title: string|null, description: string|null, price: string, tax_rule_title: string|null, tax_rule_description: string|null, taxes: list<array{title: string|null, description: string|null, amount: string, tax_rate?: string|null, tax_country?: string|null}>}|null
     *
     * @throws PropelException
     */
    public function freeze(CartModel $cart, Country $taxCountry, ?State $taxState, string $locale, bool $vatExempted = false): ?array
    {
        $giftWrapping = $this->giftWrappingProvider->findActive(
            null === $cart->getGiftWrappingId() ? null : (int) $cart->getGiftWrappingId()
        );

        if (!$giftWrapping instanceof GiftWrapping) {
            return null;
        }

        $untaxedPrice = $giftWrapping->getPriceIn($cart->getCurrency());
        $taxes = $vatExempted ? [] : $this->computeTaxes($giftWrapping->getTaxRule(), $taxCountry, $taxState, $untaxedPrice, $locale, $cart->getCurrency());
        $taxRuleI18n = $this->translationProvider->getTaxRuleTranslation($locale, (int) $giftWrapping->getTaxRuleId());

        return [
            'code' => (string) $giftWrapping->getCode(),
            'title' => $this->giftWrappingProvider->title($giftWrapping, $locale),
            'description' => $this->giftWrappingProvider->description($giftWrapping, $locale),
            'price' => (string) $untaxedPrice,
            'tax_rule_title' => $taxRuleI18n->getTitle(),
            'tax_rule_description' => $taxRuleI18n->getDescription(),
            'taxes' => array_map(static fn (OrderProductTax $tax): array => [
                'title' => $tax->getTitle(),
                'description' => $tax->getDescription(),
                'amount' => (string) $tax->getAmount(),
                'tax_rate' => null === $tax->getTaxRate() ? null : (string) $tax->getTaxRate(),
                'tax_country' => $tax->getTaxCountry(),
            ], $taxes),
        ];
    }

    /**
     * Writes the service line and its taxes from what {@see freeze()} answered.
     *
     * @param array{code: string, title: string|null, description: string|null, price: string, tax_rule_title: string|null, tax_rule_description: string|null, taxes: list<array{title: string|null, description: string|null, amount: string, tax_rate?: string|null, tax_country?: string|null}>} $frozen
     *
     * @throws PropelException
     */
    public function createFrozen(ModelOrder $placedOrder, array $frozen, ConnectionInterface $connection): OrderProduct
    {
        $orderProduct = (new OrderProduct())
            ->setOrderId($placedOrder->getId())
            // No catalogue reference to copy, so the code of the service stands in: an
            // export grouping by reference then groups the wrappings together, which is
            // the reading a merchant wants of them.
            ->setProductRef($frozen['code'])
            ->setProductSaleElementsRef($frozen['code'])
            ->setProductSaleElementsId(null)
            ->setTitle($frozen['title'])
            ->setDescription($frozen['description'])
            ->setQuantity(1)
            ->setPrice($frozen['price'])
            ->setPromoPrice('0.000000')
            ->setWasNew(0)
            ->setWasInPromo(0)
            ->setVirtual(0)
            ->setIsOffered(0)
            ->setTaxRuleTitle($frozen['tax_rule_title'])
            ->setTaxRuleDescription($frozen['tax_rule_description'])
            ->setLineType(OrderProduct::LINE_TYPE_SERVICE);

        $orderProduct->save($connection);

        foreach ($frozen['taxes'] as $tax) {
            // The line is never in promotion, and the column is not nullable: the promo
            // amount mirrors the plain one so a reader taking either reads the same tax.
            (new OrderProductTax())
                ->setOrderProductId($orderProduct->getId())
                ->setTitle((string) $tax['title'])
                ->setDescription($tax['description'])
                ->setAmount($tax['amount'])
                ->setPromoAmount($tax['amount'])
                // Absent from a wrapping frozen by an approval request made before they were kept.
                ->setTaxRate($tax['tax_rate'] ?? null)
                ->setTaxCountry($tax['tax_country'] ?? null)
                ->save($connection);
        }

        return $orderProduct;
    }

    /**
     * The tax the wrapping's own rule puts on its price, broken down the way a product
     * line's is so the invoice can state each tax by name.
     *
     * A wrapping the shop offers still goes through the engine: the rule may be there for
     * the accounting, and a zero amount recorded under its name reads better on the
     * invoice than no line at all.
     *
     * @return list<OrderProductTax>
     *
     * @throws PropelException
     */
    private function computeTaxes(
        ?TaxRule $taxRule,
        Country $taxCountry,
        ?State $taxState,
        float $untaxedPrice,
        string $locale,
        ?Currency $currency,
    ): array {
        if (!$taxRule instanceof TaxRule) {
            return [];
        }

        $taxCollection = new OrderProductTaxCollection();

        Calculator::forCurrency($this->taxCalculatorFactory->createTaxCalculator(), $currency)
            ->loadTaxRuleWithoutProduct($taxRule, $taxCountry, $taxState)
            ->getTaxedPrice($untaxedPrice, $taxCollection, $locale);

        $taxes = [];

        foreach ($taxCollection as $tax) {
            /* @var OrderProductTax $tax */
            // The line is never in promotion, and the column is not nullable: the promo
            // amount mirrors the plain one so a reader taking either reads the same tax.
            $taxes[] = $tax->setPromoAmount($tax->getAmount());
        }

        return $taxes;
    }
}
