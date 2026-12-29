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

namespace Thelia\Tests\Api\Front;

use Thelia\Api\Resource\Checkout;
use Thelia\Domain\Taxation\Enum\VatExemptionMode;
use Thelia\Model\Cart;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Country;
use Thelia\Model\GiftWrapping;
use Thelia\Model\TaxRuleCountry;
use Thelia\Test\ApiTestCase;

/**
 * Tests for the front cart and checkout API endpoints.
 *
 * The cart is session-based. Without prior cart creation via POST,
 * GET /api/front/cart returns 404 (no active cart). Delivery/payment
 * module endpoints depend on module-specific tables that may not be
 * seeded in the test DB.
 */
final class CartApiTest extends ApiTestCase
{
    protected function tearDown(): void
    {
        ConfigQuery::resetCache();
        Country::resetDefaultCountryCache();

        parent::tearDown();
    }

    public function testGetCartReturns404WithoutActiveCart(): void
    {
        $response = $this->jsonRequest('GET', '/api/front/cart');

        // No cart in session → 404 is the expected behavior.
        self::assertSame(404, $response->getStatusCode());
    }

    /**
     * Reading a cart estimates its postage, and the estimate used to be read
     * as an array although the estimator answers with an object, which made
     * every single cart read a 500.
     */
    public function testCustomerCanReadOwnCart(): void
    {
        $factory = $this->createFixtureFactory();
        $customer = $factory->customer($factory->customerTitle(), ['password' => 'password']);
        $cart = $factory->cart($customer);

        $token = $this->authenticateAsCustomer($customer);

        $response = $this->jsonRequest('GET', '/api/front/carts/'.$cart->getId(), token: $token);

        self::assertJsonResponseSuccessful($response);
        $data = json_decode($response->getContent(), true);
        self::assertSame($cart->getId(), $data['id']);
    }

    public function testTheTotalOfALineOnPromotionIsTheOneTheCartCharges(): void
    {
        $cart = $this->cartOfTwoItemsOnPromotion();

        $payload = $this->readAsItsCustomer($cart);
        $line = $payload['cartItems'][0];

        self::assertEqualsWithDelta(192.0, $payload['total'], 1e-9);
        self::assertEqualsWithDelta(240.0, $line['calculatedTotalTaxedPrice'], 1e-9, 'The price before the promotion has its own field.');
        self::assertEqualsWithDelta(192.0, $line['calculatedRealTotalTaxedPrice'], 1e-9);
    }

    public function testACartTellsTheAmountToPay(): void
    {
        $cart = $this->cartOfTwoItemsOnPromotion();
        $wrapping = (new GiftWrapping())->setCode('box')->setPrice('5.000000')->setActive(1)->setTaxRuleId($cart->getCartItems()->getFirst()->getProduct()->getTaxRuleId())->setLocale('en_US')->setTitle('Box');
        $wrapping->save($this->getPropelConnection());
        $cart->setDiscount('12')->setPostage('9')->setPostageTax('1.5')->setGiftWrappingId($wrapping->getId())->save($this->getPropelConnection());

        $payload = $this->readAsItsCustomer($cart);

        self::assertEqualsWithDelta(192.0, $payload['total'], 1e-9, 'The lines alone.');
        self::assertEqualsWithDelta(195.0, $payload['amountToPay'], 1e-9, 'The lines, less 12, plus 9 of postage and 6 of wrapping.');
    }

    /**
     * The example of the documentation adds up as the amounts of a cart do.
     */
    public function testThePublishedExampleOfACartAddsUp(): void
    {
        $example = (new \ReflectionClassConstant(Checkout::class, 'CART_EXAMPLE'))->getValue();

        self::assertSame($example['totalWithoutTax'] + $example['taxes'], $example['total']);
        self::assertSame($example['total'] - $example['discount'] + $example['postage'], $example['amountToPay']);
    }

    /**
     * `cart.address_delivery_id` and `cart.address_invoice_id` are foreign keys
     * on `cart_address`, so the two fields the cart exposes must answer the
     * cart's own copy of the address — the copy the order is built from.
     */
    public function testCartExposesTheAddressesItPointsAt(): void
    {
        $factory = $this->createFixtureFactory();
        $title = $factory->customerTitle();
        $customer = $factory->customer($title, ['password' => 'password']);
        $country = $factory->country();
        $address = $factory->address($customer, $country, $title);

        $deliveryAddress = $factory->cartAddress($address, $country, $title, ['city' => 'Bordeaux']);
        $invoiceAddress = $factory->cartAddress($address, $country, $title, ['city' => 'Toulouse']);

        $cart = $factory->cart($customer);
        $cart
            ->setAddressDeliveryId($deliveryAddress->getId())
            ->setAddressInvoiceId($invoiceAddress->getId())
            ->save($this->getPropelConnection());

        $token = $this->authenticateAsCustomer($customer);

        $response = $this->jsonRequest('GET', '/api/front/carts/'.$cart->getId(), token: $token);

        self::assertJsonResponseSuccessful($response);
        $data = json_decode($response->getContent(), true);

        self::assertIsArray($data['addressDelivery'], 'The delivery address must carry data, not null.');
        self::assertSame($deliveryAddress->getId(), $data['addressDelivery']['id']);
        self::assertSame('Bordeaux', $data['addressDelivery']['city']);

        self::assertIsArray($data['addressInvoice'], 'The invoice address must carry data, not null.');
        self::assertSame($invoiceAddress->getId(), $data['addressInvoice']['id']);
        self::assertSame('Toulouse', $data['addressInvoice']['city']);

        // The copy keeps a link to the account address it was made from.
        self::assertSame($address->getId(), $data['addressDelivery']['address']['id']);
    }

    /**
     * An address typed in at checkout has no row in `address`, so resolving the
     * cart's address through the account would answer null in exactly the case
     * that matters most.
     */
    public function testCartExposesAnAddressTypedAtCheckout(): void
    {
        $factory = $this->createFixtureFactory();
        $title = $factory->customerTitle();
        $customer = $factory->customer($title, ['password' => 'password']);

        $typedAddress = $factory->cartAddress(null, $factory->country(), $title, ['city' => 'Lille']);

        $cart = $factory->cart($customer);
        $cart
            ->setAddressDeliveryId($typedAddress->getId())
            ->save($this->getPropelConnection());

        $token = $this->authenticateAsCustomer($customer);

        $response = $this->jsonRequest('GET', '/api/front/carts/'.$cart->getId(), token: $token);

        self::assertJsonResponseSuccessful($response);
        $data = json_decode($response->getContent(), true);

        self::assertIsArray($data['addressDelivery']);
        self::assertSame('Lille', $data['addressDelivery']['city']);

        // Null values are dropped from the payload, so the account address the
        // copy was never made from is simply absent.
        self::assertArrayNotHasKey(
            'address',
            $data['addressDelivery'],
            'An address typed at checkout has no account address.',
        );
        self::assertArrayNotHasKey('addressInvoice', $data);
    }

    public function testCartExposesItsVatExemptionState(): void
    {
        ConfigQuery::write(VatExemptionMode::CONFIG_KEY, VatExemptionMode::VERIFIED_VAT_NUMBER->value);
        ConfigQuery::write('store_vat_exempt', '0');

        $factory = $this->createFixtureFactory();
        $shopCountry = $factory->country(['isocode' => 'FR', 'isoalpha2' => 'FR', 'isoalpha3' => 'FRX', 'shopCountry' => true]);
        ConfigQuery::write('store_country', (string) $shopCountry->getId());

        $title = $factory->customerTitle();
        $customer = $factory->customer($title, ['password' => 'password']);
        $buyerCountry = $factory->country(['isocode' => 'BE', 'isoalpha2' => 'BE', 'isoalpha3' => 'BEX']);

        $invoiceAddress = $factory->cartAddress(null, $buyerCountry, $title);
        $invoiceAddress
            ->setVatNumber('BE0123456789')
            ->setVatVerifiedAt(new \DateTime('-10 days'))
            ->setVatVerifiedName('Acme SPRL')
            ->save($this->getPropelConnection());

        $cart = $factory->cart($customer);
        $cart->setAddressInvoiceId($invoiceAddress->getId())->save($this->getPropelConnection());

        $token = $this->authenticateAsCustomer($customer);

        $response = $this->jsonRequest('GET', '/api/front/carts/'.$cart->getId(), token: $token);

        self::assertJsonResponseSuccessful($response);
        $data = json_decode($response->getContent(), true);

        self::assertTrue($data['isVatExempted']);
        self::assertSame('Acme SPRL', $data['addressInvoice']['vatVerifiedName']);
    }

    public function testCreateCartViaPost(): void
    {
        $response = $this->jsonRequest('POST', '/api/front/carts', []);

        // Cart creation should succeed (201) or return validation error.
        $statusCode = $response->getStatusCode();
        self::assertContains($statusCode, [200, 201, 400, 422]);
    }

    public function testPaymentModulesCollectionReturns200(): void
    {
        $response = $this->jsonRequest('GET', '/api/front/payment/modules');

        self::assertJsonResponseSuccessful($response);
        $data = json_decode($response->getContent(), true);
        self::assertArrayHasKey('hydra:member', $data);
    }

    public function testCartItemsCollectionReturns200(): void
    {
        $response = $this->jsonRequest('GET', '/api/front/cart_items');

        self::assertJsonResponseSuccessful($response);
        $data = json_decode($response->getContent(), true);
        self::assertArrayHasKey('hydra:member', $data);
    }

    public function testCouponsCollectionIsNotExposedToAnAuthenticatedCustomer(): void
    {
        $response = $this->jsonRequest('GET', '/api/front/coupons', token: $this->authenticateAsCustomer());

        self::assertSame(404, $response->getStatusCode());
    }

    private function cartOfTwoItemsOnPromotion(): Cart
    {
        $factory = $this->createFixtureFactory();
        $taxRule = $factory->taxRule(['isDefault' => false]);
        $tax = $factory->tax(['requirements' => ['percent' => '20.000000'], 'title' => 'VAT 20']);
        (new TaxRuleCountry())->setTaxRuleId($taxRule->getId())->setCountryId(Country::getDefaultCountry()->getId())->setTaxId($tax->getId())->setPosition(1)->save($this->getPropelConnection());
        $product = $factory->product($factory->category(), $taxRule, $factory->currency(), ['basePrice' => 100, 'baseQuantity' => 100]);
        $cart = $factory->cart($factory->customer($factory->customerTitle(), ['password' => 'password']));
        $factory->cartItem($cart, $product, overrides: ['quantity' => 2.0, 'price' => '100.000000', 'promoPrice' => '80.000000', 'promo' => 1]);

        return $cart;
    }

    /**
     * @return array<string, mixed>
     */
    private function readAsItsCustomer(Cart $cart): array
    {
        $response = $this->jsonRequest('GET', '/api/front/carts/'.$cart->getId(), token: $this->authenticateAsCustomer($cart->getCustomer()));
        self::assertJsonResponseSuccessful($response);

        return json_decode((string) $response->getContent(), true, flags: \JSON_THROW_ON_ERROR);
    }
}
