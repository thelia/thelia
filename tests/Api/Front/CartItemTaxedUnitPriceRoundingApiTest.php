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

use Thelia\Model\ConfigQuery;
use Thelia\Model\Country;
use Thelia\Model\TaxRuleCountry;
use Thelia\Test\ApiTestCase;

/**
 * 0.6375 taxed at 20% is 0.7649999… as a float: a cart line publishes its taxed unit price to the
 * cent its line total is charged on, not a figure a theme prints 0.76.
 */
final class CartItemTaxedUnitPriceRoundingApiTest extends ApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // The figures of this class are the ones of the historical rounding, not of a new shop.
        ConfigQuery::write('order_rounding_mode', (string) ConfigQuery::ROUNDING_MODE_SUM_OF_ROUNDINGS);
    }

    public function testTheTaxedUnitPriceOfACartLineIsPublishedToTheCent(): void
    {
        $factory = $this->createFixtureFactory();
        $connection = $this->getPropelConnection();

        $taxRule = $factory->taxRule(['isDefault' => false]);
        $tax = $factory->tax(['requirements' => ['percent' => '20.000000'], 'title' => 'VAT 20']);
        (new TaxRuleCountry())
            ->setTaxRuleId($taxRule->getId())
            ->setCountryId(Country::getDefaultCountry()->getId())
            ->setTaxId($tax->getId())
            ->setPosition(1)
            ->save($connection);

        $customer = $factory->customer($factory->customerTitle(), ['password' => 'password']);
        $product = $factory->product($factory->category(), $taxRule, $factory->currency(), ['basePrice' => 0.6375, 'baseQuantity' => 100]);
        $cart = $factory->cart($customer);
        $factory->cartItem($cart, $product, overrides: ['quantity' => 2.0, 'price' => '0.637500', 'promoPrice' => '0.637500']);

        $response = $this->jsonRequest('GET', '/api/front/carts/'.$cart->getId(), token: $this->authenticateAsCustomer($customer));
        self::assertJsonResponseSuccessful($response);

        $line = json_decode((string) $response->getContent(), true, flags: \JSON_THROW_ON_ERROR)['cartItems'][0];

        self::assertSame(0.77, $line['calculatedRealTaxedPrice']);
        self::assertEqualsWithDelta(1.54, $line['calculatedRealTotalTaxedPrice'], 1e-9, 'The unit price times the quantity is the line total.');
    }
}
