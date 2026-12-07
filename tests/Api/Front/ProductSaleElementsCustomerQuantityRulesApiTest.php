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

use Propel\Runtime\Propel;
use Thelia\Domain\Catalog\Quantity\QuantityConstraints;
use Thelia\Domain\Catalog\Quantity\QuantityRule as CatalogQuantityRule;
use Thelia\Domain\Catalog\Quantity\QuantityRuleResolver;
use Thelia\Domain\Pricing\CatalogActivityProbe;
use Thelia\Model\Customer;
use Thelia\Model\Map\ProductI18nTableMap;
use Thelia\Model\Map\ProductPriceTableMap;
use Thelia\Model\Map\ProductSaleElementsTableMap;
use Thelia\Model\Map\ProductTableMap;
use Thelia\Model\ProductSaleElementsQuery;
use Thelia\Model\QuantityRule;
use Thelia\Model\QuantityRuleAssignment;
use Thelia\Model\QuantityRuleItem;
use Thelia\Test\ApiTestCase;

final class ProductSaleElementsCustomerQuantityRulesApiTest extends ApiTestCase
{
    public function testEachCustomerReadsTheRuleThatAppliesToThemAndNoOtherOne(): void
    {
        $factory = $this->createFixtureFactory();
        $product = $factory->product($factory->category(), $factory->taxRule(), $factory->currency());
        $product->setMinQuantity('12.000000')->setQuantityStep('6.000000')->setPackagingQuantity('12.000000')->setPackagingCode('carton')->save();
        $pse = $factory->productSaleElement($product);
        (new QuantityConstraints())->applyToProductSaleElements($pse);
        $pse->save();
        $wholesaler = $factory->customer($factory->customerTitle());
        $retail = $factory->customer($factory->customerTitle());

        $rule = (new QuantityRule())->setCode('wholesale')->setPriority(10)->setActive(1);
        $rule->save();
        $item = (new QuantityRuleItem())->setQuantityRuleId($rule->getId())->setProductSaleElementsId($pse->getId());
        (new QuantityConstraints(minQuantity: 120.0, maxQuantity: 600.0))->applyToQuantityRuleItem($item);
        $item->save();
        (new QuantityRuleAssignment())->setQuantityRuleId($rule->getId())->setCustomerId($wholesaler->getId())->save();
        $this->forget();

        $wholesale = $this->read((int) $pse->getId(), $this->authenticateAsCustomer($wholesaler));
        self::assertEquals(120, $wholesale['minQuantity']);
        self::assertEquals(6, $wholesale['quantityStep']);
        self::assertEquals(600, $wholesale['maxQuantity']);
        self::assertEquals(12, $wholesale['packagingQuantity']);
        self::assertSame('carton', $wholesale['packagingCode']);

        $this->forget();
        $public = $this->read((int) $pse->getId(), $this->authenticateAsCustomer($retail));
        self::assertEquals(12, $public['minQuantity']);
        self::assertNull($public['maxQuantity'] ?? null);

        $this->forget();
        $visitor = $this->read((int) $pse->getId(), null);
        self::assertEquals(12, $visitor['minQuantity']);
        self::assertNull($visitor['maxQuantity'] ?? null);
    }

    public function testTwoCustomersWithARuleOfTheirOwnEachReadTheirsAndNeverTheOtherOne(): void
    {
        $factory = $this->createFixtureFactory();
        $product = $factory->product($factory->category(), $factory->taxRule(), $factory->currency());
        $pse = $factory->productSaleElement($product);
        $first = $factory->customer($factory->customerTitle());
        $second = $factory->customer($factory->customerTitle());
        $this->ruleOf($first, (int) $pse->getId(), 'first-own', new QuantityConstraints(minQuantity: 24.0, maxQuantity: 240.0));
        $this->ruleOf($second, (int) $pse->getId(), 'second-own', new QuantityConstraints(minQuantity: 50.0, maxQuantity: 500.0));
        $this->forget();

        $firstRead = $this->read((int) $pse->getId(), $this->authenticateAsCustomer($first));
        self::assertEquals([24, 240], [$firstRead['minQuantity'], $firstRead['maxQuantity']]);

        $this->forget();
        $secondRead = $this->read((int) $pse->getId(), $this->authenticateAsCustomer($second));
        self::assertEquals([50, 500], [$secondRead['minQuantity'], $secondRead['maxQuantity']]);
    }

    public function testTheShopCannotReadTheRulesThemselves(): void
    {
        $factory = $this->createFixtureFactory();
        $customer = $factory->customer($factory->customerTitle());
        $rule = $this->ruleOf($customer, (int) $factory->productSaleElement($factory->product($factory->category(), $factory->taxRule(), $factory->currency()))->getId(), 'not-for-the-shop', new QuantityConstraints(minQuantity: 24.0));
        $token = $this->authenticateAsCustomer($customer);

        foreach (['/api/front/quantity_rules', '/api/front/quantity_rules/'.$rule->getId(), '/api/front/quantity_rule_items', '/api/front/quantity_rule_assignments'] as $path) {
            self::assertSame(404, $this->jsonRequest('GET', $path, token: $token)->getStatusCode(), $path);
        }

        foreach (['/api/admin/quantity_rules', '/api/admin/quantity_rule_items', '/api/admin/quantity_rule_assignments'] as $path) {
            self::assertContains($this->jsonRequest('GET', $path, token: $token)->getStatusCode(), [401, 403], $path);
        }
    }

    public function testAPageOfCombinationsCostsTheSameQueriesWhateverItsLengthForACustomerWithRules(): void
    {
        $factory = $this->createFixtureFactory();
        $customer = $factory->customer($factory->customerTitle());
        $token = $this->authenticateAsCustomer($customer);

        $this->queriesSpentReadingAPageOf(1, $customer, $token);
        $short = $this->queriesSpentReadingAPageOf(2, $customer, $token);
        $long = $this->queriesSpentReadingAPageOf(6, $customer, $token);

        self::assertSame($short, $long, \sprintf('%d queries for 2 products, %d for 6.', $short, $long));
    }

    public function testAPageOfProductsCostsTheSameQueriesWhateverItsLengthForACustomerWithRules(): void
    {
        $factory = $this->createFixtureFactory();
        $customer = $factory->customer($factory->customerTitle());
        $token = $this->authenticateAsCustomer($customer);

        $this->queriesSpentReadingAPageOf(1, $customer, $token, products: true);
        $short = $this->queriesSpentReadingAPageOf(2, $customer, $token, products: true);
        $long = $this->queriesSpentReadingAPageOf(6, $customer, $token, products: true);

        self::assertSame($short, $long, \sprintf('%d queries for 2 products, %d for 6.', $short, $long));
    }

    public function testAPageOfCombinationsCostsTheSameQueriesWhateverItsLengthForACustomerWithoutRules(): void
    {
        $factory = $this->createFixtureFactory();
        $customer = $factory->customer($factory->customerTitle());
        $token = $this->authenticateAsCustomer($customer);

        $this->queriesSpentReadingAPageOf(1, $customer, $token, assigned: false);
        $short = $this->queriesSpentReadingAPageOf(2, $customer, $token, assigned: false);
        $long = $this->queriesSpentReadingAPageOf(6, $customer, $token, assigned: false);

        self::assertSame($short, $long, \sprintf('%d queries for 2 products, %d for 6.', $short, $long));
    }

    public function testTheAdministrationWritesAndReadsWhatTheCombinationStoresNotWhatItInherits(): void
    {
        $factory = $this->createFixtureFactory();
        $product = $factory->product($factory->category(), $factory->taxRule(), $factory->currency());
        $product->setMinQuantity('12.000000')->save();
        $pse = $factory->productSaleElement($product);
        $token = $this->authenticateAsAdmin();

        $response = $this->jsonRequest('PATCH', '/api/admin/product_sale_elements/'.$pse->getId(), ['minQuantity' => null, 'maxQuantity' => 48, 'packagingQuantity' => 12, 'packagingCode' => 'carton'], $token, 'merge-patch+json');
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());

        $stored = ProductSaleElementsQuery::create()->findPk($pse->getId());
        self::assertNull($stored?->getMinQuantity());
        self::assertEquals(48, $stored?->getMaxQuantity());
        self::assertSame('carton', $stored?->getPackagingCode());

        $read = json_decode((string) $this->jsonRequest('GET', '/api/admin/product_sale_elements/'.$pse->getId(), token: $token)->getContent(), true);
        self::assertNull($read['minQuantity'] ?? null);
        self::assertEquals(48, $read['maxQuantity']);
    }

    public function testTheAdministrationRefusesAMaximumBelowTheMinimumAndAnUnknownPackage(): void
    {
        $factory = $this->createFixtureFactory();
        $pse = $factory->productSaleElement($factory->product($factory->category(), $factory->taxRule(), $factory->currency()));
        $token = $this->authenticateAsAdmin();

        $below = $this->jsonRequest('PATCH', '/api/admin/product_sale_elements/'.$pse->getId(), ['minQuantity' => 12, 'maxQuantity' => 6], $token, 'merge-patch+json');
        self::assertSame(422, $below->getStatusCode(), (string) $below->getContent());

        $unknown = $this->jsonRequest('PATCH', '/api/admin/product_sale_elements/'.$pse->getId(), ['packagingCode' => 'barrel'], $token, 'merge-patch+json');
        self::assertSame(422, $unknown->getStatusCode(), (string) $unknown->getContent());
    }

    public function testTheAdministrationMeasuresACombinationAndItsProductAgainstWhatTheOtherOneHolds(): void
    {
        $factory = $this->createFixtureFactory();
        $product = $factory->product($factory->category(), $factory->taxRule(), $factory->currency());
        $product->setMinQuantity('12.000000')->save();
        $pse = $factory->productSaleElement($product);
        $token = $this->authenticateAsAdmin();

        $inherited = $this->jsonRequest('PATCH', '/api/admin/product_sale_elements/'.$pse->getId(), ['minQuantity' => null, 'maxQuantity' => 6], $token, 'merge-patch+json');
        self::assertSame(422, $inherited->getStatusCode(), (string) $inherited->getContent());

        $pse->setMinQuantity('1.000000')->save();

        $belowACombination = $this->jsonRequest('PATCH', '/api/admin/products/'.$product->getId(), ['minQuantity' => 1, 'maxQuantity' => 6, 'i18ns' => ['en_US' => ['title' => 'Bolts', 'locale' => 'en_US']]], $token, 'merge-patch+json');
        self::assertSame(200, $belowACombination->getStatusCode(), (string) $belowACombination->getContent());

        $pse->setMinQuantity('12.000000')->save();

        $refused = $this->jsonRequest('PATCH', '/api/admin/products/'.$product->getId(), ['maxQuantity' => 6, 'i18ns' => ['en_US' => ['title' => 'Bolts', 'locale' => 'en_US']]], $token, 'merge-patch+json');
        self::assertSame(422, $refused->getStatusCode(), (string) $refused->getContent());

        $pse->setMinQuantity(null)->setQuantityStep(null)->save();

        $decimals = $this->jsonRequest('PATCH', '/api/admin/products/'.$product->getId(), ['maxQuantity' => null, 'minQuantity' => 0.5, 'i18ns' => ['en_US' => ['title' => 'Bolts', 'locale' => 'en_US']]], $token, 'merge-patch+json');
        self::assertSame(422, $decimals->getStatusCode(), (string) $decimals->getContent());
    }

    /**
     * @return array<string, mixed>
     */
    private function read(int $id, ?string $token): array
    {
        $response = $this->jsonRequest('GET', '/api/front/product_sale_elements/'.$id, token: $token);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());

        return json_decode((string) $response->getContent(), true);
    }

    /**
     * A page of as many products, or of their combinations: each product has its default
     * combination and one more that a line of the rule of the customer targets.
     */
    private function queriesSpentReadingAPageOf(int $length, Customer $customer, string $token, bool $products = false, bool $assigned = true): int
    {
        $factory = $this->createFixtureFactory();
        $rule = (new QuantityRule())->setCode('page-'.uniqid())->setPriority(10)->setActive(1);
        $rule->save();

        if ($assigned) {
            (new QuantityRuleAssignment())->setQuantityRuleId($rule->getId())->setCustomerId($customer->getId())->save();
        }

        $category = $factory->category();
        $taxRule = $factory->taxRule();
        $currency = $factory->currency();
        $references = [];
        $productReferences = [];
        $expected = [];

        for ($written = 0; $written < $length; ++$written) {
            $product = $factory->product($category, $taxRule, $currency);
            $product->setMinQuantity('12.000000')->save();
            $pse = $factory->productSaleElement($product);
            $item = (new QuantityRuleItem())->setQuantityRuleId($rule->getId())->setProductSaleElementsId($pse->getId());
            (new QuantityConstraints(minQuantity: 24.0 + $written))->applyToQuantityRuleItem($item);
            $item->save();
            $productReferences[] = (string) $product->getRef();
            $references[] = (string) $product->getDefaultSaleElements()->getRef();
            $references[] = (string) $pse->getRef();
            $expected[] = 12.0;
            $expected[] = $assigned ? 24.0 + $written : (float) CatalogQuantityRule::ofCatalog($pse)->minQuantity;
        }

        $this->forget();
        ProductTableMap::clearInstancePool();
        ProductI18nTableMap::clearInstancePool();
        ProductSaleElementsTableMap::clearInstancePool();
        ProductPriceTableMap::clearInstancePool();

        $connection = Propel::getServiceContainer()->getConnection();
        $connection->useDebug(true);
        $before = $connection->getQueryCount();

        $response = $this->jsonRequest('GET', $products ? '/api/front/products?'.http_build_query(['ref' => $productReferences]) : '/api/front/product_sale_elements?'.http_build_query(['ref' => $references]), token: $token);

        $queries = $connection->getQueryCount() - $before;
        $connection->useDebug(false);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $read = json_decode((string) $response->getContent(), true);
        $members = $read['hydra:member'] ?? $read['member'] ?? $read;

        if ($products) {
            $members = array_merge(...array_map(static fn (array $product): array => $product['productSaleElements'], $members));
        }

        self::assertEqualsCanonicalizing(
            $expected,
            array_map(static fn (array $member): float => (float) $member['minQuantity'], $members),
            'Each combination reads the line of the customer, a default one without a line the minimum of its product.',
        );

        return $queries;
    }

    private function forget(): void
    {
        static::getContainer()->get(QuantityRuleResolver::class)->reset();
        static::getContainer()->get(CatalogActivityProbe::class)->reset();
    }

    private function ruleOf(Customer $customer, int $productSaleElementsId, string $code, QuantityConstraints $constraints): QuantityRule
    {
        $rule = (new QuantityRule())->setCode($code)->setPriority(10)->setActive(1);
        $rule->save();
        $item = (new QuantityRuleItem())->setQuantityRuleId($rule->getId())->setProductSaleElementsId($productSaleElementsId);
        $constraints->applyToQuantityRuleItem($item);
        $item->save();
        (new QuantityRuleAssignment())->setQuantityRuleId($rule->getId())->setCustomerId($customer->getId())->save();

        return $rule;
    }
}
