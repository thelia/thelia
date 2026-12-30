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

namespace Thelia\Domain\OrderApproval\Service;

use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Exception\PropelException;
use Propel\Runtime\Map\TableMap;
use Propel\Runtime\Propel;
use Psr\Clock\ClockInterface;
use Symfony\Contracts\EventDispatcher\Event;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Domain\Catalog\Stock\StockReservationService;
use Thelia\Domain\Checkout\Service\ExpressCheckoutTotal;
use Thelia\Domain\Company\Service\CompanyMembershipReader;
use Thelia\Domain\Order\Service\GiftWrappingLineFactory;
use Thelia\Domain\Order\Service\TaxProvider;
use Thelia\Domain\OrderApproval\Event\OrderApprovalRequestEvent;
use Thelia\Domain\OrderApproval\OrderApprovalActor;
use Thelia\Domain\OrderApproval\OrderApprovalEventAction;
use Thelia\Domain\OrderApproval\OrderApprovalSettings;
use Thelia\Domain\OrderApproval\OrderApprovalStatus;
use Thelia\Domain\OrderApproval\Rule\OrderApprovalTrigger;
use Thelia\Domain\Pricing\MoneyRounding;
use Thelia\Domain\Pricing\OrderLineRounding;
use Thelia\Domain\Quote\Cart\QuoteCartSwitcher;
use Thelia\Domain\Taxation\Service\TaxationCountryResolver;
use Thelia\Model\Address;
use Thelia\Model\Cart;
use Thelia\Model\CartAddress;
use Thelia\Model\CartItem;
use Thelia\Model\CartItemQuery;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Currency;
use Thelia\Model\Map\OrderApprovalRequestTableMap;
use Thelia\Model\OrderApprovalRequest;
use Thelia\Model\OrderProductTax;
use Thelia\Model\ProductI18nQuery;

/**
 * Freezes the cart of a buyer in an approval request and empties the cart.
 *
 * The request keeps what the order would be: the lines with their prices and their taxes, the
 * total, the currency, a copy of the addresses, the carrier, the payment module, the delivery
 * choices and the coupons whose discount it freezes ({@see OrderApprovalCoupons}). Written in one transaction with the emptying of the cart, so that a cart is never both
 * frozen and still holding its lines, nor emptied for nothing. The lines are read in one statement
 * and written in one statement; the stock the cart held is given back, as the stock is not held
 * while the request waits. The cart of a quote gives its quote to the request, line by line, so that
 * the order placed once it is accepted is the order of that quote.
 *
 * Works without a session: the front API and the command line freeze a cart the same way.
 */
final readonly class OrderApprovalSubmitter
{
    public function __construct(
        private CompanyMembershipReader $membershipReader,
        private OrderApprovalRuleEvaluator $evaluator,
        private ExpressCheckoutTotal $checkoutTotal,
        private TaxProvider $taxProvider,
        private GiftWrappingLineFactory $giftWrappingLineFactory,
        private OrderApprovalHistory $history,
        private OrderApprovalSettings $settings,
        private OrderApprovalNotifier $notifier,
        private EventDispatcherInterface $dispatcher,
        private ClockInterface $clock,
        private OrderApprovalCoupons $coupons,
        private ?StockReservationService $stockReservation = null,
        private ?QuoteCartSwitcher $quoteCartSwitcher = null,
    ) {
    }

    /**
     * @param list<OrderApprovalTrigger> $triggers why the order waits, as the rules answered
     *
     * @throws PropelException
     * @throws \Throwable      nothing is written when the freeze fails
     */
    public function submit(Cart $cart, array $triggers): OrderApprovalRequest
    {
        $customer = $cart->getCustomer() ?? throw new \LogicException('Only the cart of a customer is submitted for approval.');
        $membership = $this->membershipReader->membershipOf($customer)
            ?? throw new \LogicException('Only the cart of a buyer of a company is submitted for approval.');

        $locale = $customer->getCustomerLang()->getLocale();
        $taxedFor = $this->checkoutTotal->addressTheCartIsTaxedFor($cart);
        $currency = $cart->getCurrency() ?? Currency::getDefaultCurrency();
        $lines = $this->linesOf($cart, $taxedFor, $cart->getCartAddressRelatedByAddressInvoiceId(), $locale);
        $giftWrapping = null === $taxedFor?->getCountry() ? null : $this->giftWrappingLineFactory->freeze($cart, $taxedFor->getCountry(), $taxedFor->getState(), $locale, $cart->isVatExempted());
        $total = null === $this->checkoutTotal->of($cart) ? null : $this->chargedTotal($cart, $lines, $giftWrapping);
        // The discount of a quote is the one that was agreed: a code the session still holds was typed
        // for the ordinary cart of the buyer, and stays with it.
        $coupons = null === $cart->getQuoteId() ? $this->coupons->keptForTheCart() : [];
        $now = $this->clock->now();

        $request = (new OrderApprovalRequest())
            ->setCompanyId($membership->companyId)
            ->setCustomerId((int) $customer->getId())
            ->setStatus(OrderApprovalStatus::Pending->value)
            ->setTriggerReasons(json_encode(array_map(static fn (OrderApprovalTrigger $trigger): array => $trigger->toArray(), $triggers), \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE))
            ->setCurrencyId((int) $currency->getId())
            ->setTotalAmount(null === $total ? OrderApprovalAmount::ZERO : OrderApprovalAmount::fromFloat($total))
            ->setTotalAmountDefaultCurrency(null === $total ? OrderApprovalAmount::ZERO : $this->evaluator->inDefaultCurrency($cart, $total))
            ->setPostage(OrderApprovalAmount::normalize($cart->getPostage()))
            ->setPostageTax(OrderApprovalAmount::normalize($cart->getPostageTax()))
            ->setPostageTaxRuleTitle($cart->getPostageTaxRuleTitle())
            ->setDiscount(OrderApprovalAmount::normalize($cart->getDiscount()))
            ->setVatExempted($cart->isVatExempted() ? 1 : 0)
            ->setDeliveryAddress(self::snapshot($cart->getCartAddressRelatedByAddressDeliveryId()))
            ->setInvoiceAddress(self::snapshot($cart->getCartAddressRelatedByAddressInvoiceId()))
            ->setDeliveryModuleId($cart->getDeliveryModuleId())
            ->setPaymentModuleId($cart->getPaymentModuleId())
            ->setCustomerPaymentMethodId($cart->getCustomerPaymentMethodId())
            ->setGiftWrappingId($cart->getGiftWrappingId())
            ->setGiftMessage($cart->getGiftMessage())
            ->setGiftWrapping(null === $giftWrapping ? null : json_encode($giftWrapping, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE))
            ->setDeliveryDate($cart->getDeliveryDate())
            ->setDeliverySlotId($cart->getDeliverySlotId())
            ->setQuoteId($cart->getQuoteId())
            ->setQuoteRevision($cart->getQuoteRevision())
            ->setSaleUnitId($cart->getSaleUnitId())
            ->setExpiresAt($now->modify(\sprintf('+%d days', $this->settings->expiryDays())));

        $connection = Propel::getWriteConnection(OrderApprovalRequestTableMap::DATABASE_NAME);
        $connection->beginTransaction();

        try {
            $request->save($connection);
            $this->insertLines((int) $request->getId(), $lines, $connection);
            $this->coupons->freeze((int) $request->getId(), (int) $customer->getId(), (int) $cart->getId(), $coupons, $connection);
            $this->history->record((int) $request->getId(), OrderApprovalEventAction::Created, OrderApprovalActor::customer($customer), null, $connection);
            $this->emptyTheCart($cart, $connection);

            $connection->commit();
        } catch (\Throwable $throwable) {
            $connection->rollBack();

            throw $throwable;
        }

        $cart->clearCartItems();

        // The quote now belongs to the request: the emptied cart takes lines again, and the buyer finds
        // the cart that was set aside while they paid the quote.
        $this->quoteCartSwitcher?->letGoOfTheQuote($cart);

        // The coupons now belong to the request, as they would to an order: the session lets them go.
        if ([] !== $coupons) {
            $this->dispatcher->dispatch(new Event(), TheliaEvents::COUPON_CLEAR_ALL);
        }

        $this->dispatcher->dispatch(
            new OrderApprovalRequestEvent($request, OrderApprovalEventAction::Created, OrderApprovalActor::customer($customer)),
            TheliaEvents::ORDER_APPROVAL_CREATE,
        );
        $this->notifier->requestToApprovers($request);

        return $request;
    }

    /**
     * The cart of a quote whose request is already open: nothing is frozen again, and the buyer is left
     * as {@see submit()} leaves them.
     *
     * @throws PropelException
     */
    public function letGoOfTheCart(Cart $cart): void
    {
        $connection = Propel::getWriteConnection(OrderApprovalRequestTableMap::DATABASE_NAME);
        $connection->beginTransaction();

        try {
            $this->emptyTheCart($cart, $connection);
            $connection->commit();
        } catch (\Throwable $throwable) {
            $connection->rollBack();

            throw $throwable;
        }

        $cart->clearCartItems();
        $this->quoteCartSwitcher?->letGoOfTheQuote($cart);
    }

    /**
     * The copy of an address of the cart a request keeps, as JSON, without its identifiers.
     */
    public static function snapshot(?CartAddress $address): ?string
    {
        if (null === $address) {
            return null;
        }

        $fields = $address->toArray(TableMap::TYPE_FIELDNAME);
        unset($fields['id'], $fields['created_at'], $fields['updated_at']);

        foreach ($fields as $name => $value) {
            if ($value instanceof \DateTimeInterface) {
                $fields[$name] = $value->format('Y-m-d H:i:s');
            }
        }

        return json_encode($fields, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE);
    }

    /**
     * The lines of the cart, in its order. A line a promotion offers is one of them: the discount
     * frozen with the request pays for it, and no promotion is played again on the rebuilt cart.
     *
     * Each line is taxed where the order would tax it: the delivery country for what is shipped,
     * the invoice country for a line that is not under the rules of the Union.
     *
     * @return list<array<string, int|float|string|null>>
     *
     * @throws PropelException
     */
    private function linesOf(Cart $cart, Address|CartAddress|null $taxedFor, ?CartAddress $invoiceAddress, string $locale): array
    {
        /** @var list<CartItem> $items */
        $items = [...CartItemQuery::create()
            ->filterByCartId((int) $cart->getId())
            ->joinWithProduct()
            ->joinWithProductSaleElements()
            ->orderById()
            ->find()];

        $titles = [];

        /** @var array{Id: int|string, Title: string|null} $row */
        foreach (ProductI18nQuery::create()
            ->filterById(array_map(static fn (CartItem $item): int => (int) $item->getProductId(), $items))
            ->filterByLocale($locale)
            ->select(['Id', 'Title'])
            ->find() as $row) {
            $titles[(int) $row['Id']] = $row['Title'];
        }

        $vatExempted = $cart->isVatExempted();
        $taxationCountryResolver = TaxationCountryResolver::fromShopConfiguration();
        $taxCountry = $taxedFor?->getCountry();
        $lines = [];

        foreach ($items as $position => $item) {
            $product = $item->getProduct();
            $promo = 1 === (int) $item->getPromo();
            $price = OrderApprovalAmount::normalize($item->getPrice());
            $promoPrice = OrderApprovalAmount::normalize($item->getPromoPrice());
            $taxes = [];

            if (!$vatExempted && null !== $taxCountry) {
                $linePlace = $taxationCountryResolver->placeForLine(1 !== (int) $product->getVirtual(), $taxCountry, $taxedFor->getState(), $invoiceAddress?->getCountry(), $invoiceAddress?->getState());

                /** @var OrderProductTax $tax */
                foreach ($this->taxProvider->computeTaxesForCartItem($product, $linePlace->country, (float) $price, (float) $promoPrice, $locale, $linePlace->state, $cart->getCurrency()) ?? [] as $tax) {
                    $taxes[] = [
                        'title' => $tax->getTitle(),
                        'description' => $tax->getDescription(),
                        'amount' => OrderApprovalAmount::normalize($tax->getAmount()),
                        'promo_amount' => OrderApprovalAmount::normalize($tax->getPromoAmount()),
                        'tax_rate' => null === $tax->getTaxRate() ? null : (string) $tax->getTaxRate(),
                        'tax_country' => $tax->getTaxCountry(),
                    ];
                }
            }

            $taxed = OrderApprovalAmount::add(
                $promo ? $promoPrice : $price,
                ...array_map(static fn (array $tax): string => $promo ? $tax['promo_amount'] : $tax['amount'], $taxes),
            );

            $lines[] = [
                'product_id' => (int) $item->getProductId(),
                'product_sale_elements_id' => (int) $item->getProductSaleElementsId(),
                'product_ref' => $product->getRef(),
                'product_sale_elements_ref' => $item->getProductSaleElements()?->getRef(),
                'title' => mb_substr((string) ($titles[(int) $item->getProductId()] ?? $product->getRef()), 0, 255),
                'quantity' => (float) $item->getQuantity(),
                'price' => $price,
                'promo_price' => $promoPrice,
                'promo' => $promo ? 1 : 0,
                'taxed_price' => $taxed,
                'taxes' => json_encode($taxes, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE),
                'bundle_composition' => $item->getBundleComposition(),
                'price_list_id' => $item->getPriceListId(),
                'subscription_plan_id' => $item->getSubscriptionPlanId(),
                'quote_item_id' => $item->getQuoteItemId(),
                'is_offered' => 1 === (int) $item->getIsOffered() ? 1 : 0,
                'offered_by_coupon_id' => $item->getOfferedByCouponId(),
                'position' => $position,
            ];
        }

        return $lines;
    }

    /**
     * What the order of the request will charge: its frozen lines and gift wrapping under the rounding
     * of an order, which rounds each tax of a unit on its own where a cart rounds the price with taxes,
     * less the discount, plus the postage.
     *
     * @param list<array<string, int|float|string|null>>                              $lines
     * @param array{price: string, taxes: list<array{amount: string, ...}>, ...}|null $giftWrapping
     *
     * @throws PropelException
     */
    private function chargedTotal(Cart $cart, array $lines, ?array $giftWrapping): float
    {
        $rounding = OrderLineRounding::inMode(ConfigQuery::getOrderRoundingMode(), false, false);
        $goods = null === $giftWrapping ? 0.0 : $rounding->lineTotal(1.0, (float) $giftWrapping['price'], self::unitTaxes($giftWrapping['taxes'], false));

        foreach ($lines as $line) {
            $promo = 1 === $line['promo'];
            $goods += $rounding->lineTotal(
                (float) $line['quantity'],
                (float) $line[$promo ? 'promo_price' : 'price'],
                self::unitTaxes(json_decode((string) $line['taxes'], true, flags: \JSON_THROW_ON_ERROR), $promo),
            );
        }

        $goods = MoneyRounding::toTheCent($goods);
        $postage = $cart->isVatExempted() ? $cart->getUntaxedPostage() : (float) $cart->getPostage();

        return MoneyRounding::toTheCent(max(0.0, $goods - (float) $cart->getDiscount()) + $postage);
    }

    /**
     * The taxes of a frozen line on one unit, as the order will keep them.
     *
     * @param list<array{amount: string, promo_amount?: string, ...}> $taxes
     *
     * @return list<float>
     */
    public static function unitTaxes(array $taxes, bool $promo): array
    {
        return array_map(static fn (array $tax): float => round((float) ($promo ? $tax['promo_amount'] ?? $tax['amount'] : $tax['amount']), 6), $taxes);
    }

    /**
     * @param list<array<string, int|float|string|null>> $lines
     */
    private function insertLines(int $requestId, array $lines, ConnectionInterface $connection): void
    {
        if ([] === $lines) {
            return;
        }

        $columns = ['order_approval_request_id', ...array_keys($lines[0])];
        $row = '('.implode(', ', array_fill(0, \count($columns), '?')).')';
        $statement = $connection->prepare(
            'INSERT INTO order_approval_request_item ('.implode(', ', $columns).') VALUES '.implode(', ', array_fill(0, \count($lines), $row)),
        );

        $values = [];

        foreach ($lines as $line) {
            $values[] = $requestId;

            foreach ($line as $value) {
                $values[] = $value;
            }
        }

        $statement->execute($values);
    }

    /**
     * The cart is free again: no line, no discount, nothing of what was asked for the delivery of the
     * frozen order, and the stock it held handed back.
     */
    private function emptyTheCart(Cart $cart, ConnectionInterface $connection): void
    {
        $this->stockReservation?->releaseCart((int) $cart->getId(), $connection);

        CartItemQuery::create()->filterByCartId((int) $cart->getId())->delete($connection);

        $cart
            ->setDiscount('0')
            ->setGiftWrappingId(null)
            ->setGiftMessage(null)
            ->setDeliveryDate(null)
            ->setDeliverySlotId(null)
            ->save($connection);
    }
}
