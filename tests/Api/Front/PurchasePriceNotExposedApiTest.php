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

use Symfony\Component\Routing\RouterInterface;
use Thelia\Model\Currency;
use Thelia\Model\ProductSaleElements;
use Thelia\Test\ApiTestCase;

/**
 * The purchase price of a combination is a commercial figure: a visitor of the front API never
 * reads it. The proof is made with a figure no other field can hold (7777.77), searched in
 * the whole body of every front read route, collections included, and checked to show up
 * where it should (the admin API) so that a search which finds nothing is not blind.
 */
final class PurchasePriceNotExposedApiTest extends ApiTestCase
{
    private const COST = '7777.77';

    public function testTheAdminReadsTheFigureTheFrontSweepLooksFor(): void
    {
        $combination = $this->costedCombination();

        $body = (string) $this->jsonRequest('GET', '/api/admin/product_sale_elements/'.$combination->getId(), token: $this->authenticateAsAdmin())->getContent();

        self::assertStringContainsString('purchasePrice', $body);
        self::assertStringContainsString('7777.77', $body);
    }

    public function testNoFrontReadRouteReturnsThePurchasePrice(): void
    {
        $combination = $this->costedCombination();
        $product = $combination->getProduct();
        $currency = Currency::getDefaultCurrency();

        $urls = [
            '/api/front/products/'.$product->getId(),
            '/api/front/product_sale_elements/'.$combination->getId(),
            '/api/front/product_prices/'.$combination->getId().'/currencies/'.$currency->getId(),
        ];
        foreach ($this->getService(RouterInterface::class)->getRouteCollection() as $route) {
            $path = $route->getPath();
            if (str_starts_with($path, '/api/front/') && !str_contains($path, '{') && \in_array('GET', $route->getMethods() ?: ['GET'], true)) {
                $urls[] = $path;
            }
        }

        $reached = 0;
        $withProduct = 0;
        foreach (array_unique($urls) as $url) {
            foreach (['jsonld', 'json'] as $format) {
                $response = $this->jsonRequest('GET', $url.(str_contains($url, '?') ? '&' : '?').'itemsPerPage=500', format: $format);
                $body = (string) $response->getContent();

                self::assertLessThan(500, $response->getStatusCode(), $url);
                self::assertStringNotContainsString(self::COST, $body, $url.' ('.$format.')');
                self::assertStringNotContainsStringIgnoringCase('purchase', $body, $url.' ('.$format.')');
                self::assertStringNotContainsStringIgnoringCase('purchase_price', $body, $url);

                if (200 === $response->getStatusCode()) {
                    ++$reached;
                    $withProduct += str_contains($body, (string) $combination->getRef()) ? 1 : 0;
                }
            }
        }

        // The sweep reads many routes, and the combination under test is among what it returned.
        self::assertGreaterThan(20, $reached, 'The sweep reached too few front routes to prove anything.');
        self::assertGreaterThan(3, $withProduct, 'The combination must appear in the bodies searched.');
    }

    private function costedCombination(): ProductSaleElements
    {
        $factory = $this->createFixtureFactory();
        $product = $factory->product($factory->category(), $factory->taxRule(), Currency::getDefaultCurrency(), ['title' => 'Costed product']);
        $combination = $product->getDefaultSaleElements();
        $combination->setPurchasePrice(self::COST)->save();

        return $combination;
    }
}
