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

use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Thelia\Core\Event\Order\OrderPaymentEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Core\HttpFoundation\Session\Session;
use Thelia\Core\Security\SecurityContext;
use Thelia\Domain\Checkout\CheckoutFacade;
use Thelia\Domain\Checkout\DTO\CheckoutDTO;
use Thelia\Domain\Quote\Cart\QuoteCartSwitcher;
use Thelia\Model\Cart;
use Thelia\Model\Customer;
use Thelia\Model\OrderQuery;
use Thelia\Model\OrderStatusQuery;

/**
 * The order button clicked twice on a quote paid on the spot: once it is paid, the session goes back to
 * the cart the buyer had set aside, which the second request must not order.
 */
final class QuoteRepeatedPlacementTest extends QuoteAcceptanceTestCase
{
    use ClockSensitiveTrait;

    private Customer $buyer;

    private Cart $own;

    private \Closure $payOnTheSpot;

    private ?string $paymentPage = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->payOnTheSpot = function (OrderPaymentEvent $event): void {
            $event->getOrder()->setStatusId((int) OrderStatusQuery::getPaidStatus()?->getId())->save($this->getPropelConnection());

            if (null !== $this->paymentPage) {
                $event->setResponse(new RedirectResponse($this->paymentPage));
            }

            $event->stopPropagation();
        };
        $this->events()->addListener(TheliaEvents::MODULE_PAY, $this->payOnTheSpot, 1024);

        $this->buyer = $this->buyerWithAnAddress();
        $quote = $this->quotedScenario($this->buyer)['quote'];
        $this->own = $this->withAddresses($this->cartOf($this->buyer, [[$this->product('37', 'Own'), 1.0, '37']]));
        $this->own
            ->setDeliveryModuleId($this->deliveryModuleId())
            ->setPaymentModuleId($this->paymentModuleId())
            ->setPostage('99')
            ->setPostageTax('0')
            ->save($this->getPropelConnection());
        $quoteCart = $this->quotes->accept($quote, $this->buyer, 2);
        $quoteCart->setPaymentModuleId($this->paymentModuleId())->save($this->getPropelConnection());

        $this->session()->setCustomerUser($this->buyer);
        $this->getService(SecurityContext::class)->setCustomerUser($this->buyer);
        $this->session()->setSessionCart($this->own);
        self::assertTrue($this->getService(QuoteCartSwitcher::class)->putInSession($quoteCart, $this->session()));
    }

    protected function tearDown(): void
    {
        $this->events()->removeListener(TheliaEvents::MODULE_PAY, $this->payOnTheSpot);
        $this->session()->setSessionCart(null);
        $this->session()->setCustomerUser(null);

        parent::tearDown();
    }

    public function testTheSecondRequestIsAnsweredAsTheFirstAndOrdersNothing(): void
    {
        $this->paymentPage = 'https://psp.example.com/done';

        $first = $this->payTheCartOfTheSession();
        $second = $this->payTheCartOfTheSession();

        self::assertSame($this->own->getId(), $this->session()->get(Session::SESSION_CART_ID_NAME), 'The cart set aside is back.');
        self::assertInstanceOf(RedirectResponse::class, $first);
        self::assertInstanceOf(RedirectResponse::class, $second);
        self::assertSame($first->getTargetUrl(), $second->getTargetUrl());
        self::assertSame(1, $this->ordersOfTheBuyer());
    }

    public function testTheCartSetAsideIsOrderedByABuyerWhoComesBackToIt(): void
    {
        $this->payTheCartOfTheSession();
        self::mockTime('+10 seconds');

        $this->payTheCartOfTheSession();

        self::assertSame(2, $this->ordersOfTheBuyer());
        self::assertSame(1, OrderQuery::create()->filterByCartId($this->own->getId())->count());
    }

    private function payTheCartOfTheSession(): ?Response
    {
        return $this->getService(CheckoutFacade::class)->pay(new CheckoutDTO($this->session()->getSessionCart($this->events())));
    }

    private function ordersOfTheBuyer(): int
    {
        return OrderQuery::create()->filterByCustomerId($this->buyer->getId())->count();
    }

    private function events(): EventDispatcherInterface
    {
        return $this->getService(EventDispatcherInterface::class);
    }

    private function session(): Session
    {
        $session = $this->getService(RequestStack::class)->getMainRequest()?->getSession();
        self::assertInstanceOf(Session::class, $session);

        return $session;
    }
}
