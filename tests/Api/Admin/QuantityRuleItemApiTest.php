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

use Thelia\Model\QuantityRuleItemQuery;

final class QuantityRuleItemApiTest extends QuantityRuleApiTestCase
{
    public function testALineOnACombinationIsCreatedReadBackAndUpdated(): void
    {
        $rule = $this->quantityRule();
        $pse = $this->saleElement();
        $token = $this->catalogAdminToken();

        $created = $this->decode($this->jsonRequest('POST', '/api/admin/quantity_rule_items', [
            'quantityRule' => '/api/admin/quantity_rules/'.$rule->getId(),
            'productSaleElements' => '/api/admin/product_sale_elements/'.$pse->getId(),
            'minQuantity' => 6,
            'quantityStep' => 6,
            'maxQuantity' => 60,
            'packagingQuantity' => 6,
            'packagingCode' => 'box',
        ], $token), 201);

        $row = QuantityRuleItemQuery::create()->findPk($created['id']);
        self::assertSame($rule->getId(), $row->getQuantityRuleId());
        self::assertSame($pse->getId(), $row->getProductSaleElementsId());
        self::assertNull($row->getProductId());
        self::assertSame('6.000000', $row->getMinQuantity());
        self::assertSame('60.000000', $row->getMaxQuantity());
        self::assertSame('box', $row->getPackagingCode());

        $read = $this->decode($this->jsonRequest('GET', '/api/admin/quantity_rule_items/'.$created['id'], token: $token));
        self::assertEquals(6, $read['minQuantity']);
        self::assertEquals(60, $read['maxQuantity']);
        self::assertSame('box', $read['packagingCode']);
        self::assertStringEndsWith('/quantity_rules/'.$rule->getId(), $read['quantityRule']);
        self::assertStringEndsWith('/product_sale_elements/'.$pse->getId(), $read['productSaleElements']);
        self::assertArrayNotHasKey('product', $read);

        $this->decode($this->jsonRequest('PATCH', '/api/admin/quantity_rule_items/'.$created['id'], ['maxQuantity' => 120], $token, 'merge-patch+json'));
        self::assertSame('120.000000', QuantityRuleItemQuery::create()->findPk($created['id'])->getMaxQuantity());

        self::assertSame(204, $this->jsonRequest('DELETE', '/api/admin/quantity_rule_items/'.$created['id'], token: $token)->getStatusCode());
        self::assertNull(QuantityRuleItemQuery::create()->findPk($created['id']));
    }

    public function testALineOnAProductIsCreatedReadBackAndFiltered(): void
    {
        $rule = $this->quantityRule();
        $product = $this->saleElement()->getProduct();
        $token = $this->catalogAdminToken();

        $created = $this->decode($this->jsonRequest('POST', '/api/admin/quantity_rule_items', [
            'quantityRule' => '/api/admin/quantity_rules/'.$rule->getId(),
            'product' => '/api/admin/products/'.$product->getId(),
            'minQuantity' => 2,
        ], $token), 201);

        $row = QuantityRuleItemQuery::create()->findPk($created['id']);
        self::assertSame($product->getId(), $row->getProductId());
        self::assertNull($row->getProductSaleElementsId());
        self::assertNull($row->getQuantityStep());

        $read = $this->decode($this->jsonRequest('GET', '/api/admin/quantity_rule_items/'.$created['id'], token: $token));
        self::assertStringEndsWith('/products/'.$product->getId(), $read['product']);

        $byRule = $this->decode($this->jsonRequest('GET', '/api/admin/quantity_rule_items?quantityRule.id='.$rule->getId(), token: $token));
        self::assertCount(1, $byRule['member'] ?? $byRule['hydra:member']);
        $byProduct = $this->decode($this->jsonRequest('GET', '/api/admin/quantity_rule_items?product.id='.$product->getId(), token: $token));
        self::assertCount(1, $byProduct['member'] ?? $byProduct['hydra:member']);
        $byOtherProduct = $this->decode($this->jsonRequest('GET', '/api/admin/quantity_rule_items?product.id=0', token: $token));
        self::assertCount(0, $byOtherProduct['member'] ?? $byOtherProduct['hydra:member']);
    }

    public function testALineWithBothTargetsOrNoneIsRefused(): void
    {
        $rule = $this->quantityRule();
        $pse = $this->saleElement();
        $token = $this->catalogAdminToken();
        $base = ['quantityRule' => '/api/admin/quantity_rules/'.$rule->getId(), 'minQuantity' => 2];

        $both = $this->jsonRequest('POST', '/api/admin/quantity_rule_items', $base + [
            'product' => '/api/admin/products/'.$pse->getProduct()->getId(),
            'productSaleElements' => '/api/admin/product_sale_elements/'.$pse->getId(),
        ], $token);
        self::assertContains('productSaleElements', $this->violationPaths($both));

        $none = $this->jsonRequest('POST', '/api/admin/quantity_rule_items', $base, $token);
        self::assertContains('product', $this->violationPaths($none));

        self::assertSame(0, QuantityRuleItemQuery::create()->filterByQuantityRuleId($rule->getId())->count());
    }

    public function testAMaximumBelowTheSmallestQuantityIsRefused(): void
    {
        $rule = $this->quantityRule();
        $pse = $this->saleElement();

        $response = $this->jsonRequest('POST', '/api/admin/quantity_rule_items', [
            'quantityRule' => '/api/admin/quantity_rules/'.$rule->getId(),
            'productSaleElements' => '/api/admin/product_sale_elements/'.$pse->getId(),
            'minQuantity' => 10,
            'quantityStep' => 5,
            'maxQuantity' => 4,
        ], $this->catalogAdminToken());

        self::assertContains('maxQuantity', $this->violationPaths($response));
        self::assertSame(0, QuantityRuleItemQuery::create()->filterByQuantityRuleId($rule->getId())->count());
    }

    public function testAMaximumAloneIsMeasuredAgainstTheMinimumTheCombinationInheritsFromItsProduct(): void
    {
        $rule = $this->quantityRule();
        $pse = $this->saleElement();
        $product = $pse->getProduct();
        $product->setMinQuantity('12')->setQuantityStep('6')->save();

        foreach (['product' => '/api/admin/products/'.$product->getId(), 'productSaleElements' => '/api/admin/product_sale_elements/'.$pse->getId()] as $target => $iri) {
            $response = $this->jsonRequest('POST', '/api/admin/quantity_rule_items', [
                'quantityRule' => '/api/admin/quantity_rules/'.$rule->getId(),
                $target => $iri,
                'maxQuantity' => 8,
            ], $this->catalogAdminToken());

            self::assertContains('maxQuantity', $this->violationPaths($response), $target);
        }

        self::assertSame(0, QuantityRuleItemQuery::create()->filterByQuantityRuleId($rule->getId())->count());

        $this->decode($this->jsonRequest('POST', '/api/admin/quantity_rule_items', [
            'quantityRule' => '/api/admin/quantity_rules/'.$rule->getId(),
            'productSaleElements' => '/api/admin/product_sale_elements/'.$pse->getId(),
            'maxQuantity' => 18,
        ], $this->catalogAdminToken()), 201);
    }

    public function testAnUnknownPackagingCodeOrANonPositiveValueIsRefused(): void
    {
        $rule = $this->quantityRule();
        $pse = $this->saleElement();
        $token = $this->catalogAdminToken();
        $base = ['quantityRule' => '/api/admin/quantity_rules/'.$rule->getId(), 'productSaleElements' => '/api/admin/product_sale_elements/'.$pse->getId()];

        self::assertContains('packagingCode', $this->violationPaths($this->jsonRequest('POST', '/api/admin/quantity_rule_items', $base + ['packagingCode' => 'barrel'], $token)));
        self::assertContains('minQuantity', $this->violationPaths($this->jsonRequest('POST', '/api/admin/quantity_rule_items', $base + ['minQuantity' => 0], $token)));
        self::assertContains('quantityStep', $this->violationPaths($this->jsonRequest('POST', '/api/admin/quantity_rule_items', $base + ['quantityStep' => -1], $token)));
    }

    public function testASecondLineOnTheSameCombinationIsRefused(): void
    {
        $rule = $this->quantityRule();
        $pse = $this->saleElement();
        $token = $this->catalogAdminToken();
        $payload = ['quantityRule' => '/api/admin/quantity_rules/'.$rule->getId(), 'productSaleElements' => '/api/admin/product_sale_elements/'.$pse->getId(), 'minQuantity' => 2];
        $this->decode($this->jsonRequest('POST', '/api/admin/quantity_rule_items', $payload, $token), 201);

        self::assertContains('productSaleElements', $this->violationPaths($this->jsonRequest('POST', '/api/admin/quantity_rule_items', $payload, $token)));
        self::assertSame(1, QuantityRuleItemQuery::create()->filterByQuantityRuleId($rule->getId())->count());
    }

    public function testAProfileWithoutTheProductRightIsRefused(): void
    {
        $rule = $this->quantityRule();
        $pse = $this->saleElement();
        $token = $this->adminWithoutProductToken();
        $payload = ['quantityRule' => '/api/admin/quantity_rules/'.$rule->getId(), 'productSaleElements' => '/api/admin/product_sale_elements/'.$pse->getId()];

        self::assertSame(403, $this->jsonRequest('GET', '/api/admin/quantity_rule_items', token: $token)->getStatusCode());
        self::assertSame(403, $this->jsonRequest('POST', '/api/admin/quantity_rule_items', $payload, $token)->getStatusCode());
        self::assertSame(0, QuantityRuleItemQuery::create()->filterByQuantityRuleId($rule->getId())->count());
    }
}
