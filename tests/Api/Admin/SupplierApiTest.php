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

use PHPUnit\Framework\Attributes\TestWith;
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Domain\Catalog\Stock\OutOfStockPolicy;
use Thelia\Model\Admin;
use Thelia\Model\Currency;
use Thelia\Model\Map\ProductSaleElementsSupplierTableMap;
use Thelia\Model\Map\SupplierTableMap;
use Thelia\Model\ProductSaleElements;
use Thelia\Model\ProductSaleElementsSupplier;
use Thelia\Model\ProductSaleElementsSupplierQuery;
use Thelia\Model\Supplier;
use Thelia\Model\SupplierQuery;
use Thelia\Test\ApiTestCase;

/**
 * The suppliers through the admin API, for an ERP: the right on the suppliers opens them,
 * the right on the purchase prices opens the prices, and nothing reaches the storefront.
 */
final class SupplierApiTest extends ApiTestCase
{
    private const ALL_ACCESSES = [AccessManager::VIEW, AccessManager::CREATE, AccessManager::UPDATE, AccessManager::DELETE];

    public function testASupplierIsCreatedWithItsNameAlone(): void
    {
        $response = $this->jsonRequest('POST', '/api/admin/suppliers', ['name' => 'Textiles Martin'], $this->authenticateAsAdmin());

        self::assertJsonResponseSuccessful($response);
        $data = json_decode((string) $response->getContent(), true);
        $supplier = SupplierQuery::create()->findPk($data['id']);
        self::assertSame('Textiles Martin', $supplier?->getName());
        self::assertSame((int) Currency::getDefaultCurrency()->getId(), (int) $supplier?->getCurrencyId());
    }

    public function testAnAmountTheColumnCannotHoldIsAValidationError(): void
    {
        $response = $this->jsonRequest('POST', '/api/admin/suppliers', ['name' => 'Too rich', 'minimumOrderAmount' => '10000000000'], $this->authenticateAsAdmin());

        self::assertSame(422, $response->getStatusCode());
        self::assertNull(SupplierQuery::create()->findOneByName('Too rich'));
    }

    public function testALeadTimeLongerThanTenYearsIsAValidationError(): void
    {
        $response = $this->jsonRequest('POST', '/api/admin/suppliers', ['name' => 'Too slow', 'leadTimeDays' => 2000000000], $this->authenticateAsAdmin());

        self::assertSame(422, $response->getStatusCode(), (string) $response->getContent());
        self::assertNull(SupplierQuery::create()->findOneByName('Too slow'));
    }

    public function testTheFirstLinkPostedBecomesMainAndASecondOneMadeMainLeavesOne(): void
    {
        $token = $this->authenticateAsAdmin();
        $saleElements = $this->saleElements();
        $first = $this->supplier('First');
        $second = $this->supplier('Second');

        $firstResponse = $this->jsonRequest('POST', '/api/admin/product_sale_elements_suppliers', [
            'supplier' => '/api/admin/suppliers/'.$first->getId(),
            'productSaleElements' => '/api/admin/product_sale_elements/'.$saleElements->getId(),
            'supplierRef' => 'TS-BLK-M',
            'price' => '4.5',
        ], $token);
        self::assertJsonResponseSuccessful($firstResponse);
        self::assertTrue(json_decode((string) $firstResponse->getContent(), true)['isMain']);

        $secondResponse = $this->jsonRequest('POST', '/api/admin/product_sale_elements_suppliers', [
            'supplier' => '/api/admin/suppliers/'.$second->getId(),
            'productSaleElements' => '/api/admin/product_sale_elements/'.$saleElements->getId(),
            'isMain' => true,
        ], $token);
        self::assertJsonResponseSuccessful($secondResponse);

        $mains = ProductSaleElementsSupplierQuery::create()->filterByProductSaleElementsId($saleElements->getId())->filterByIsMain(1)->find();
        self::assertCount(1, $mains);
        self::assertSame((int) $second->getId(), (int) $mains->getFirst()->getSupplierId());
    }

    public function testPostingASupplierAlreadyLinkedIsRefusedAndKeepsTheLink(): void
    {
        $token = $this->authenticateAsAdmin();
        $saleElements = $this->saleElements();
        $supplier = $this->supplier('Twice');
        $link = $this->link($supplier, $saleElements, '12.340000');
        $payload = [
            'supplier' => '/api/admin/suppliers/'.$supplier->getId(),
            'productSaleElements' => '/api/admin/product_sale_elements/'.$saleElements->getId(),
        ];

        $response = $this->jsonRequest('POST', '/api/admin/product_sale_elements_suppliers', $payload, $token);

        self::assertSame(422, $response->getStatusCode());
        $stored = ProductSaleElementsSupplierQuery::create()->findPk($link->getId());
        self::assertSame('REF-'.$link->getId(), $stored?->getSupplierRef());
        self::assertSame('12.340000', $stored?->getPrice());
    }

    public function testAnUnknownSendingModeIsAValidationErrorAndKeepsTheMode(): void
    {
        $token = $this->authenticateAsAdmin();
        $created = $this->jsonRequest('POST', '/api/admin/suppliers', ['name' => 'On its own', 'orderEmail' => 'orders@supplier.example', 'sendingMode' => 'automatic'], $token);
        self::assertJsonResponseSuccessful($created);
        $id = json_decode((string) $created->getContent(), true)['id'];

        $response = $this->jsonRequest('PATCH', '/api/admin/suppliers/'.$id, ['sendingMode' => 'Automatic'], $token, 'merge-patch+json');

        self::assertSame(422, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame('automatic', SupplierQuery::create()->findPk($id)?->getSendingMode());
    }

    public function testAClosureTakesDaysOfTheCalendarAndGivesThemBackAsWritten(): void
    {
        $token = $this->authenticateAsAdmin();
        $supplier = '/api/admin/suppliers/'.$this->supplier('Closed')->getId();

        // 400 when the serializer refuses the day, as it does for a 30th of February since Symfony 7.4.28.
        foreach ([['2027-02-31', '2027-12-31'], ['99999-01-01', '2027-12-31'], ['31/12/2027', '2027-12-31'], ['2027-02-01', '2027-02-30']] as [$startsOn, $endsOn]) {
            $response = $this->jsonRequest('POST', '/api/admin/supplier_closures', ['supplier' => $supplier, 'startsOn' => $startsOn, 'endsOn' => $endsOn], $token);

            self::assertContains($response->getStatusCode(), [400, 422], $startsOn.' to '.$endsOn.': '.$response->getContent());
        }

        $response = $this->jsonRequest('POST', '/api/admin/supplier_closures', ['supplier' => $supplier, 'startsOn' => '2027-08-01', 'endsOn' => '2027-08-15'], $token);
        self::assertJsonResponseSuccessful($response);
        $closure = json_decode((string) $response->getContent(), true);
        self::assertSame(['2027-08-01', '2027-08-15'], [$closure['startsOn'], $closure['endsOn']]);
    }

    public function testWithoutTheSupplierRightNothingIsReachable(): void
    {
        $supplier = $this->supplier('Hidden');
        $token = $this->authenticateAsAdmin($this->restrictedAdmin([AdminResources::PRODUCT => self::ALL_ACCESSES]));

        self::assertSame(403, $this->jsonRequest('GET', '/api/admin/suppliers', token: $token)->getStatusCode());
        self::assertSame(403, $this->jsonRequest('GET', '/api/admin/suppliers/'.$supplier->getId(), token: $token)->getStatusCode());
        self::assertSame(403, $this->jsonRequest('POST', '/api/admin/suppliers', ['name' => 'Nope'], $token)->getStatusCode());
        self::assertSame(403, $this->jsonRequest('GET', '/api/admin/product_sale_elements_suppliers', token: $token)->getStatusCode());
        self::assertSame(403, $this->jsonRequest('GET', '/api/admin/supplier_closures', token: $token)->getStatusCode());
        self::assertSame(403, $this->jsonRequest('GET', '/api/admin/supplier_contacts', token: $token)->getStatusCode());
    }

    public function testWithoutThePurchasePriceRightTheLinkIsReadWithoutItsPrice(): void
    {
        $link = $this->link($this->supplier('Priced'), $this->saleElements(), '12.340000');
        $token = $this->authenticateAsAdmin($this->restrictedAdmin([AdminResources::SUPPLIER => self::ALL_ACCESSES]));

        $response = $this->jsonRequest('GET', '/api/admin/product_sale_elements_suppliers/'.$link->getId(), token: $token);

        self::assertJsonResponseSuccessful($response);
        $data = json_decode((string) $response->getContent(), true);
        self::assertSame('REF-'.$link->getId(), $data['supplierRef']);
        self::assertArrayNotHasKey('price', $data);
        self::assertStringNotContainsString('12.34', (string) $response->getContent());
    }

    public function testWithThePurchasePriceRightThePriceIsRead(): void
    {
        $link = $this->link($this->supplier('Priced'), $this->saleElements(), '12.340000');
        $token = $this->authenticateAsAdmin($this->restrictedAdmin([
            AdminResources::SUPPLIER => self::ALL_ACCESSES,
            AdminResources::PURCHASE_PRICE => self::ALL_ACCESSES,
        ]));

        $data = json_decode((string) $this->jsonRequest('GET', '/api/admin/product_sale_elements_suppliers/'.$link->getId(), token: $token)->getContent(), true);

        self::assertSame('12.340000', $data['price']);
    }

    public function testWithoutThePurchasePriceRightAPriceSentIsNotWritten(): void
    {
        $link = $this->link($this->supplier('Priced'), $this->saleElements(), '12.340000');
        $token = $this->authenticateAsAdmin($this->restrictedAdmin([AdminResources::SUPPLIER => self::ALL_ACCESSES]));

        $response = $this->jsonRequest('PATCH', '/api/admin/product_sale_elements_suppliers/'.$link->getId(), ['price' => '1', 'supplierRef' => 'NEW'], $token, 'merge-patch+json');

        self::assertJsonResponseSuccessful($response);
        ProductSaleElementsSupplierTableMap::clearInstancePool();
        $stored = ProductSaleElementsSupplierQuery::create()->findPk($link->getId());
        self::assertSame('NEW', $stored?->getSupplierRef());
        self::assertSame('12.340000', $stored?->getPrice());
    }

    public function testWithoutThePurchasePriceRightTheCommercialTermsAreNeitherReadNorWritten(): void
    {
        $supplier = $this->supplier('Terms');
        $supplier->setMinimumOrderAmount('250.500000')->setFreeShippingAmount('900.750000')->save();
        $token = $this->authenticateAsAdmin($this->restrictedAdmin([AdminResources::SUPPLIER => self::ALL_ACCESSES]));

        $read = $this->jsonRequest('GET', '/api/admin/suppliers/'.$supplier->getId(), token: $token);
        self::assertJsonResponseSuccessful($read);
        $data = json_decode((string) $read->getContent(), true);
        self::assertSame('Terms', $data['name']);
        self::assertArrayNotHasKey('minimumOrderAmount', $data);
        self::assertArrayNotHasKey('freeShippingAmount', $data);

        foreach (['minimumOrderAmount', 'freeShippingAmount'] as $field) {
            $patched = $this->jsonRequest('PATCH', '/api/admin/suppliers/'.$supplier->getId(), [$field => '1', 'note' => 'changed'], $token, 'merge-patch+json');
            self::assertSame(403, $patched->getStatusCode(), $field.': '.$patched->getContent());
            self::assertSame(403, $this->jsonRequest('POST', '/api/admin/suppliers', ['name' => 'With terms', $field => '1'], $token)->getStatusCode(), $field);
        }

        SupplierTableMap::clearInstancePool();
        $stored = SupplierQuery::create()->findPk($supplier->getId());
        self::assertSame('250.500000', $stored?->getMinimumOrderAmount());
        self::assertSame('900.750000', $stored?->getFreeShippingAmount());
        self::assertNull($stored?->getNote(), 'a refused request writes nothing');
        self::assertNull(SupplierQuery::create()->findOneByName('With terms'));

        $patched = $this->jsonRequest('PATCH', '/api/admin/suppliers/'.$supplier->getId(), ['note' => 'changed'], $token, 'merge-patch+json');
        self::assertJsonResponseSuccessful($patched);
        SupplierTableMap::clearInstancePool();
        self::assertSame('250.500000', SupplierQuery::create()->findPk($supplier->getId())?->getMinimumOrderAmount(), 'another change keeps the terms');
    }

    public function testWithThePurchasePriceRightTheCommercialTermsAreReadAndWritten(): void
    {
        $supplier = $this->supplier('Terms');
        $token = $this->authenticateAsAdmin($this->restrictedAdmin([
            AdminResources::SUPPLIER => self::ALL_ACCESSES,
            AdminResources::PURCHASE_PRICE => self::ALL_ACCESSES,
        ]));

        $patched = $this->jsonRequest('PATCH', '/api/admin/suppliers/'.$supplier->getId(), ['minimumOrderAmount' => '250.5', 'freeShippingAmount' => '900.75'], $token, 'merge-patch+json');
        self::assertJsonResponseSuccessful($patched);

        $data = json_decode((string) $this->jsonRequest('GET', '/api/admin/suppliers/'.$supplier->getId(), token: $token)->getContent(), true);
        self::assertSame('250.500000', $data['minimumOrderAmount']);
        self::assertSame('900.750000', $data['freeShippingAmount']);
    }

    public function testTheStorefrontNeverSeesASupplierNorItsPrice(): void
    {
        $saleElements = $this->saleElements();
        $this->link($this->supplier('Secret Supplier'), $saleElements, '98.765400');
        $customerToken = $this->authenticateAsCustomer();

        self::assertSame(404, $this->jsonRequest('GET', '/api/front/suppliers')->getStatusCode());
        self::assertSame(404, $this->jsonRequest('GET', '/api/front/product_sale_elements_suppliers')->getStatusCode());

        foreach ([null, $customerToken] as $token) {
            $product = $this->jsonRequest('GET', '/api/front/products/'.$saleElements->getProductId(), token: $token);
            self::assertJsonResponseSuccessful($product);
            self::assertStringNotContainsString('98.7654', (string) $product->getContent());
            self::assertStringNotContainsString('Secret Supplier', (string) $product->getContent());
        }
    }

    public function testSafetyDaysAreReadWrittenAndGivenByTheLines(): void
    {
        $token = $this->authenticateAsAdmin();
        $supplier = $this->supplierWithSafetyDays(10);
        $saleElements = $this->saleElements();
        $saleElements->setQuantity(0.0)->setLowStockThreshold(2.0)->setOutOfStockPolicy(OutOfStockPolicy::Refuse->value)->save();
        $this->link($supplier, $saleElements, '1.000000');
        $lineUri = '/api/admin/replenishment_lines/'.$saleElements->getId();

        $read = json_decode((string) $this->jsonRequest('GET', '/api/admin/suppliers/'.$supplier->getId(), token: $token)->getContent(), true);
        self::assertArrayHasKey('safetyDays', $read);
        self::assertSame(10, $read['safetyDays']);
        $line = json_decode((string) $this->jsonRequest('GET', $lineUri, token: $token, format: 'json')->getContent(), true);
        self::assertArrayHasKey('safetyDays', $line);
        self::assertSame(10, $line['safetyDays']);

        $patched = $this->jsonRequest('PATCH', '/api/admin/suppliers/'.$supplier->getId(), ['safetyDays' => 4], $token, 'merge-patch+json');
        self::assertJsonResponseSuccessful($patched);
        self::assertSame(4, $this->storedSafetyDays($supplier));
        $line = json_decode((string) $this->jsonRequest('GET', $lineUri, token: $token, format: 'json')->getContent(), true);
        self::assertSame(4, $line['safetyDays'], 'the lines follow the new safety days');

        $emptied = $this->jsonRequest('PATCH', '/api/admin/suppliers/'.$supplier->getId(), ['safetyDays' => null], $token, 'merge-patch+json');
        self::assertJsonResponseSuccessful($emptied);
        self::assertNull($this->storedSafetyDays($supplier), 'empty: the setting of the shop');
    }

    #[TestWith([-1, 422])]
    #[TestWith([3651, 422])]
    #[TestWith([2.5, 400])]
    public function testSafetyDaysOutOfBoundsAreRefused(int|float $days, int $status): void
    {
        $supplier = $this->supplierWithSafetyDays(10);

        $response = $this->jsonRequest('PATCH', '/api/admin/suppliers/'.$supplier->getId(), ['safetyDays' => $days], $this->authenticateAsAdmin(), 'merge-patch+json');

        self::assertSame($status, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame(10, $this->storedSafetyDays($supplier));
    }

    public function testAPatchWithoutTheSafetyDaysKeepsThem(): void
    {
        $supplier = $this->supplierWithSafetyDays(10);

        $response = $this->jsonRequest('PATCH', '/api/admin/suppliers/'.$supplier->getId(), ['note' => 'changed'], $this->authenticateAsAdmin(), 'merge-patch+json');

        self::assertJsonResponseSuccessful($response);
        self::assertSame(10, $this->storedSafetyDays($supplier));
    }

    private function supplierWithSafetyDays(int $days): Supplier
    {
        self::assertTrue(method_exists(Supplier::class, 'setSafetyDays'));
        $supplier = $this->supplier('Safety');
        $supplier->setSafetyDays($days)->save();

        return $supplier;
    }

    private function storedSafetyDays(Supplier $supplier): ?int
    {
        SupplierTableMap::clearInstancePool();

        return SupplierQuery::create()->findPk($supplier->getId())?->getSafetyDays();
    }

    /**
     * @param array<string, list<int>> $grants
     */
    private function restrictedAdmin(array $grants): Admin
    {
        return $this->createFixtureFactory()->restrictedAdmin($grants);
    }

    private function supplier(string $name): Supplier
    {
        $supplier = (new Supplier())->setName($name)->setCurrencyId(Currency::getDefaultCurrency()->getId());
        $supplier->save();

        return $supplier;
    }

    private function saleElements(): ProductSaleElements
    {
        $factory = $this->createFixtureFactory();

        return $factory->product($factory->category(), $factory->taxRule(), Currency::getDefaultCurrency())->getDefaultSaleElements();
    }

    private function link(Supplier $supplier, ProductSaleElements $saleElements, string $price): ProductSaleElementsSupplier
    {
        $link = (new ProductSaleElementsSupplier())
            ->setSupplierId($supplier->getId())
            ->setProductSaleElementsId($saleElements->getId())
            ->setPrice($price)
            ->setIsMain(1);
        $link->save();
        $link->setSupplierRef('REF-'.$link->getId())->save();

        return $link;
    }
}
