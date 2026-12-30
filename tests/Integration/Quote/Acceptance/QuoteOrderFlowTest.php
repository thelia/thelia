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

namespace Thelia\Tests\Integration\Quote\Acceptance;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Thelia\Core\Event\Cart\CartCheckoutEvent;
use Thelia\Core\Event\Order\OrderEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Core\Security\SecurityContext;
use Thelia\Domain\Catalog\Stock\OutOfStockPolicy;
use Thelia\Domain\Catalog\Stock\StockReservationService;
use Thelia\Domain\Catalog\Stock\StockSettings;
use Thelia\Domain\Checkout\DTO\CheckoutPlacementRequest;
use Thelia\Domain\Checkout\Enum\CheckoutViolationCode;
use Thelia\Domain\Checkout\Exception\CheckoutRefusedException;
use Thelia\Domain\Checkout\Exception\OrderApprovalRequestedException;
use Thelia\Domain\Checkout\Service\CheckoutPlacementService;
use Thelia\Domain\Company\CompanyRoleCode;
use Thelia\Domain\Company\Service\CompanyMembershipReader;
use Thelia\Domain\OrderApproval\OrderApprovalActor;
use Thelia\Domain\OrderApproval\OrderApprovalStatus;
use Thelia\Domain\OrderApproval\Service\OrderApprovalDecider;
use Thelia\Domain\Quote\Acceptance\QuotePlacement;
use Thelia\Domain\Quote\DTO\QuoteDraftInput;
use Thelia\Domain\Quote\DTO\QuoteDraftLine;
use Thelia\Domain\Quote\DTO\QuoteRequestInput;
use Thelia\Domain\Quote\Enum\QuoteState;
use Thelia\Domain\Quote\Event\QuoteOrderedEvent;
use Thelia\Domain\Quote\Exception\QuoteAlreadyOrderedException;
use Thelia\Domain\Quote\Exception\QuoteCartChangedException;
use Thelia\Domain\Quote\Exception\QuoteLinesUnavailableException;
use Thelia\Domain\Quote\Exception\QuoteTransitionRefusedException;
use Thelia\Domain\Quote\Exception\UnknownQuoteException;
use Thelia\Domain\Taxation\Enum\VatExemptionMode;
use Thelia\Model\Address;
use Thelia\Model\AddressQuery;
use Thelia\Model\Cart;
use Thelia\Model\CartItemQuery;
use Thelia\Model\Company;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Country;
use Thelia\Model\CountryQuery;
use Thelia\Model\Customer;
use Thelia\Model\Map\CartItemTableMap;
use Thelia\Model\Map\OrderTableMap;
use Thelia\Model\Map\ProductSaleElementsTableMap;
use Thelia\Model\OrderApprovalRequest;
use Thelia\Model\OrderApprovalRequestItemQuery;
use Thelia\Model\OrderApprovalRequestQuery;
use Thelia\Model\OrderProductQuery;
use Thelia\Model\OrderProductTaxQuery;
use Thelia\Model\OrderQuery;
use Thelia\Model\OrderStatusQuery;
use Thelia\Model\Product;
use Thelia\Model\ProductQuery;
use Thelia\Model\Quote;
use Thelia\Model\TaxRule;
use Thelia\Model\TaxRuleCountry;
use Thelia\Tests\Support\Stock\TestCallerTransaction;

/**
 * Where the accepted quote becomes an order: the checkout orders the cart of the quote like any
 * cart, the order keeps what was negotiated, and the quote follows the order.
 */
final class QuoteOrderFlowTest extends QuoteAcceptanceTestCase
{
    public function testTheOrderCarriesWhatWasNegotiatedAndNotTheCatalog(): void
    {
        $scenario = $this->quotedScenario();
        $quote = $scenario['quote'];
        $cart = $this->quotes->accept($quote, $scenario['buyer'], 2);

        $order = $this->pay($cart);

        self::assertSame($quote->getId(), $order->getQuoteId());
        self::assertSame($cart->getId(), $order->getCartId());
        self::assertSame(30.0, (float) $order->getDiscount());
        self::assertSame(18.0, (float) $order->getPostage(), 'the postage of the quote with its taxes: 15 and 3');
        self::assertSame(3.0, (float) $order->getPostageTax());
        self::assertSame(1620.0, round($order->getTotalAmount(), 2), '(1360 + 15) x 1.2 - 30');

        $lines = [...OrderProductQuery::create()->filterByOrderId($order->getId())->orderById()->find()];
        self::assertCount(3, $lines);
        self::assertSame([90.0, 45.0, 20.0], array_map(static fn ($line): float => round((float) $line->getPrice(), 6), $lines), 'the negotiated prices, not 100, 50 and 20 of the catalog');
        self::assertSame([12.0, 4.0, 5.0], array_map(static fn ($line): float => (float) $line->getQuantity(), $lines));

        $taxes = array_map(
            static fn ($line): float => array_sum(array_map(
                static fn ($tax): float => (float) $tax->getAmount(),
                [...OrderProductTaxQuery::create()->filterByOrderProductId($line->getId())->find()],
            )),
            $lines,
        );
        self::assertSame([18.0, 9.0, 4.0], array_map(static fn (float $tax): float => round($tax, 6), $taxes), '20 % of the negotiated price');
    }

    #[TestWith([ConfigQuery::ROUNDING_MODE_SUM_OF_ROUNDINGS])]
    #[TestWith([ConfigQuery::ROUNDING_MODE_ROUNDING_OF_SUMS])]
    public function testTheOrderChargesTheTotalOfTheQuoteAtAPriceOfMoreThanTwoDecimals(int $roundingMode): void
    {
        ConfigQuery::write('order_rounding_mode', (string) $roundingMode);
        $buyer = $this->buyerWithAnAddress();
        $quote = $this->quotes->createForCustomer($buyer, null);
        $this->quotes->saveAndSend($quote, null, new QuoteDraftInput([
            new QuoteDraftLine(null, $this->saleElementId($this->product('100', 'Screw')), 28.0, '90.272284'),
            new QuoteDraftLine(null, $this->saleElementId($this->product('10', 'Washer')), 37.0, '3.3333'),
        ], '13.87', '9.76', $this->deliveryModuleId()));
        $totals = $this->quotes->totals($this->revisionOf($quote, 1));

        $order = $this->pay($this->quotes->accept($quote, $buyer, 1));

        self::assertEqualsWithDelta((float) $totals->totalTaxed, $order->getTotalAmount(), 0.0001);
        self::assertEqualsWithDelta((float) $totals->totalUntaxed, $order->getTotalAmountWithoutTaxesWithShipping(), 0.005);
    }

    public function testABuyerExemptedFromVatPaysTheUntaxedTotalOfTheQuoteItsDiscountIncluded(): void
    {
        [$quote, $buyer] = $this->discountedQuoteInvoicedInBelgium(isVatNumberVerified: true);
        self::assertSame('900.000000', $this->quotes->totals($this->revisionOf($quote, 2))->totalUntaxed);

        $order = $this->pay($this->quotes->accept($quote, $buyer, 2), $buyer);

        self::assertSame('100.000000', $order->getDiscount(), 'The 120 of the quote hold 20 of VAT.');
        self::assertSame(900.0, round((float) $order->getTotalAmount(), 2));
    }

    public function testABuyerExemptedSinceTheyAcceptedPaysTheUntaxedTotalToo(): void
    {
        [$quote, $buyer, $invoiceAddress] = $this->discountedQuoteInvoicedInBelgium(isVatNumberVerified: false);
        $cart = $this->quotes->accept($quote, $buyer, 2);
        self::assertSame('120.000000', $this->reloaded($cart)->getDiscount());
        $cart->getCartAddressRelatedByAddressInvoiceId()?->copyFrom($invoiceAddress->setVatVerifiedAt(new \DateTime('-1 day')))->save($this->getPropelConnection());

        try {
            $this->pay($cart, $buyer);
            self::fail('The discount with taxes was taken off an untaxed total.');
        } catch (QuoteCartChangedException) {
        }

        $acceptedAgain = $this->quotes->accept($quote, $buyer, 2);

        self::assertSame($cart->getId(), $acceptedAgain->getId());
        self::assertSame(900.0, round((float) $this->pay($acceptedAgain, $buyer)->getTotalAmount(), 2));
    }

    public function testTheDiscountFollowsTheInvoiceAddressChosenInTheCheckout(): void
    {
        [$quote, $buyer, $invoiceAddress] = $this->discountedQuoteInvoicedInBelgium(isVatNumberVerified: false);
        $cart = $this->reloaded($this->quotes->accept($quote, $buyer, 2));
        $exempted = $this->fixtures->address($buyer, CountryQuery::create()->findOneByIsoalpha2('BE'));
        $exempted->setCompany('Acme')->setVatNumber('BE0123456789')->setVatVerifiedAt(new \DateTime('-1 day'))->save($this->getPropelConnection());
        $this->getService(SecurityContext::class)->setCustomerUser($buyer);
        $dispatcher = $this->getService(EventDispatcherInterface::class);

        $dispatcher->dispatch((new CartCheckoutEvent($cart))->setInvoiceAddressId((int) $exempted->getId()), TheliaEvents::CART_SET_INVOICE_ADDRESS);
        self::assertSame('100.000000', $this->reloaded($cart)->getDiscount());

        $dispatcher->dispatch((new CartCheckoutEvent($cart))->setInvoiceAddressId((int) $invoiceAddress->getId()), TheliaEvents::CART_SET_INVOICE_ADDRESS);
        self::assertSame('120.000000', $this->reloaded($cart)->getDiscount());

        $dispatcher->dispatch((new CartCheckoutEvent($cart))->setInvoiceAddressId((int) $exempted->getId()), TheliaEvents::CART_SET_INVOICE_ADDRESS);
        self::assertSame(900.0, round((float) $this->pay($cart, $buyer)->getTotalAmount(), 2));
    }

    public function testTheBillingAddressOfAnExemptedCompanyLeavesTheUntaxedTotalOfTheQuote(): void
    {
        $company = $this->company();
        $buyer = $this->buyerOf($company);
        [$quote] = $this->discountedQuoteInvoicedInBelgium(isVatNumberVerified: false, buyer: $buyer);
        $cart = $this->quotes->accept($quote, $buyer, 2);
        self::assertSame('120.000000', $this->reloaded($cart)->getDiscount());
        $company->setVatNumber('BE0123456789')->save($this->getPropelConnection());
        AddressQuery::create()->findPk($company->getBillingAddressId())
            ?->setCountryId((int) CountryQuery::create()->findOneByIsoalpha2('BE')?->getId())
            ->setCompany((string) $company->getName())
            ->setVatNumber('BE0123456789')
            ->setVatVerifiedAt(new \DateTime('-1 day'))
            ->save($this->getPropelConnection());

        $order = $this->pay($cart, $buyer);

        self::assertSame(100.0, (float) $order->getDiscount());
        self::assertSame(900.0, round((float) $order->getTotalAmount(), 2));
    }

    public function testADiscountOverTwoRatesLeavesTheOrderTheUntaxedTotalOfTheQuote(): void
    {
        $buyer = $this->buyerWithAnAddress();
        $quote = $this->quotes->createForCustomer($buyer, null);
        $lines = [];

        foreach ([['20.000000', 10.0, '100'], ['5.500000', 1.0, '10']] as [$rate, $quantity, $price]) {
            $product = $this->fixtures->product($this->fixtures->category(), $this->taxRuleAt($rate), $this->fixtures->currency(), ['basePrice' => (float) $price, 'baseQuantity' => 100]);
            $lines[] = new QuoteDraftLine(null, $this->saleElementId($product), $quantity, $price);
        }

        $this->quotes->saveAndSend($quote, null, new QuoteDraftInput($lines, '100', '0', $this->deliveryModuleId()));
        $totals = $this->quotes->totals($this->revisionOf($quote, 1));

        $order = $this->pay($this->quotes->accept($quote, $buyer, 1));

        self::assertSame(1110.55, round((float) $totals->totalTaxed, 2));
        self::assertSame(1110.55, round((float) $order->getTotalAmountWithTaxesWithShipping(), 2));
        self::assertSame(926.57, round((float) $totals->totalUntaxed, 2));
        self::assertSame(926.57, round((float) $order->getTotalAmountWithoutTaxesWithShipping(), 2));
    }

    public function testTheQuoteIsOrderedWithItsOrderAndTheShopIsToldOnceTheOrderIsCommitted(): void
    {
        $scenario = $this->quotedScenario();
        $quote = $scenario['quote'];
        $cart = $this->quotes->accept($quote, $scenario['buyer'], 2);
        self::assertSame(QuoteState::Accepted->value, $this->reread($quote)->getState(), 'accepted is not ordered');

        $this->pay($cart);

        self::assertSame(QuoteState::Ordered->value, $this->reread($quote)->getState());
        $heard = $this->eventsOf(TheliaEvents::QUOTE_ORDERED);
        self::assertCount(1, $heard);
        self::assertInstanceOf(QuoteOrderedEvent::class, $heard[0]);
        self::assertSame(2, $heard[0]->getRevisionNumber());
        self::assertSame($quote->getId(), $heard[0]->getQuote()->getId());
        self::assertSame(self::TEST_TRANSACTION_LEVELS, $this->quoteEvents[TheliaEvents::QUOTE_ORDERED][0]['transactionLevel']);
    }

    public function testAColleagueWhoLeftTheCompanyNoLongerOrdersAtThePricesOfItsQuote(): void
    {
        $company = $this->company();
        $buyer = $this->buyerOf($company);
        $colleague = $this->buyerOf($company, 'company_admin');
        $this->buyerOf($company, 'company_admin');
        $quote = $this->quotedScenario($buyer)['quote'];
        $cart = $this->withAddresses($this->quotes->accept($quote, $colleague, 2));
        $this->facade->detach($colleague);

        try {
            $this->pay($cart, $colleague);
            self::fail('An account that left the company ordered its quote.');
        } catch (UnknownQuoteException) {
        }

        self::assertSame(QuoteState::Accepted->value, $this->reread($quote)->getState(), 'the company still has its quote');
        self::assertSame(0, OrderQuery::create()->filterByCartId($cart->getId())->count());
    }

    public function testAnOrderSentToAnApproverLeavesTheQuoteAcceptedAndTellsNothing(): void
    {
        $company = $this->company();
        $buyer = $this->buyerOf($company, 'buyer', null, '100');
        $this->fixtures->address($buyer, Country::getDefaultCountry())->setIsDefault(1)->save($this->getPropelConnection());
        $scenario = $this->quotedScenario($buyer);
        $cart = $this->quotes->accept($scenario['quote'], $buyer, 2);

        try {
            $this->pay($cart);
            self::fail('An order over the limit of the buyer was placed without an approval.');
        } catch (OrderApprovalRequestedException) {
        }

        // The order rows of the stopped attempt are not undone here: the rollback of a transaction
        // nested in the one of the test only marks it. What is read is the quote, which is written last.
        self::assertSame(QuoteState::Accepted->value, $this->reread($scenario['quote'])->getState());
        self::assertSame([], $this->eventsOf(TheliaEvents::QUOTE_ORDERED));
    }

    public function testAQuoteAlreadyInTheHandsOfAnApproverIsNotSentToThemASecondTime(): void
    {
        [$quote, $buyer] = $this->quoteOverTheLimitOfItsBuyer();
        $first = $this->theRequestThePaymentStopsOn($this->quotes->accept($quote, $buyer, 2));

        $second = $this->theRequestThePaymentStopsOn($this->quotes->accept($quote, $buyer, 2));

        self::assertSame($first->getId(), $second->getId());
        self::assertSame(1, OrderApprovalRequestQuery::create()->filterByQuoteId($quote->getId())->count());
    }

    #[TestWith(['waiting'])]
    #[TestWith(['approved'])]
    public function testTheOtherRequestsOfAQuoteAreClosedWhenItIsOrdered(string $request): void
    {
        [$quote, $buyer, $company] = $this->quoteOverTheLimitOfItsBuyer();
        $open = $this->theRequestThePaymentStopsOn($this->quotes->accept($quote, $buyer, 2));

        if ('approved' === $request) {
            $approver = $this->buyerOf($company, CompanyRoleCode::APPROVER);
            $this->getService(OrderApprovalDecider::class)->accept((int) $open->getId(), OrderApprovalActor::customer($approver));
        }

        // Raised since: the buyer no longer needs anyone to order the quote.
        $this->facade->changeLimits($buyer, null, null, null);
        $this->getService(CompanyMembershipReader::class)->reset();
        $order = $this->pay($this->quotes->accept($quote, $buyer, 2), $buyer);

        self::assertSame($quote->getId(), $order->getQuoteId());
        $open->reload();
        self::assertSame(OrderApprovalStatus::Cancelled->value, $open->getStatus());
    }

    /**
     * @return array{Quote, Customer, Company}
     */
    private function quoteOverTheLimitOfItsBuyer(): array
    {
        $company = $this->company();
        $buyer = $this->buyerOf($company, 'buyer', null, '100');
        $this->fixtures->address($buyer, Country::getDefaultCountry())->setIsDefault(1)->save($this->getPropelConnection());

        return [$this->quotedScenario($buyer)['quote'], $buyer, $company];
    }

    private function theRequestThePaymentStopsOn(Cart $cart): OrderApprovalRequest
    {
        try {
            $this->pay($cart);
        } catch (OrderApprovalRequestedException $stopped) {
            return $stopped->request;
        }

        self::fail('An order over the limit of the buyer was placed without an approval.');
    }

    public function testAnOrderThatIsCancelledGivesTheQuoteBackAndThePaymentIsTriedAgain(): void
    {
        $scenario = $this->quotedScenario();
        $quote = $scenario['quote'];
        $cart = $this->quotes->accept($quote, $scenario['buyer'], 2);
        $order = $this->pay($cart);

        $order->setCancelled($this->getService(\Symfony\Contracts\EventDispatcher\EventDispatcherInterface::class));

        self::assertSame(QuoteState::Accepted->value, $this->reread($quote)->getState(), 'nothing stands any more for the quote');

        $again = $this->pay($cart);

        self::assertNotSame($order->getId(), $again->getId());
        self::assertSame($quote->getId(), $again->getQuoteId());
        self::assertSame(QuoteState::Ordered->value, $this->reread($quote)->getState());
        self::assertCount(2, $this->eventsOf(TheliaEvents::QUOTE_ORDERED));
        self::assertSame(1, OrderQuery::create()->filterByQuoteId($quote->getId())->count(), 'the cancelled order let the quote go');
    }

    public function testTheBuyerWhoseOrderWasCancelledAcceptsAgainAndGetsTheSameCart(): void
    {
        $scenario = $this->quotedScenario();
        $quote = $scenario['quote'];
        $cart = $this->quotes->accept($quote, $scenario['buyer'], 2);
        $this->pay($cart)->setCancelled($this->getService(\Symfony\Contracts\EventDispatcher\EventDispatcherInterface::class));

        $again = $this->quotes->accept($quote, $scenario['buyer'], 2);

        self::assertSame($cart->getId(), $again->getId(), 'a cancelled order is no order: the cart is still the one to pay');
        self::assertCount(1, $this->eventsOf(TheliaEvents::QUOTE_ACCEPTED), 'the buyer was told once');
    }

    public function testTheCancelledOrderLetsGoOfTheQuoteWhenTheNextOneIsBegun(): void
    {
        $scenario = $this->quotedScenario();
        $quote = $scenario['quote'];
        $cart = $this->quotes->accept($quote, $scenario['buyer'], 2);
        $order = $this->pay($cart);
        $order->setCancelled($this->getService(\Symfony\Contracts\EventDispatcher\EventDispatcherInterface::class));
        self::assertSame($quote->getId(), OrderQuery::create()->findPk($order->getId())?->getQuoteId(), 'still named on the cancelled order');

        $beingOrdered = $this->getService(QuotePlacement::class)->begin($this->reloaded($cart), $this->getPropelConnection());

        self::assertSame($quote->getId(), $beingOrdered?->quoteId);
        self::assertSame(2, $beingOrdered?->revisionNumber);
        OrderTableMap::clearInstancePool();
        self::assertNull(OrderQuery::create()->findPk($order->getId())?->getQuoteId());
    }

    public function testAnOrderThatComesBackToLifeTakesTheQuoteAgain(): void
    {
        $scenario = $this->quotedScenario();
        $quote = $scenario['quote'];
        $order = $this->pay($this->quotes->accept($quote, $scenario['buyer'], 2));
        $dispatcher = $this->getService(\Symfony\Contracts\EventDispatcher\EventDispatcherInterface::class);
        $order->setCancelled($dispatcher);
        self::assertSame(QuoteState::Accepted->value, $this->reread($quote)->getState());

        $notPaid = OrderStatusQuery::getNotPaidStatus();
        $dispatcher->dispatch((new OrderEvent($order))->setStatus((int) $notPaid?->getId())->forceStatusTransition(), TheliaEvents::ORDER_UPDATE_STATUS);

        self::assertSame(QuoteState::Ordered->value, $this->reread($quote)->getState());
    }

    public function testAnOrderOfAnotherStatusChangeLeavesTheQuoteAlone(): void
    {
        $scenario = $this->quotedScenario();
        $quote = $scenario['quote'];
        $order = $this->pay($this->quotes->accept($quote, $scenario['buyer'], 2));
        $dispatcher = $this->getService(\Symfony\Contracts\EventDispatcher\EventDispatcherInterface::class);
        $paid = OrderStatusQuery::create()->findOneByCode('paid');

        $dispatcher->dispatch((new OrderEvent($order))->setStatus((int) $paid?->getId()), TheliaEvents::ORDER_UPDATE_STATUS);

        self::assertSame(QuoteState::Ordered->value, $this->reread($quote)->getState());
    }

    public function testAQuoteGivesOneOrderWhateverTheCartThatIsPaid(): void
    {
        $company = $this->company();
        $buyer = $this->buyerOf($company);
        $colleague = $this->buyerOf($company, 'company_admin');
        $scenario = $this->quotedScenario($buyer);
        $quote = $scenario['quote'];
        $firstCart = $this->withAddresses($this->quotes->accept($quote, $buyer, 2));
        $secondCart = $this->withAddresses($this->quotes->accept($quote, $colleague, 2));
        self::assertNotSame($firstCart->getId(), $secondCart->getId(), 'each of them holds a cart of the quote');

        $order = $this->pay($firstCart, $buyer);

        try {
            $this->pay($secondCart, $colleague);
            self::fail('A quote gave two orders.');
        } catch (QuoteAlreadyOrderedException $refusal) {
            self::assertSame('quote_already_ordered', $refusal->reason());
        }

        self::assertSame(1, OrderQuery::create()->filterByQuoteId($quote->getId())->count());
        self::assertSame(0, OrderQuery::create()->filterByCartId($secondCart->getId())->count());
        self::assertSame($order->getId(), OrderQuery::create()->filterByQuoteId($quote->getId())->findOne()?->getId());
        self::assertCount(1, $this->eventsOf(TheliaEvents::QUOTE_ORDERED));
    }

    public function testTheCheckoutAnswersASecondOrderOfTheQuoteLikeItAnswersEveryRefusal(): void
    {
        $company = $this->company();
        $buyer = $this->buyerOf($company);
        $colleague = $this->buyerOf($company, 'company_admin');
        $scenario = $this->quotedScenario($buyer);
        $quote = $scenario['quote'];
        $firstCart = $this->withAddresses($this->quotes->accept($quote, $buyer, 2));
        $secondCart = $this->withAddresses($this->quotes->accept($quote, $colleague, 2));
        $this->pay($firstCart, $buyer);
        $secondCart->setPaymentModuleId($this->paymentModuleId())->save($this->getPropelConnection());

        try {
            $this->getService(CheckoutPlacementService::class)->place(new CheckoutPlacementRequest(
                $this->reloaded($secondCart),
                $colleague,
                $this->theCurrencyOf($quote),
                $this->fixtures->lang(),
            ));
            self::fail('A quote gave two orders.');
        } catch (CheckoutRefusedException $refusal) {
            self::assertSame([CheckoutViolationCode::QuoteAlreadyOrdered->value], array_map(static fn ($violation): string => $violation->code, $refusal->violations));
            self::assertSame('An order was already placed for this quote.', $refusal->violations[0]->message);
        }

        self::assertSame(1, OrderQuery::create()->filterByQuoteId($quote->getId())->count());
    }

    public function testAnOrderedQuoteCannotBeAcceptedAgain(): void
    {
        $scenario = $this->quotedScenario();
        $quote = $scenario['quote'];
        $this->pay($this->quotes->accept($quote, $scenario['buyer'], 2));

        $this->expectException(QuoteTransitionRefusedException::class);

        $this->quotes->accept($quote, $scenario['buyer'], 2);
    }

    public function testAProductDeletedAfterTheAcceptanceRefusesTheOrderAndTheQuoteStaysAccepted(): void
    {
        $scenario = $this->quotedScenario();
        $quote = $scenario['quote'];
        $cart = $this->quotes->accept($quote, $scenario['buyer'], 2);
        $this->getPropelConnection()->exec('DELETE FROM `product` WHERE `id` = '.(int) $scenario['c']->getId());
        self::assertSame(2, CartItemQuery::create()->filterByCartId($cart->getId())->count(), 'the line went with the product, and the cart still looks sound');

        try {
            $this->pay($cart);
            self::fail('The cart of a quote was ordered without one of the lines that were accepted.');
        } catch (QuoteLinesUnavailableException $refusal) {
            self::assertSame('quote_lines_unavailable', $refusal->reason());
            self::assertSame([['reference' => $scenario['c']->getRef(), 'title' => 'Product C']], $refusal->lines());
        }

        self::assertSame(QuoteState::Accepted->value, $this->reread($quote)->getState());
        self::assertSame(0, OrderQuery::create()->filterByCartId($cart->getId())->count());
        self::assertSame([], $this->eventsOf(TheliaEvents::QUOTE_ORDERED));
    }

    public function testAQuoteTheStockCannotServeIsNotAcceptedUntilItCan(): void
    {
        $scenario = $this->quotedScenario();
        $quote = $scenario['quote'];
        $this->setTheStockOf($scenario['c'], 0, OutOfStockPolicy::Refuse);

        try {
            $this->quotes->accept($quote, $scenario['buyer'], 2);
            self::fail('A quote that cannot be ordered was accepted.');
        } catch (QuoteLinesUnavailableException $refusal) {
            self::assertSame('quote_stock_shortage', $refusal->reason());
            self::assertSame([['reference' => $scenario['c']->getRef(), 'title' => 'Product C']], $refusal->lines());
        }

        self::assertSame(QuoteState::Quoted->value, $this->reread($quote)->getState(), 'The buyer may still ask for something else.');

        $this->setTheStockOf($scenario['c'], 100, OutOfStockPolicy::Refuse);
        $this->quotes->accept($quote, $scenario['buyer'], 2);

        self::assertSame(QuoteState::Accepted->value, $this->reread($quote)->getState());
    }

    public function testAQuoteOfAProductSoldOutOfStockIsAccepted(): void
    {
        $scenario = $this->quotedScenario();
        $this->setTheStockOf($scenario['c'], 0, OutOfStockPolicy::Unlimited);

        $this->quotes->accept($scenario['quote'], $scenario['buyer'], 2);

        self::assertSame(QuoteState::Accepted->value, $this->reread($scenario['quote'])->getState());
    }

    #[TestWith(['not accepted yet'])]
    #[TestWith(['accepted already'])]
    public function testTheStockTheBuyerHoldsInTheirOwnCartDoesNotKeepThemFromTheirQuote(string $moment): void
    {
        $this->theShopHoldsStock();
        $scenario = $this->quotedScenario();
        $quote = $scenario['quote'];
        $this->setTheStockOf($scenario['c'], 8, OutOfStockPolicy::Refuse);

        if ('accepted already' === $moment) {
            $this->quotes->accept($quote, $scenario['buyer'], 2);
        }

        $own = $this->cartOf($scenario['buyer'], [[$scenario['c'], 6.0, '20']]);
        $this->getService(StockReservationService::class)->holdForCheckout($own);
        self::assertNotNull(CartItemQuery::create()->filterByCartId($own->getId())->findOne()?->getReservedUntil());

        $cart = $this->quotes->accept($quote, $scenario['buyer'], 2);
        $this->getService(StockReservationService::class)->holdForCheckout($this->reloaded($cart));
        $order = $this->pay($cart);

        self::assertSame($quote->getId(), $order->getQuoteId());
        CartItemTableMap::clearInstancePool();
        self::assertNull(CartItemQuery::create()->filterByCartId($own->getId())->findOne()?->getReservedUntil(), 'The cart set aside holds nothing of what the quote takes.');
    }

    /**
     * The buyer opens their quote a second time while its cart is at the payment step.
     */
    public function testTheCartThatPaysTheQuoteKeepsItsHoldWhenTheBuyerComesBackToTheQuote(): void
    {
        $this->theShopHoldsStock();
        $scenario = $this->quotedScenario();
        $this->setTheStockOf($scenario['c'], 8, OutOfStockPolicy::Refuse);
        $cart = $this->quotes->accept($scenario['quote'], $scenario['buyer'], 2);
        $this->getService(StockReservationService::class)->holdForCheckout($this->reloaded($cart));

        $again = $this->quotes->accept($scenario['quote'], $scenario['buyer'], 2);

        self::assertSame($cart->getId(), $again->getId());
        self::assertTrue($this->isHeld($cart, $scenario['c']));
    }

    public function testTheQuoteReleasesNothingButItsOwnArticles(): void
    {
        $this->theShopHoldsStock();
        $scenario = $this->quotedScenario();
        $this->setTheStockOf($scenario['c'], 20, OutOfStockPolicy::Refuse);
        $elsewhere = $this->product('10', 'Not in the quote');
        $this->setTheStockOf($elsewhere, 1, OutOfStockPolicy::Refuse);
        $own = $this->cartOf($scenario['buyer'], [[$scenario['c'], 1.0, '20'], [$elsewhere, 1.0, '10']]);
        $this->getService(StockReservationService::class)->holdForCheckout($own);

        $this->quotes->accept($scenario['quote'], $scenario['buyer'], 2);

        self::assertFalse($this->isHeld($own, $scenario['c']));
        self::assertTrue($this->isHeld($own, $elsewhere));
    }

    public function testTheCartOfAnApprovedOrderKeepsItsHoldWhenItsBuyerTakesAQuote(): void
    {
        $this->theShopHoldsStock();
        [$quote, $buyer, $company] = $this->quoteOverTheLimitOfItsBuyer();
        $request = $this->theRequestThePaymentStopsOn($this->quotes->accept($quote, $buyer, 2));
        $line = OrderApprovalRequestItemQuery::create()->filterByOrderApprovalRequestId($request->getId())->findOne();
        $product = ProductQuery::create()->findPk($line?->getProductId()) ?? self::fail('The request has no line.');
        $this->setTheStockOf($product, 100, OutOfStockPolicy::Refuse);
        $approved = $this->cartOf($buyer, [[$product, 1.0, '20']]);
        $approved->setOrderApprovalRequestId($request->getId())->save($this->getPropelConnection());
        $this->getService(StockReservationService::class)->holdForCheckout($approved);

        $this->quotes->accept($quote, $buyer, 2);

        self::assertTrue($this->isHeld($approved, $product));
    }

    private function isHeld(Cart $cart, Product $product): bool
    {
        CartItemTableMap::clearInstancePool();

        return null !== CartItemQuery::create()->filterByCartId($cart->getId())->filterByProductId($product->getId())->findOne()?->getReservedUntil();
    }

    public function testTheStockAnotherBuyerHoldsStillRefusesTheQuote(): void
    {
        $this->theShopHoldsStock();
        $scenario = $this->quotedScenario();
        $this->setTheStockOf($scenario['c'], 8, OutOfStockPolicy::Refuse);
        $other = $this->cartOf($this->customer(), [[$scenario['c'], 6.0, '20']]);
        $this->getService(StockReservationService::class)->holdForCheckout($other);

        try {
            $this->quotes->accept($scenario['quote'], $scenario['buyer'], 2);
            self::fail('The stock another buyer holds was taken.');
        } catch (QuoteLinesUnavailableException $refusal) {
            self::assertSame('quote_stock_shortage', $refusal->reason());
        }

        CartItemTableMap::clearInstancePool();
        self::assertNotNull(CartItemQuery::create()->filterByCartId($other->getId())->findOne()?->getReservedUntil());
    }

    public function testTheCheckoutAnswersAQuoteThatCannotBeOrderedAnyMoreLikeItAnswersEveryRefusal(): void
    {
        $scenario = $this->quotedScenario();
        $quote = $scenario['quote'];
        $cart = $this->quotes->accept($quote, $scenario['buyer'], 2);
        $cart->setPaymentModuleId($this->paymentModuleId())->save($this->getPropelConnection());
        $this->getPropelConnection()->exec('DELETE FROM `product` WHERE `id` = '.(int) $scenario['c']->getId());

        try {
            $this->getService(CheckoutPlacementService::class)->place(new CheckoutPlacementRequest(
                $this->reloaded($cart),
                $scenario['buyer'],
                $this->theCurrencyOf($quote),
                $this->fixtures->lang(),
            ));
            self::fail('The cart of a quote was ordered without one of the lines that were accepted.');
        } catch (CheckoutRefusedException $refusal) {
            self::assertSame([CheckoutViolationCode::QuoteNoLongerOrderable->value], array_map(static fn ($violation): string => $violation->code, $refusal->violations));
            self::assertSame('Some lines of this quote are no longer sold, so it cannot be accepted.', $refusal->violations[0]->message);
        }

        self::assertSame(0, OrderQuery::create()->filterByCartId($cart->getId())->count());
        self::assertSame(QuoteState::Accepted->value, $this->reread($quote)->getState());
    }

    public function testALineOfTheRevisionThatNamesNothingToSellAnyMoreRefusesTheOrder(): void
    {
        $scenario = $this->quotedScenario();
        $quote = $scenario['quote'];
        $cart = $this->quotes->accept($quote, $scenario['buyer'], 2);
        $line = $this->lineOf($this->revisionOf($quote, 2), $scenario['a']->getRef());
        $this->getPropelConnection()->exec('UPDATE `quote_item` SET `product_sale_elements_id` = NULL WHERE `id` = '.(int) $line->getId());

        try {
            $this->pay($cart);
            self::fail('The cart of a quote was ordered with a line that sells nothing.');
        } catch (QuoteLinesUnavailableException $refusal) {
            self::assertSame([['reference' => $scenario['a']->getRef(), 'title' => 'Product A']], $refusal->lines());
        }

        self::assertSame(QuoteState::Accepted->value, $this->reread($quote)->getState());
        self::assertSame(0, OrderQuery::create()->filterByCartId($cart->getId())->count());
    }

    /**
     * @return iterable<string, array{string}> what is done to the cart of the quote, the id of which takes the place of %d
     */
    public static function changesToTheCartOfAQuote(): iterable
    {
        yield 'a quantity' => ['UPDATE `cart_item` SET `quantity` = 1 WHERE `cart_id` = %d'];
        yield 'a price' => ['UPDATE `cart_item` SET `price` = 1 WHERE `cart_id` = %d'];
        yield 'the discount' => ['UPDATE `cart` SET `discount` = 0 WHERE `id` = %d'];
        yield 'a line removed' => ['DELETE FROM `cart_item` WHERE `cart_id` = %d ORDER BY `id` LIMIT 1'];
        yield 'a line that the quote does not hold' => ['UPDATE `cart_item` SET `quote_item_id` = NULL WHERE `cart_id` = %d ORDER BY `id` LIMIT 1'];
    }

    #[DataProvider('changesToTheCartOfAQuote')]
    public function testACartThatIsNoLongerWhatWasAcceptedIsNotOrdered(string $change): void
    {
        $scenario = $this->quotedScenario();
        $quote = $scenario['quote'];
        $cart = $this->quotes->accept($quote, $scenario['buyer'], 2);
        $this->getPropelConnection()->exec(\sprintf($change, $cart->getId()));

        try {
            $this->pay($cart);
            self::fail('A cart that is not the accepted revision was ordered.');
        } catch (QuoteCartChangedException $refusal) {
            self::assertSame('quote_cart_changed', $refusal->reason());
        }

        self::assertSame(QuoteState::Accepted->value, $this->reread($quote)->getState());
        self::assertSame(0, OrderQuery::create()->filterByCartId($cart->getId())->count());
        self::assertSame([], $this->eventsOf(TheliaEvents::QUOTE_ORDERED));
    }

    public function testACartWhoseQuoteIsNotAcceptedIsNotOrdered(): void
    {
        $scenario = $this->quotedScenario();
        $quote = $scenario['quote'];
        $cart = $this->quotes->accept($quote, $scenario['buyer'], 2);
        $quote->setState(QuoteState::Quoted->value)->save($this->getPropelConnection());

        try {
            $this->pay($cart);
            self::fail('A cart of a quote that is not accepted was ordered.');
        } catch (QuoteTransitionRefusedException $refusal) {
            self::assertSame(QuoteState::Ordered, $refusal->to());
        }

        self::assertSame(0, OrderQuery::create()->filterByCartId($cart->getId())->count());
    }

    public function testAnOrdinaryCartIsOrderedAsItAlwaysWasAndNamesNoQuote(): void
    {
        $buyer = $this->buyerWithAnAddress();
        $cart = $this->cartOf($buyer, [[$this->product('10', 'Plain'), 1.0, '10']]);
        $cart
            ->setDeliveryModuleId($this->deliveryModuleId())
            ->setAddressDeliveryId($this->cartAddressOf($buyer))
            ->setAddressInvoiceId($this->cartAddressOf($buyer))
            ->setPostage('0')->setPostageTax('0')
            ->save($this->getPropelConnection());

        $order = $this->pay($cart, $buyer);

        self::assertNull($order->getQuoteId());
        self::assertSame([], $this->eventsOf(TheliaEvents::QUOTE_ORDERED));
    }

    public function testTheKeyOfTheDatabaseThatHoldsAQuoteToOneOrderIsAnsweredAsTheQuoteAnswersIt(): void
    {
        $scenario = $this->quotedScenario();
        $quoteId = (int) $scenario['quote']->getId();
        $first = $this->fixtures->order($scenario['buyer'])->setQuoteId($quoteId);
        $first->save($this->getPropelConnection());
        $second = $this->fixtures->order($scenario['buyer'])->setQuoteId($quoteId);
        OrderTableMap::clearInstancePool();

        try {
            $second->save($this->getPropelConnection());
            self::fail('The database let a quote give two orders.');
        } catch (\Throwable $failure) {
            $refusal = $this->getService(QuotePlacement::class)->refusalOf($failure);
        }

        self::assertInstanceOf(QuoteAlreadyOrderedException::class, $refusal);
        self::assertSame('quote_already_ordered', $refusal->reason());
        self::assertNotNull($refusal->getPrevious());
    }

    public function testACartThatAlreadyHasALiveOrderIsNotGivenBackToBePaidAgain(): void
    {
        $scenario = $this->quotedScenario();
        $quote = $scenario['quote'];
        $cart = $this->quotes->accept($quote, $scenario['buyer'], 2);
        $this->fixtures->order($scenario['buyer'])->setCartId($cart->getId())->save($this->getPropelConnection());

        $again = $this->quotes->accept($quote, $scenario['buyer'], 2);

        self::assertNotSame($cart->getId(), $again->getId());
    }

    public function testTheDatabaseHoldsWhenTheStateOfTheQuoteDoesNotSayItIsOrdered(): void
    {
        $scenario = $this->quotedScenario();
        $quote = $scenario['quote'];
        $cart = $this->quotes->accept($quote, $scenario['buyer'], 2);
        // An order that names the quote while the quote still stands accepted: what the lock and the state exist to prevent.
        $this->fixtures->order($scenario['buyer'])->setQuoteId($quote->getId())->save($this->getPropelConnection());
        self::assertSame(QuoteState::Accepted->value, $this->reread($quote)->getState());

        try {
            $this->pay($cart);
            self::fail('A quote gave two orders.');
        } catch (QuoteAlreadyOrderedException $refusal) {
            self::assertSame('quote_already_ordered', $refusal->reason());
            self::assertNotNull($refusal->getPrevious(), 'the refusal carries the error of the database');
        }

        self::assertSame(1, OrderQuery::create()->filterByQuoteId($quote->getId())->count());
    }

    private function cartAddressOf(Customer $buyer): int
    {
        return (int) $this->fixtures->cartAddress($buyer->getDefaultAddress())->getId();
    }

    /**
     * 10 at 100 with 20 % of VAT, 120 off with taxes, sent in France and invoiced to a Belgian company.
     *
     * @return array{Quote, Customer, Address}
     */
    private function discountedQuoteInvoicedInBelgium(bool $isVatNumberVerified, ?Customer $buyer = null): array
    {
        ConfigQuery::write(VatExemptionMode::CONFIG_KEY, VatExemptionMode::VERIFIED_VAT_NUMBER->value);
        ConfigQuery::write('store_vat_exempt', '0');
        ConfigQuery::write('store_country', (string) Country::getDefaultCountry()->getId());
        ConfigQuery::resetCache();

        $buyer ??= $this->customer();
        $invoiceAddress = $this->fixtures->address($buyer, CountryQuery::create()->findOneByIsoalpha2('BE'));
        $invoiceAddress
            ->setCompany('Acme')
            ->setVatNumber('BE0123456789')
            ->setVatVerifiedAt($isVatNumberVerified ? new \DateTime('-1 day') : null)
            ->save($this->getPropelConnection());
        $deliveryAddress = $this->fixtures->address($buyer, Country::getDefaultCountry());

        $quote = $this->quotes->requestFromCart(
            $this->cartOf($buyer, [[$this->product('100', 'Product A'), 10.0, '100']]),
            $buyer,
            new QuoteRequestInput(invoiceAddressId: (int) $invoiceAddress->getId(), deliveryAddressId: (int) $deliveryAddress->getId()),
        );
        $this->quotes->saveDraft($quote, null, $this->draftFrom($this->revisionOf($quote, 1), discount: '120', deliveryModuleId: $this->deliveryModuleId()));
        $this->quotes->send($quote, null);

        return [$quote, $buyer, $invoiceAddress];
    }

    private function taxRuleAt(string $percent): TaxRule
    {
        $rule = $this->fixtures->taxRule(['isDefault' => false]);
        $tax = $this->fixtures->tax(['requirements' => ['percent' => $percent]]);
        (new TaxRuleCountry())->setTaxRuleId($rule->getId())->setCountryId(Country::getDefaultCountry()->getId())->setTaxId($tax->getId())->setPosition(1)->save($this->getPropelConnection());

        return $rule;
    }

    private function theShopHoldsStock(): void
    {
        ConfigQuery::write('check-available-stock', '1');
        ConfigQuery::write('allow_negative_stock', '0');
        ConfigQuery::write(StockSettings::RESERVATION_ENABLED, '1');
        ConfigQuery::write(StockSettings::RESERVATION_SCOPE, 'checkout');
        // The transaction this test wraps itself in is not one of a caller: a hold runs in it.
        $this->getService(TestCallerTransaction::class)->ignoreTheLevelsOpenOn($this->getPropelConnection());
    }

    protected function tearDown(): void
    {
        $this->getService(TestCallerTransaction::class)->reset();
        ConfigQuery::resetCache();

        parent::tearDown();
    }

    private function setTheStockOf(Product $product, int $quantity, OutOfStockPolicy $policy): void
    {
        $this->getPropelConnection()->exec(\sprintf(
            'UPDATE `product_sale_elements` SET `quantity` = %d, `out_of_stock_policy` = %d WHERE `product_id` = %d',
            $quantity,
            $policy->value,
            $product->getId(),
        ));
        ProductSaleElementsTableMap::clearInstancePool();
    }
}
