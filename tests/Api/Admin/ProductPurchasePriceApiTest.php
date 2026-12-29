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

namespace Thelia\Tests\Api\Admin;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Model\Map\ProductSaleElementsTableMap;
use Thelia\Model\ProductSaleElements;
use Thelia\Model\ProductSaleElementsQuery;
use Thelia\Test\ApiTestCase;

/**
 * The purchase price of a combination is a commercial figure: an administrator with the
 * right on the purchase prices writes and reads it, nobody else sees it, the front never.
 */
final class ProductPurchasePriceApiTest extends ApiTestCase
{
    private const ALL_ACCESSES = [AccessManager::VIEW, AccessManager::CREATE, AccessManager::UPDATE, AccessManager::DELETE];

    public function testTheAdminWritesAndReadsThePurchasePrice(): void
    {
        $token = $this->authenticateAsAdmin();
        $combination = $this->combination();

        $response = $this->jsonRequest('PATCH', '/api/admin/product_sale_elements/'.$combination->getId(), [
            'purchasePrice' => 12.5,
        ], $token, 'merge-patch+json');

        self::assertJsonResponseSuccessful($response);
        self::assertSame('12.500000', (string) ProductSaleElementsQuery::create()->findPk($combination->getId())->getPurchasePrice());
        $read = self::decodeJson($this->jsonRequest('GET', '/api/admin/product_sale_elements/'.$combination->getId(), token: $token));
        self::assertSame(12.5, (float) $read['purchasePrice']);
    }

    public function testThePurchasePriceIsTakenAsADecimalStringLikeTheOtherPurchaseAmounts(): void
    {
        $token = $this->authenticateAsAdmin();
        $combination = $this->combination();
        $url = '/api/admin/product_sale_elements/'.$combination->getId();

        $response = $this->jsonRequest('PATCH', $url, ['purchasePrice' => '4.5'], $token, 'merge-patch+json');

        self::assertJsonResponseSuccessful($response);
        ProductSaleElementsTableMap::clearInstancePool();
        self::assertSame('4.500000', (string) ProductSaleElementsQuery::create()->findPk($combination->getId())?->getPurchasePrice());

        self::assertContains($this->jsonRequest('PATCH', $url, ['purchasePrice' => 'four'], $token, 'merge-patch+json')->getStatusCode(), [400, 422]);
        self::assertSame(422, $this->jsonRequest('PATCH', $url, ['purchasePrice' => '-1'], $token, 'merge-patch+json')->getStatusCode());
    }

    public function testAZeroCostIsKeptAndNotMistakenForNoCost(): void
    {
        $token = $this->authenticateAsAdmin();
        $combination = $this->combination();

        $this->jsonRequest('PATCH', '/api/admin/product_sale_elements/'.$combination->getId(), ['purchasePrice' => 0], $token, 'merge-patch+json');

        self::assertNotNull(ProductSaleElementsQuery::create()->findPk($combination->getId())->getPurchasePrice());
    }

    public function testANegativePurchasePriceIsRefused(): void
    {
        $response = $this->jsonRequest('PATCH', '/api/admin/product_sale_elements/'.$this->combination()->getId(), [
            'purchasePrice' => -1,
        ], $this->authenticateAsAdmin(), 'merge-patch+json');

        self::assertSame(422, $response->getStatusCode(), (string) $response->getContent());
    }

    public function testAPurchasePriceTheColumnCannotHoldIsAValidationError(): void
    {
        $combination = $this->combination();
        $token = $this->authenticateAsAdmin();

        foreach ([100000000000, 1e10] as $tooHigh) {
            $response = $this->jsonRequest('PATCH', '/api/admin/product_sale_elements/'.$combination->getId(), ['purchasePrice' => $tooHigh], $token, 'merge-patch+json');

            self::assertSame(422, $response->getStatusCode(), (string) $response->getContent());
            self::assertStringContainsString('purchasePrice', (string) $response->getContent());
        }

        $response = $this->jsonRequest('PATCH', '/api/admin/product_sale_elements/'.$combination->getId(), ['purchasePrice' => 9999999999.5], $token, 'merge-patch+json');
        self::assertJsonResponseSuccessful($response);
        ProductSaleElementsTableMap::clearInstancePool();
        self::assertSame('9999999999.500000', (string) ProductSaleElementsQuery::create()->findPk($combination->getId())?->getPurchasePrice(), 'the highest the column holds');
    }

    public function testTheFrontNeverReadsThePurchasePrice(): void
    {
        $combination = $this->combination();
        $combination->setPurchasePrice('12.5')->save();

        $response = $this->jsonRequest('GET', '/api/front/product_sale_elements/'.$combination->getId());

        self::assertJsonResponseSuccessful($response);
        self::assertArrayNotHasKey('purchasePrice', self::decodeJson($response));
        self::assertStringNotContainsString('purchasePrice', (string) $response->getContent());

        $product = $this->jsonRequest('GET', '/api/front/products/'.$combination->getProductId());
        self::assertStringNotContainsString('purchasePrice', (string) $product->getContent());
    }

    public function testWithoutThePurchasePriceRightThePriceIsNotReadAndWritingItIsRefused(): void
    {
        $combination = $this->combination();
        $combination->setPurchasePrice('12.5')->save();
        $token = $this->authenticateAsAdmin($this->createFixtureFactory()->restrictedAdmin([AdminResources::PRODUCT => self::ALL_ACCESSES]));

        $read = $this->jsonRequest('GET', '/api/admin/product_sale_elements/'.$combination->getId(), token: $token);
        self::assertJsonResponseSuccessful($read);
        self::assertArrayNotHasKey('purchasePrice', self::decodeJson($read));

        $refused = $this->jsonRequest('PATCH', '/api/admin/product_sale_elements/'.$combination->getId(), ['purchasePrice' => 1, 'ref' => 'RENAMED-'.$combination->getId()], $token, 'merge-patch+json');
        self::assertSame(403, $refused->getStatusCode(), (string) $refused->getContent());
        self::assertStringContainsString('needs the update right on the purchase prices', (string) $refused->getContent());
        ProductSaleElementsTableMap::clearInstancePool();
        $stored = ProductSaleElementsQuery::create()->findPk($combination->getId());
        self::assertSame('12.500000', (string) $stored?->getPurchasePrice());
        self::assertNotSame('RENAMED-'.$combination->getId(), $stored?->getRef(), 'a refused request writes nothing');

        $withoutThePrice = $this->jsonRequest('PATCH', '/api/admin/product_sale_elements/'.$combination->getId(), ['ref' => 'RENAMED-'.$combination->getId()], $token, 'merge-patch+json');
        self::assertJsonResponseSuccessful($withoutThePrice);
    }

    public function testWithThePurchasePriceRightThePriceIsRead(): void
    {
        $combination = $this->combination();
        $combination->setPurchasePrice('12.5')->save();
        $token = $this->authenticateAsAdmin($this->createFixtureFactory()->restrictedAdmin([
            AdminResources::PRODUCT => self::ALL_ACCESSES,
            AdminResources::PURCHASE_PRICE => self::ALL_ACCESSES,
        ]));

        $read = self::decodeJson($this->jsonRequest('GET', '/api/admin/product_sale_elements/'.$combination->getId(), token: $token));

        self::assertSame(12.5, (float) $read['purchasePrice']);
    }

    public function testAPutThatLeavesThePurchasePriceOutKeepsIt(): void
    {
        $combination = $this->combination();
        $combination->setPurchasePrice('12.5')->save();
        $withoutTheRight = $this->authenticateAsAdmin($this->createFixtureFactory()->restrictedAdmin([AdminResources::PRODUCT => self::ALL_ACCESSES]));

        foreach (['with the right' => $this->authenticateAsAdmin(), 'without the right' => $withoutTheRight] as $who => $token) {
            $response = $this->jsonRequest('PUT', '/api/admin/product_sale_elements/'.$combination->getId(), $this->putBody($combination), $token);

            self::assertJsonResponseSuccessful($response);
            self::assertSame('12.500000', $this->storedPurchasePrice($combination), $who);
        }
    }

    public function testAPutWithANullPurchasePriceErasesIt(): void
    {
        $combination = $this->combination();
        $combination->setPurchasePrice('12.5')->save();

        $response = $this->jsonRequest('PUT', '/api/admin/product_sale_elements/'.$combination->getId(), ['purchasePrice' => null] + $this->putBody($combination), $this->authenticateAsAdmin());

        self::assertJsonResponseSuccessful($response);
        self::assertNull($this->storedPurchasePrice($combination));
    }

    #[DataProvider('nestedWrites')]
    public function testACombinationSentInsideItsProductWithoutItsPurchasePriceKeepsIt(string $method, bool $byReference): void
    {
        $combination = $this->combination();
        $combination->setPurchasePrice('12.5')->save();
        $element = ['ref' => (string) $combination->getRef(), 'quantity' => 7] + ($byReference ? [] : ['id' => $combination->getId()]);

        $response = $this->writeProduct($method, $combination, $element, $this->authenticateAsAdmin());

        self::assertJsonResponseSuccessful($response);
        self::assertSame('12.500000', $this->storedPurchasePrice($combination));
        self::assertEqualsWithDelta(7, ProductSaleElementsQuery::create()->findPk($combination->getId())?->getQuantity(), 0.001);
    }

    #[DataProvider('nestedWrites')]
    public function testACombinationSentInsideItsProductWithANullPurchasePriceLosesIt(string $method, bool $byReference): void
    {
        $combination = $this->combination();
        $combination->setPurchasePrice('12.5')->save();
        $element = ['ref' => (string) $combination->getRef(), 'quantity' => 7, 'purchasePrice' => null] + ($byReference ? [] : ['id' => $combination->getId()]);

        $response = $this->writeProduct($method, $combination, $element, $this->authenticateAsAdmin());

        self::assertJsonResponseSuccessful($response);
        self::assertNull($this->storedPurchasePrice($combination));
    }

    #[DataProvider('nestedWrites')]
    public function testWithoutThePurchasePriceRightACombinationSentInsideItsProductWithOneIsRefused(string $method, bool $byReference): void
    {
        $combination = $this->combination();
        $combination->setPurchasePrice('12.5')->save();
        $token = $this->authenticateAsAdmin($this->createFixtureFactory()->restrictedAdmin([AdminResources::PRODUCT => self::ALL_ACCESSES]));
        $element = ['ref' => (string) $combination->getRef(), 'quantity' => 7, 'purchasePrice' => 1] + ($byReference ? [] : ['id' => $combination->getId()]);

        $refused = $this->writeProduct($method, $combination, $element, $token);

        self::assertSame(403, $refused->getStatusCode(), (string) $refused->getContent());
        self::assertSame('12.500000', $this->storedPurchasePrice($combination));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function nestedWrites(): iterable
    {
        yield 'PATCH, by reference' => ['PATCH', true];
        yield 'PATCH, by id' => ['PATCH', false];
        yield 'PUT, by reference' => ['PUT', true];
        yield 'PUT, by id' => ['PUT', false];
    }

    /**
     * @param array<string, mixed> $element the combination, as the body of its product carries it
     */
    private function writeProduct(string $method, ProductSaleElements $combination, array $element, string $token): Response
    {
        $product = $combination->getProduct();

        return $this->jsonRequest($method, '/api/admin/products/'.$product->getId(), [
            'ref' => (string) $product->getRef(),
            'visible' => true,
            'virtual' => false,
            'taxRule' => '/api/admin/tax_rules/'.$product->getTaxRuleId(),
            'i18ns' => ['en_US' => ['title' => 'Product', 'locale' => 'en_US']],
            'productCategories' => [['category' => '/api/admin/categories/'.$product->getDefaultCategoryId(), 'defaultCategory' => true]],
            'productSaleElements' => [$element],
        ], $token, 'PATCH' === $method ? 'merge-patch+json' : 'jsonld');
    }

    /**
     * @return array<string, mixed>
     */
    private function putBody(ProductSaleElements $combination): array
    {
        return [
            'product' => '/api/admin/products/'.$combination->getProductId(),
            'ref' => (string) $combination->getRef(),
            'quantity' => 7,
        ];
    }

    private function storedPurchasePrice(ProductSaleElements $combination): ?string
    {
        ProductSaleElementsTableMap::clearInstancePool();

        return ProductSaleElementsQuery::create()->findPk($combination->getId())?->getPurchasePrice();
    }

    private function combination(): ProductSaleElements
    {
        $factory = $this->createFixtureFactory();
        $product = $factory->product($factory->category(), $factory->taxRule(), $factory->currency());

        return $factory->productSaleElement($product);
    }
}
