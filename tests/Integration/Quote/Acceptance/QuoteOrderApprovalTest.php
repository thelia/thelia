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
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Lock\LockFactory;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Thelia\Condition\ConditionCollection;
use Thelia\Condition\ConditionFactory;
use Thelia\Condition\Operators;
use Thelia\Core\Event\Order\OrderEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Core\HttpFoundation\Session\Session;
use Thelia\Core\Security\SecurityContext;
use Thelia\Domain\Checkout\CheckoutFacade;
use Thelia\Domain\Checkout\DTO\CheckoutDTO;
use Thelia\Domain\Checkout\Exception\OrderApprovalRequestedException;
use Thelia\Domain\Checkout\Service\ConsentAcceptanceStore;
use Thelia\Domain\Checkout\Service\ConsentProvider;
use Thelia\Domain\Company\Service\CompanyMembershipReader;
use Thelia\Domain\Order\Exception\OrderStatusRefusedByQuoteException;
use Thelia\Domain\OrderApproval\OrderApprovalActor;
use Thelia\Domain\OrderApproval\OrderApprovalStatus;
use Thelia\Domain\OrderApproval\Service\OrderApprovalDecider;
use Thelia\Domain\OrderApproval\Service\OrderApprovalHistory;
use Thelia\Domain\OrderApproval\Service\OrderApprovalLineInspector;
use Thelia\Domain\OrderApproval\Service\OrderApprovalLinks;
use Thelia\Domain\OrderApproval\Service\OrderApprovalPlacement;
use Thelia\Domain\OrderApproval\Service\OrderApprovalResumer;
use Thelia\Domain\Quote\Cart\QuoteCartSwitcher;
use Thelia\Domain\Quote\Enum\QuoteState;
use Thelia\Domain\Quote\Exception\QuoteAlreadyOrderedException;
use Thelia\Model\Cart;
use Thelia\Model\CartItemQuery;
use Thelia\Model\CompanyCustomerQuery;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Consent;
use Thelia\Model\Country;
use Thelia\Model\Customer;
use Thelia\Model\OrderApprovalRequest;
use Thelia\Model\OrderApprovalRequestCouponQuery;
use Thelia\Model\OrderQuery;
use Thelia\Model\OrderStatusQuery;
use Thelia\Model\Quote;

/**
 * A quote whose order an approver has to see first: it stays the order of the quote all the way,
 * through the request, the cart rebuilt from it and the payments that fail.
 */
final class QuoteOrderApprovalTest extends QuoteAcceptanceTestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function modesThatTakeAQuote(): iterable
    {
        yield 'next to the ordinary orders' => ['alongside'];
        yield 'instead of the ordinary orders' => ['only'];
    }

    #[DataProvider('modesThatTakeAQuote')]
    public function testTheApprovedOrderIsTheOrderOfTheQuote(string $quoteMode): void
    {
        ConfigQuery::write('quote_mode', $quoteMode);
        ConfigQuery::resetCache();
        [$quote, $buyer, $approver] = $this->quoteOverTheLimitOfItsBuyer();
        $request = $this->submit($this->quotes->accept($quote, $buyer, 2));
        self::assertSame('1620.000000', $request->getTotalAmount());

        $rebuilt = $this->approveAndResume($request, $approver, $buyer);
        self::assertSame(2, $rebuilt->getQuoteRevision(), 'the revision that was accepted, whatever the shop writes next');
        $order = $this->pay($rebuilt, $buyer);

        self::assertSame($quote->getId(), $order->getQuoteId());
        self::assertSame(1620.0, round($order->getTotalAmount(), 2), 'what was negotiated, and what the approver saw');
        self::assertSame(QuoteState::Ordered->value, $this->reread($quote)->getState());
        self::assertSame((int) $order->getId(), (int) $this->fresh($request)->getOrderId());
    }

    public function testTheLinesOfAQuoteAreNotReadAsAPriceChange(): void
    {
        [$quote, $buyer] = $this->quoteOverTheLimitOfItsBuyer();
        $request = $this->submit($this->quotes->accept($quote, $buyer, 2));

        foreach ($this->getService(OrderApprovalLineInspector::class)->linesOf($request) as $line) {
            self::assertSame([$line->frozenUnitPrice, '0.000000'], [$line->currentUnitPrice, $line->priceGap]);
        }
    }

    /**
     * Two payments sent at the very same moment may still leave two requests: the second one is made
     * here with the first one out of sight.
     */
    public function testAQuoteSentToTheApproverTwiceGivesOneOrder(): void
    {
        [$quote, $buyer, $approver] = $this->quoteOverTheLimitOfItsBuyer();
        $first = $this->submit($this->quotes->accept($quote, $buyer, 2));
        $this->setTheStatusOf($first, OrderApprovalStatus::Rejected);
        $second = $this->submit($this->quotes->accept($quote, $buyer, 2));
        $this->setTheStatusOf($first, OrderApprovalStatus::Pending);
        self::assertNotSame($first->getId(), $second->getId());
        $firstCart = $this->approveAndResume($first, $approver, $buyer);
        $secondCart = $this->approveAndResume($second, $approver, $buyer);
        $this->pay($firstCart, $buyer);

        try {
            $this->pay($secondCart, $buyer);
            self::fail('A quote gave two orders.');
        } catch (QuoteAlreadyOrderedException) {
        }

        self::assertSame(1, OrderQuery::create()->filterByQuoteId($quote->getId())->count());
        self::assertSame(0, OrderQuery::create()->filterByCartId($secondCart->getId())->count());
    }

    public function testThePaymentThatFailsIsTriedAgainWithoutAnotherApprovalNorAnotherQuote(): void
    {
        [$quote, $buyer, $approver] = $this->quoteOverTheLimitOfItsBuyer();
        $request = $this->submit($this->quotes->accept($quote, $buyer, 2));
        $rebuilt = $this->approveAndResume($request, $approver, $buyer);
        $failed = $this->pay($rebuilt, $buyer);
        $failed->setCancelled($this->getService(EventDispatcherInterface::class));
        self::assertSame(QuoteState::Accepted->value, $this->reread($quote)->getState());

        $order = $this->pay($rebuilt, $buyer);

        self::assertNotSame($failed->getId(), $order->getId());
        self::assertSame($quote->getId(), $order->getQuoteId());
        self::assertSame(QuoteState::Ordered->value, $this->reread($quote)->getState());
        self::assertSame((int) $order->getId(), (int) $this->fresh($request)->getOrderId());
    }

    public function testTheBuyerWaitsWithTheirOwnCartAndNotWithTheEmptyCartOfTheQuote(): void
    {
        [$quote, $buyer] = $this->quoteOverTheLimitOfItsBuyer();
        $own = $this->cartOf($buyer, [[$this->product('10', 'Something else'), 1.0, '10']]);
        $quoteCart = $this->quotes->accept($quote, $buyer, 2);
        $session = $this->session();
        $session->setCustomerUser($buyer);
        $session->setSessionCart($own);
        self::assertTrue($this->getService(QuoteCartSwitcher::class)->putInSession($quoteCart, $session));

        $this->submit($quoteCart);

        self::assertSame((int) $own->getId(), (int) $session->get(Session::SESSION_CART_ID_NAME), 'the cart set aside for the quote comes back');
        self::assertNull($this->reloaded($quoteCart)->getQuoteId(), 'the emptied cart is an ordinary cart, which takes lines again');
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function consents(): iterable
    {
        yield 'no consent asked' => [false];
        yield 'a mandatory consent, ticked once for the quote' => [true];
    }

    #[DataProvider('consents')]
    public function testTheOrderButtonClickedTwiceNeverOrdersTheCartThatWasSetAside(bool $asksForAConsent): void
    {
        [$quote, $buyer] = $this->quoteOverTheLimitOfItsBuyer();
        $session = $this->payTheQuoteFromTheCheckout($quote, $buyer, $asksForAConsent);

        $first = $this->clickOnOrder($session);
        $second = $this->clickOnOrder($session);

        self::assertSame($first, $second, 'the buyer is told to wait again');
        self::assertSame(0, OrderQuery::create()->filterByCustomerId($buyer->getId())->count());
    }

    public function testTheCartThatWasSetAsideIsOrderedOnceTheBuyerChangedIt(): void
    {
        [$quote, $buyer] = $this->quoteOverTheLimitOfItsBuyer();
        $session = $this->payTheQuoteFromTheCheckout($quote, $buyer);
        $this->clickOnOrder($session);
        $own = $this->cartOfTheSession($session);
        CartItemQuery::create()->findOneByCartId($own->getId())?->setQuantity(2)->save($this->getPropelConnection());

        self::assertNull($this->clickOnOrder($session));
        self::assertSame(1, OrderQuery::create()->filterByCartId($own->getId())->count());
    }

    /**
     * What was approved can no longer be paid: answered with the same request again, the buyer would go
     * round in circles between its link and the payment.
     */
    public function testAnApprovedQuoteWhoseCartNoLongerMatchesIsSentToTheApproverAgain(): void
    {
        [$quote, $buyer, $approver] = $this->quoteOverTheLimitOfItsBuyer();
        $first = $this->submit($this->quotes->accept($quote, $buyer, 2));
        $rebuilt = $this->approveAndResume($first, $approver, $buyer);
        $rebuilt->getCartAddressRelatedByAddressDeliveryId()?->setAddress1('The other gate')->save($this->getPropelConnection());

        $second = $this->submit($rebuilt);

        self::assertNotSame($first->getId(), $second->getId());
        self::assertStringContainsString('The other gate', (string) $second->getDeliveryAddress());
        $order = $this->pay($this->approveAndResume($second, $approver, $buyer), $buyer);
        self::assertSame($quote->getId(), $order->getQuoteId());
        self::assertSame(OrderApprovalStatus::Cancelled->value, $this->fresh($first)->getStatus());
    }

    public function testAnApprovedQuotePaidFromItsPageIsAnsweredWithItsRequest(): void
    {
        [$quote, $buyer, $approver] = $this->quoteOverTheLimitOfItsBuyer();
        $request = $this->submit($this->quotes->accept($quote, $buyer, 2));
        $this->getService(OrderApprovalDecider::class)->accept((int) $request->getId(), OrderApprovalActor::customer($approver));

        self::assertSame($request->getId(), $this->submit($this->quotes->accept($quote, $buyer, 2))->getId());
    }

    public function testTheBuyerFindsTheirOwnCartWhenTheRequestOfTheQuoteIsAlreadyOpen(): void
    {
        [$quote, $buyer] = $this->quoteOverTheLimitOfItsBuyer();
        $this->submit($this->quotes->accept($quote, $buyer, 2));
        $session = $this->payTheQuoteFromTheCheckout($quote, $buyer);
        $quoteCart = $this->cartOfTheSession($session);

        self::assertNotNull($this->clickOnOrder($session));

        self::assertNull($this->cartOfTheSession($session)->getQuoteId());
        self::assertNotSame($quoteCart->getId(), $this->cartOfTheSession($session)->getId());
        self::assertSame(0, CartItemQuery::create()->filterByCartId($quoteCart->getId())->count());
    }

    public function testARefusedQuoteMayBeSentToTheApproverAgain(): void
    {
        [$quote, $buyer] = $this->quoteOverTheLimitOfItsBuyer();
        $refused = $this->submit($this->quotes->accept($quote, $buyer, 2));
        $this->setTheStatusOf($refused, OrderApprovalStatus::Rejected);

        self::assertNotSame($refused->getId(), $this->submit($this->quotes->accept($quote, $buyer, 2))->getId());
    }

    public function testTheUnpaidOrderAnApprovalReplacedDoesNotComeBackNextToTheOneOfTheQuote(): void
    {
        $company = $this->company();
        $buyer = $this->buyerOf($company, 'buyer');
        $this->fixtures->address($buyer, Country::getDefaultCountry())->setIsDefault(1)->save($this->getPropelConnection());
        $quote = $this->quotedScenario($buyer)['quote'];
        $cart = $this->quotes->accept($quote, $buyer, 2);
        $replaced = $this->pay($cart, $buyer);
        CompanyCustomerQuery::create()->findOneByCustomerId($buyer->getId())?->setOrderLimit('100')->save($this->getPropelConnection());
        $this->getService(CompanyMembershipReader::class)->reset();
        // The cheque cannot be presented again: the unpaid order is replaced, by a request this time.
        $request = $this->submit($cart);
        $order = $this->pay($this->approveAndResume($request, $this->buyerOf($company, 'approver'), $buyer), $buyer);
        self::assertSame($quote->getId(), $order->getQuoteId());
        $replaced = OrderQuery::create()->findPk($replaced->getId()) ?? self::fail('The order is gone.');
        self::assertTrue($replaced->isCancelled());

        $this->expectException(OrderStatusRefusedByQuoteException::class);
        $this->getService(EventDispatcherInterface::class)->dispatch(
            (new OrderEvent($replaced))->setStatus((int) OrderStatusQuery::getNotPaidStatus()?->getId()),
            TheliaEvents::ORDER_UPDATE_STATUS,
        );
    }

    public function testThePromoCodeOfTheCartSetAsideIsNotFrozenWithTheQuote(): void
    {
        [$quote, $buyer] = $this->quoteOverTheLimitOfItsBuyer();
        $quoteCart = $this->quotes->accept($quote, $buyer, 2);
        $conditions = new ConditionCollection();
        $conditions[] = $this->getService(ConditionFactory::class)->build('thelia.condition.match_for_x_articles', ['quantity' => Operators::SUPERIOR_OR_EQUAL], ['quantity' => 1]);
        $coupon = $this->fixtures->coupon([
            'code' => 'ASIDE-'.uniqid(),
            'effects' => ['amount' => 7.0],
            'conditions' => $this->getService(ConditionFactory::class)->serializeConditionCollection($conditions),
        ]);
        $session = $this->session();
        $session->setCustomerUser($buyer);
        $session->setSessionCart($this->reloaded($quoteCart));
        $session->setConsumedCoupons([$coupon->getCode()]);

        $request = $this->submit($quoteCart);

        self::assertSame('30.000000', $request->getDiscount(), 'the discount of the quote');
        self::assertSame(0, OrderApprovalRequestCouponQuery::create()->filterByOrderApprovalRequestId($request->getId())->count());
        self::assertSame([$coupon->getCode()], array_values($session->getConsumedCoupons()), 'the buyer keeps the code they typed for their own cart');
    }

    private function setTheStatusOf(OrderApprovalRequest $request, OrderApprovalStatus $status): void
    {
        $this->fresh($request)->setStatus($status->value)->save($this->getPropelConnection());
    }

    /**
     * The buyer left their own cart ready to be paid, and is about to order the quote.
     */
    private function payTheQuoteFromTheCheckout(Quote $quote, Customer $buyer, bool $asksForAConsent = false): Session
    {
        $own = $this->withAddresses($this->cartOf($buyer, [[$this->product('10', 'Something else'), 1.0, '10']]));
        $own->setDeliveryModuleId($this->deliveryModuleId())->setPaymentModuleId($this->paymentModuleId())->setPostage('0')->save($this->getPropelConnection());
        $quoteCart = $this->quotes->accept($quote, $buyer, 2);
        $quoteCart->setPaymentModuleId($this->paymentModuleId())->save($this->getPropelConnection());
        $this->getService(SecurityContext::class)->setCustomerUser($buyer);
        $session = $this->session();
        $session->setCustomerUser($buyer);
        $session->setSessionCart($own);
        self::assertTrue($this->getService(QuoteCartSwitcher::class)->putInSession($quoteCart, $session));

        if ($asksForAConsent) {
            (new Consent())->setCode('quote-terms')->setMandatory(1)->setActive(1)->setTitle('Terms')->save($this->getPropelConnection());
            $this->getService(ConsentProvider::class)->forgetCache();
            $this->getService(ConsentAcceptanceStore::class)->replace(['quote-terms' => ['accepted' => true, 'title' => 'Terms', 'description' => '']]);
        }

        return $session;
    }

    /**
     * @return int|null the approval request the buyer is told to wait for, null when the order is placed
     */
    private function clickOnOrder(Session $session): ?int
    {
        $cart = $this->cartOfTheSession($session);

        try {
            $this->getService(CheckoutFacade::class)->pay(new CheckoutDTO($cart, deliveryAddressId: $cart->getAddressDeliveryId(), invoiceAddressId: $cart->getAddressInvoiceId()));
        } catch (OrderApprovalRequestedException $requested) {
            return (int) $requested->request->getId();
        }

        return null;
    }

    private function cartOfTheSession(Session $session): Cart
    {
        return $this->reloaded((new Cart())->setId((int) $session->get(Session::SESSION_CART_ID_NAME)));
    }

    /**
     * @return array{0: Quote, 1: Customer, 2: Customer}
     */
    private function quoteOverTheLimitOfItsBuyer(): array
    {
        $company = $this->company();
        $buyer = $this->buyerOf($company, 'buyer', null, '100');
        $this->fixtures->address($buyer, Country::getDefaultCountry())->setIsDefault(1)->save($this->getPropelConnection());

        return [$this->quotedScenario($buyer)['quote'], $buyer, $this->buyerOf($company, 'approver')];
    }

    private function submit(Cart $cart): OrderApprovalRequest
    {
        try {
            $this->pay($cart);
        } catch (OrderApprovalRequestedException $requested) {
            self::assertSame(0, CartItemQuery::create()->filterByCartId($cart->getId())->count());

            return $requested->request;
        }

        self::fail('The payment did not stop on an approval.');
    }

    private function approveAndResume(OrderApprovalRequest $request, Customer $approver, Customer $buyer): Cart
    {
        $this->getService(OrderApprovalDecider::class)->accept((int) $request->getId(), OrderApprovalActor::customer($approver));
        $links = $this->getService(OrderApprovalLinks::class);

        // Without a client address: the count of the links followed is not what is tested.
        return (new OrderApprovalResumer(
            $links,
            $this->getService(OrderApprovalLineInspector::class),
            $this->getService(OrderApprovalPlacement::class),
            $this->getService(OrderApprovalHistory::class),
            $this->getService(LockFactory::class),
            $this->getService(ClockInterface::class),
            new RequestStack(),
        ))->resume($links->resumeUrl($this->fresh($request)), $buyer);
    }

    private function fresh(OrderApprovalRequest $request): OrderApprovalRequest
    {
        $request->reload();

        return $request;
    }

    private function session(): Session
    {
        $session = $this->getService(RequestStack::class)->getMainRequest()?->getSession();
        self::assertInstanceOf(Session::class, $session);

        return $session;
    }
}
