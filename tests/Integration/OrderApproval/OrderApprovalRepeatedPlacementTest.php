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

namespace Thelia\Tests\Integration\OrderApproval;

use Thelia\Core\HttpFoundation\Session\Session;
use Thelia\Domain\Checkout\CheckoutFacade;
use Thelia\Domain\Checkout\DTO\CheckoutDTO;
use Thelia\Domain\Checkout\Exception\CheckoutRefusedException;
use Thelia\Domain\Checkout\Exception\EmptyCartException;
use Thelia\Domain\Checkout\Exception\OrderApprovalRequestedException;
use Thelia\Model\Cart;
use Thelia\Model\CartQuery;
use Thelia\Model\Customer;
use Thelia\Model\OrderApprovalRequestQuery;

/**
 * The order button clicked twice by a buyer whose order goes to an approver: the first request
 * emptied the cart, and the second is told about the approval, not about an empty cart.
 */
final class OrderApprovalRepeatedPlacementTest extends OrderApprovalTestCase
{
    public function testTheShopAnswersTheSameApprovalRequest(): void
    {
        [$buyer] = $this->buyerAndApprover();
        $cart = $this->readyCart($buyer, '300');
        $session = static::getContainer()->get('request_stack')->getCurrentRequest()?->getSession();
        self::assertInstanceOf(Session::class, $session);
        $session->setCustomerUser($buyer);
        $session->setSessionCart($cart);

        self::assertSame($this->approvalRequestedInTheShop($cart), $this->approvalRequestedInTheShop($cart));
        self::assertSame(1, $this->requestsOf($buyer));
    }

    public function testTheApiAnswersTheSameApprovalRequest(): void
    {
        [$buyer] = $this->buyerAndApprover();
        $cart = $this->readyCart($buyer, '300');

        $first = $this->submit($cart, $buyer);
        $second = $this->submit($this->reread($cart), $buyer);

        self::assertSame($first->getId(), $second->getId());
        self::assertSame(1, $this->requestsOf($buyer));
    }

    public function testALaterEmptyCartIsRefusedAsEmpty(): void
    {
        [$buyer] = $this->buyerAndApprover();
        $cart = $this->readyCart($buyer, '300');
        $this->submit($cart, $buyer)->setCreatedAt(new \DateTime('-10 minutes'))->save($this->getPropelConnection());

        $this->expectException(CheckoutRefusedException::class);
        $this->checkout($this->reread($cart), $buyer);
    }

    public function testAnEmptyCartNeverSentToAnApproverIsRefusedAsEmpty(): void
    {
        [$buyer] = $this->buyerAndApprover();

        $this->expectException(EmptyCartException::class);
        $this->getService(CheckoutFacade::class)->pay(new CheckoutDTO($this->fixtures->cart($buyer)));
    }

    private function approvalRequestedInTheShop(Cart $cart): int
    {
        try {
            $this->getService(CheckoutFacade::class)->pay(new CheckoutDTO(
                $this->reread($cart),
                deliveryAddressId: $cart->getAddressDeliveryId(),
                invoiceAddressId: $cart->getAddressInvoiceId(),
            ));
        } catch (OrderApprovalRequestedException $requested) {
            return (int) $requested->request->getId();
        }

        self::fail('The payment did not stop on an approval.');
    }

    private function reread(Cart $cart): Cart
    {
        return CartQuery::create()->findPk($cart->getId()) ?? self::fail('The cart is gone.');
    }

    private function requestsOf(Customer $buyer): int
    {
        return OrderApprovalRequestQuery::create()->filterByCustomerId($buyer->getId())->count();
    }
}
