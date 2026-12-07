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

use Thelia\Model\QuantityRuleQuery;

final class QuantityRuleApiTest extends QuantityRuleApiTestCase
{
    public function testARuleIsCreatedReadBackUpdatedAndDeleted(): void
    {
        $token = $this->catalogAdminToken();

        $created = $this->decode($this->jsonRequest('POST', '/api/admin/quantity_rules', [
            'code' => 'WHOLESALE',
            'priority' => 10,
            'i18ns' => ['en_US' => ['title' => 'Wholesale'], 'fr_FR' => ['title' => 'Gros']],
        ], $token), 201);

        $row = QuantityRuleQuery::create()->findPk($created['id']);
        self::assertSame('WHOLESALE', $row->getCode());
        self::assertSame(10, $row->getPriority());
        self::assertSame(1, $row->getActive());
        self::assertSame('Gros', $row->setLocale('fr_FR')->getTitle());

        $read = $this->decode($this->jsonRequest('GET', '/api/admin/quantity_rules/'.$created['id'], token: $token));
        self::assertSame('WHOLESALE', $read['code']);
        self::assertSame('Wholesale', $read['i18ns']['en_US']['title']);

        $this->decode($this->jsonRequest('PATCH', '/api/admin/quantity_rules/'.$created['id'], ['priority' => 5, 'active' => false], $token, 'merge-patch+json'));
        $row = QuantityRuleQuery::create()->findPk($created['id']);
        self::assertSame(5, $row->getPriority());
        self::assertSame(0, $row->getActive());

        self::assertSame(204, $this->jsonRequest('DELETE', '/api/admin/quantity_rules/'.$created['id'], token: $token)->getStatusCode());
        self::assertNull(QuantityRuleQuery::create()->findPk($created['id']));
    }

    public function testTheRulesAreFilteredByCode(): void
    {
        $rule = $this->quantityRule();
        $this->quantityRule();

        $body = $this->decode($this->jsonRequest('GET', '/api/admin/quantity_rules?code='.$rule->getCode(), token: $this->catalogAdminToken()));

        self::assertCount(1, $body['member'] ?? $body['hydra:member']);
    }

    public function testADuplicateCodeOrAnInvalidCodeIsRefused(): void
    {
        $rule = $this->quantityRule();
        $token = $this->catalogAdminToken();

        self::assertContains('code', $this->violationPaths($this->jsonRequest('POST', '/api/admin/quantity_rules', ['code' => $rule->getCode()], $token)));
        self::assertContains('code', $this->violationPaths($this->jsonRequest('POST', '/api/admin/quantity_rules', ['code' => 'not valid!'], $token)));
    }

    public function testAProfileWithoutTheProductRightIsRefused(): void
    {
        $rule = $this->quantityRule();
        $token = $this->adminWithoutProductToken();

        self::assertSame(403, $this->jsonRequest('GET', '/api/admin/quantity_rules', token: $token)->getStatusCode());
        self::assertSame(403, $this->jsonRequest('POST', '/api/admin/quantity_rules', ['code' => 'X1'], $token)->getStatusCode());
        self::assertSame(403, $this->jsonRequest('DELETE', '/api/admin/quantity_rules/'.$rule->getId(), token: $token)->getStatusCode());
        self::assertNotNull(QuantityRuleQuery::create()->findPk($rule->getId()));
    }
}
