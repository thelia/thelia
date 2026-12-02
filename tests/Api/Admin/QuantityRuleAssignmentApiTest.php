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

use Thelia\Model\QuantityRuleAssignmentQuery;

final class QuantityRuleAssignmentApiTest extends QuantityRuleApiTestCase
{
    public function testARuleIsAssignedToAGroupACustomerAndACompany(): void
    {
        $factory = $this->createFixtureFactory();
        $rule = $this->quantityRule();
        $group = $factory->customerGroup();
        $customer = $factory->customer($factory->customerTitle());
        $company = $this->company();
        $token = $this->catalogAdminToken();
        $ruleIri = '/api/admin/quantity_rules/'.$rule->getId();

        $byGroup = $this->decode($this->jsonRequest('POST', '/api/admin/quantity_rule_assignments', ['quantityRule' => $ruleIri, 'customerGroup' => '/api/admin/customer_groups/'.$group->getId()], $token), 201);
        $byCustomer = $this->decode($this->jsonRequest('POST', '/api/admin/quantity_rule_assignments', ['quantityRule' => $ruleIri, 'customer' => '/api/admin/customers/'.$customer->getId()], $token), 201);
        $byCompany = $this->decode($this->jsonRequest('POST', '/api/admin/quantity_rule_assignments', ['quantityRule' => $ruleIri, 'company' => '/api/admin/companies/'.$company->getId()], $token), 201);

        $groupRow = QuantityRuleAssignmentQuery::create()->findPk($byGroup['id']);
        self::assertSame($group->getId(), $groupRow->getCustomerGroupId());
        self::assertNull($groupRow->getCustomerId());
        self::assertNull($groupRow->getCompanyId());
        self::assertSame($customer->getId(), QuantityRuleAssignmentQuery::create()->findPk($byCustomer['id'])->getCustomerId());
        self::assertSame($company->getId(), QuantityRuleAssignmentQuery::create()->findPk($byCompany['id'])->getCompanyId());

        $read = $this->decode($this->jsonRequest('GET', '/api/admin/quantity_rule_assignments/'.$byCompany['id'], token: $token));
        self::assertStringEndsWith('/companies/'.$company->getId(), $read['company']);
        self::assertStringEndsWith($ruleIri, $read['quantityRule']);
        self::assertArrayNotHasKey('customer', $read);

        $byFilter = $this->decode($this->jsonRequest('GET', '/api/admin/quantity_rule_assignments?company.id='.$company->getId(), token: $token));
        self::assertCount(1, $byFilter['member'] ?? $byFilter['hydra:member']);

        self::assertSame(204, $this->jsonRequest('DELETE', '/api/admin/quantity_rule_assignments/'.$byGroup['id'], token: $token)->getStatusCode());
        self::assertNull(QuantityRuleAssignmentQuery::create()->findPk($byGroup['id']));
    }

    public function testAnAssignmentToTwoTargetsOrToNobodyIsRefused(): void
    {
        $factory = $this->createFixtureFactory();
        $rule = $this->quantityRule();
        $group = $factory->customerGroup();
        $company = $this->company();
        $token = $this->catalogAdminToken();
        $ruleIri = '/api/admin/quantity_rules/'.$rule->getId();

        $two = $this->jsonRequest('POST', '/api/admin/quantity_rule_assignments', [
            'quantityRule' => $ruleIri,
            'customerGroup' => '/api/admin/customer_groups/'.$group->getId(),
            'company' => '/api/admin/companies/'.$company->getId(),
        ], $token);
        self::assertContains('company', $this->violationPaths($two));

        $nobody = $this->jsonRequest('POST', '/api/admin/quantity_rule_assignments', ['quantityRule' => $ruleIri], $token);
        self::assertContains('customerGroup', $this->violationPaths($nobody));

        self::assertSame(0, QuantityRuleAssignmentQuery::create()->filterByQuantityRuleId($rule->getId())->count());
    }

    public function testASecondAssignmentToTheSameCompanyIsRefused(): void
    {
        $rule = $this->quantityRule();
        $company = $this->company();
        $token = $this->catalogAdminToken();
        $payload = ['quantityRule' => '/api/admin/quantity_rules/'.$rule->getId(), 'company' => '/api/admin/companies/'.$company->getId()];
        $this->decode($this->jsonRequest('POST', '/api/admin/quantity_rule_assignments', $payload, $token), 201);

        self::assertContains('company', $this->violationPaths($this->jsonRequest('POST', '/api/admin/quantity_rule_assignments', $payload, $token)));
        self::assertSame(1, QuantityRuleAssignmentQuery::create()->filterByQuantityRuleId($rule->getId())->count());
    }

    public function testAProfileWithoutTheProductRightIsRefused(): void
    {
        $factory = $this->createFixtureFactory();
        $rule = $this->quantityRule();
        $group = $factory->customerGroup();
        $token = $this->adminWithoutProductToken();
        $payload = ['quantityRule' => '/api/admin/quantity_rules/'.$rule->getId(), 'customerGroup' => '/api/admin/customer_groups/'.$group->getId()];

        self::assertSame(403, $this->jsonRequest('GET', '/api/admin/quantity_rule_assignments', token: $token)->getStatusCode());
        self::assertSame(403, $this->jsonRequest('POST', '/api/admin/quantity_rule_assignments', $payload, $token)->getStatusCode());
        self::assertSame(0, QuantityRuleAssignmentQuery::create()->filterByQuantityRuleId($rule->getId())->count());
    }
}
