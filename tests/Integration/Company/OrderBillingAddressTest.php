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

namespace Thelia\Tests\Integration\Company;

use PHPUnit\Framework\Attributes\DataProvider;
use Thelia\Domain\Cart\Service\CartAddressService;
use Thelia\Domain\Company\Checkout\Exception\CompanyWithoutBillingAddressException;
use Thelia\Domain\Company\CompanyRoleCode;
use Thelia\Domain\Order\OrderFacade;
use Thelia\Model\Address;
use Thelia\Model\Cart;
use Thelia\Model\CartQuery;
use Thelia\Model\Company;
use Thelia\Model\CompanyQuery;
use Thelia\Model\Customer;
use Thelia\Model\Map\CartTableMap;
use Thelia\Model\Order;
use Thelia\Model\OrderAddress;
use Thelia\Model\OrderAddressQuery;
use Thelia\Model\OrderStatus;

/**
 * The buyer of a company that has a billing address is invoiced there when the order is placed,
 * whatever the cart held: a cart prepared before the buyer joined the company, or before the
 * company chose or changed its billing address, is invoiced like any other.
 */
final class OrderBillingAddressTest extends OrderCompanyTestCase
{
    public function testACartPreparedBeforeTheBuyerJoinedIsInvoicedToTheCompany(): void
    {
        $company = $this->company();
        $headquarters = $this->billingAddressOf($company, 'Lyon');
        $buyer = $this->customer();
        $cart = $this->cartOf($buyer, '100');

        $this->facade->attach($company, $buyer, CompanyRoleCode::BUYER, null, null, null);
        $order = $this->placeFromTheCartAddresses($cart, $buyer);

        $invoice = $this->invoiceOf($order);
        self::assertSame($headquarters->getAddress1(), $invoice->getAddress1());
        self::assertSame('Lyon', $invoice->getCity());
        self::assertSame($company->getId(), $order->getCompanyId());
    }

    public function testACartInvoicedToTheFormerBillingAddressIsInvoicedToTheNewOne(): void
    {
        $company = $this->company();
        $former = $this->billingAddressOf($company, 'Nantes');
        $buyer = $this->buyerOf($company);
        $cart = $this->cartOf($buyer, '100');
        $cart->setAddressInvoiceId((int) $this->fixtures->cartAddress($former, null, null, ['city' => 'Nantes'])->getId())->save($this->getPropelConnection());

        $current = $this->billingAddressOf($company, 'Lille');
        $order = $this->placeFromTheCartAddresses($cart, $buyer);

        self::assertSame('Lille', $this->invoiceOf($order)->getCity());
        self::assertSame($current->getAddress1(), $this->invoiceOf($order)->getAddress1());
    }

    public function testTheDeliveryAddressStaysTheOneOfTheCart(): void
    {
        $company = $this->company();
        $this->billingAddressOf($company, 'Lyon');
        $buyer = $this->buyerOf($company);
        $cart = $this->cartOf($buyer, '100');
        $deliveryStreet = $cart->getCartAddressRelatedByAddressDeliveryId()?->getAddress1();

        $order = $this->placeFromTheCartAddresses($cart, $buyer);

        $placed = OrderAddressQuery::create()->findPk($order->getDeliveryOrderAddressId());
        self::assertSame($deliveryStreet, $placed?->getAddress1());
        self::assertNotSame('Lyon', $placed?->getCity());
    }

    public function testAnInvoiceAddressThatIsTheDeliveryAddressOfTheCartIsNotRewrittenUnderTheDelivery(): void
    {
        $company = $this->company();
        $this->billingAddressOf($company, 'Lyon');
        $buyer = $this->buyerOf($company);
        $cart = $this->cartOf($buyer, '100');
        $deliveryStreet = $cart->getCartAddressRelatedByAddressDeliveryId()?->getAddress1();
        $cart->setAddressInvoiceId($cart->getAddressDeliveryId())->save($this->getPropelConnection());

        $order = $this->placeFromTheCartAddresses($cart, $buyer);

        self::assertSame('Lyon', $this->invoiceOf($order)->getCity());
        self::assertSame($deliveryStreet, OrderAddressQuery::create()->findPk($order->getDeliveryOrderAddressId())?->getAddress1(), 'The delivery is still where the buyer asked.');
    }

    public function testACustomerWithoutCompanyKeepsTheInvoiceOfTheCart(): void
    {
        $alone = $this->customer();
        $cart = $this->cartOf($alone, '100');
        $keptStreet = $cart->getCartAddressRelatedByAddressInvoiceId()?->getAddress1();

        $order = $this->placeFromTheCartAddresses($cart, $alone);

        self::assertSame($keptStreet, $this->invoiceOf($order)->getAddress1());
        self::assertNull($order->getCompanyId());
    }

    public function testTheBuyerOfACompanyWithoutBillingAddressCannotOrderWhereTheOrderIsWritten(): void
    {
        $member = $this->buyerOf($this->company(withBillingAddress: false));

        $this->expectException(CompanyWithoutBillingAddressException::class);

        $this->placeFromTheCartAddresses($this->cartOf($member, '100'), $member);
    }

    #[DataProvider('waysOutOfTheCompany')]
    public function testTheOpenCartOfABuyerWhoLeavesIsNoLongerInvoicedToTheCompany(bool $companyDeleted): void
    {
        $company = $this->company();
        $this->buyerOf($company, CompanyRoleCode::ADMINISTRATOR);
        $headquarters = $this->billingAddressOf($company, 'Lyon');
        $leaving = $this->buyerOf($company);
        $invoicedToTheCompany = $this->cartInvoicedAt($leaving, $headquarters);
        $invoicedAtHome = $this->cartInvoicedAt($leaving, $this->addressOf($leaving, null, 'Home'));

        if ($companyDeleted) {
            $this->facade->delete($company);
        } else {
            $this->facade->detach($leaving);
        }

        self::assertNull($this->storedInvoiceAddressId($invoicedToTheCompany), 'The buyer is asked for an address of their own.');
        self::assertNotNull($this->storedInvoiceAddressId($invoicedAtHome));
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function waysOutOfTheCompany(): iterable
    {
        yield 'the buyer is detached' => [false];
        yield 'the company is deleted' => [true];
    }

    public function testTheCartsOfTheOthersAndTheOnesAlreadyPaidKeepTheAddressOfTheCompany(): void
    {
        $company = $this->company();
        $this->buyerOf($company, CompanyRoleCode::ADMINISTRATOR);
        $headquarters = $this->billingAddressOf($company, 'Lyon');
        $leaving = $this->buyerOf($company);
        $ordered = $this->cartInvoicedAt($leaving, $headquarters);
        $this->moveTo($this->placeFromTheCartAddresses($ordered, $leaving), OrderStatus::CODE_PAID);
        $ofAColleague = $this->cartInvoicedAt($this->buyerOf($company), $headquarters);

        $this->facade->detach($leaving);

        self::assertNotNull($this->storedInvoiceAddressId($ordered));
        self::assertNotNull($this->storedInvoiceAddressId($ofAColleague));
    }

    #[DataProvider('ordersThatLeaveTheCartToBeOrderedAgain')]
    public function testACartThatCanBeOrderedAgainIsNoLongerInvoicedToTheCompany(string $statusCode): void
    {
        $company = $this->company();
        $this->buyerOf($company, CompanyRoleCode::ADMINISTRATOR);
        $headquarters = $this->billingAddressOf($company, 'Lyon');
        $leaving = $this->buyerOf($company);
        $cart = $this->cartInvoicedAt($leaving, $headquarters);
        $this->moveTo($this->placeFromTheCartAddresses($cart, $leaving), $statusCode);

        $this->facade->detach($leaving);

        self::assertNull($this->storedInvoiceAddressId($cart));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function ordersThatLeaveTheCartToBeOrderedAgain(): iterable
    {
        yield 'its order was cancelled' => [OrderStatus::CODE_CANCELED];
        yield 'its order was never paid' => [OrderStatus::CODE_NOT_PAID];
    }

    private function cartInvoicedAt(Customer $customer, Address $address): Cart
    {
        $cart = $this->cartOf($customer, '100');
        $cart->setAddressInvoiceId($this->getService(CartAddressService::class)->getOrCreateCartAddressFromAddress($address)->getId())->save($this->getPropelConnection());

        return $cart;
    }

    private function storedInvoiceAddressId(Cart $cart): ?int
    {
        CartTableMap::clearInstancePool();

        return CartQuery::create()->findPk($cart->getId())?->getAddressInvoiceId();
    }

    private function billingAddressOf(Company $company, string $city): Address
    {
        $administrator = $this->customer();
        $address = $this->addressOf($administrator, $company, 'Headquarters '.$city);
        $address->setAddress1('1 Corporate Way '.$city)->setCity($city)->setZipcode('69001')->save($this->getPropelConnection());
        CompanyQuery::create()->filterById($company->getId())->update(['BillingAddressId' => $address->getId()]);

        return $address;
    }

    private function placeFromTheCartAddresses(Cart $cart, Customer $customer, bool $atTheKeyboard = true): Order
    {
        return $this->getService(OrderFacade::class)->createOrder(
            $this->dispatcher,
            $this->sessionOrder(),
            $cart->getCurrency() ?? $this->fixtures->currency(),
            $this->lang(),
            $cart,
            $customer,
            useOrderDefinedAddresses: false,
            recordConsentAnswers: $atTheKeyboard,
        );
    }

    private function invoiceOf(Order $order): OrderAddress
    {
        return OrderAddressQuery::create()->findPk($order->getInvoiceOrderAddressId()) ?? throw new \LogicException('The order has an invoice address.');
    }
}
