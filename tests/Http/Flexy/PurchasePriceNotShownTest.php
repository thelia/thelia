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

namespace Thelia\Tests\Http\Flexy;

use Thelia\Model\Currency;
use Thelia\Test\FixtureFactory;
use Thelia\Test\WebIntegrationTestCase;

/**
 * The purchase price of a combination is a commercial figure: no page of the shop front shows it.
 * The proof is made with a figure no other field can hold (7777.77) searched in the whole HTML of
 * the product page and of the listing that holds the product, and each page is checked to show
 * the product, so that a search over an error page is not mistaken for a proof.
 */
final class PurchasePriceNotShownTest extends WebIntegrationTestCase
{
    private const PRODUCT_URL = 'flexy-costed-product.html';

    private const CATEGORY_URL = 'flexy-costed-category.html';

    public function testNeitherTheProductPageNorItsListingShowsThePurchasePrice(): void
    {
        $factory = new FixtureFactory($this->getPropelConnection());
        $category = $factory->category();
        $category->setLocale('en_US')->setTitle('Costed category')->save($this->getPropelConnection());
        $category->setRewrittenUrl('en_US', self::CATEGORY_URL);
        $product = $factory->product($category, $factory->taxRule(), Currency::getDefaultCurrency(), ['title' => 'Costed front product', 'basePrice' => 25.0, 'baseQuantity' => 5]);
        $product->setRewrittenUrl('en_US', self::PRODUCT_URL);
        $product->getDefaultSaleElements()->setPurchasePrice('7777.77')->save($this->getPropelConnection());
        $other = $factory->productSaleElement($product, ['quantity' => 3]);
        $other->setPurchasePrice('7777.77')->save($this->getPropelConnection());
        $factory->productPrice($other, Currency::getDefaultCurrency(), ['price' => '30.000000', 'promoPrice' => '30.000000']);

        foreach (['product page' => '/'.self::PRODUCT_URL, 'listing' => '/'.self::CATEGORY_URL] as $label => $url) {
            $this->client->request('GET', $url);
            $response = $this->client->getResponse();
            $body = (string) $response->getContent();

            self::assertSame(200, $response->getStatusCode(), $label);
            self::assertStringContainsString('Costed front product', $body, $label.' does not show the product: the search proves nothing.');
            self::assertDoesNotMatchRegularExpression('/7[\s,.\x{00A0}\x{202F}]?777[.,]77/u', $body, $label);
            self::assertDoesNotMatchRegularExpression('/purchase[-_ ]?price/i', $body, $label);
        }
    }
}
