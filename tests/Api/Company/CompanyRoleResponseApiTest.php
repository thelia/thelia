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

namespace Thelia\Tests\Api\Company;

/**
 * A written role is answered with the titles that were stored.
 */
final class CompanyRoleResponseApiTest extends CompanyApiTestCase
{
    public function testTheTitlesOfARoleComeBackFromItsCreationAndItsChange(): void
    {
        $token = $this->authenticateAsAdmin();

        $created = $this->jsonRequest('POST', '/api/admin/company_roles', [
            'code' => 'titled',
            'permissions' => ['order.place'],
            'i18ns' => ['en_US' => ['title' => 'Purchaser'], 'fr_FR' => ['title' => 'Acheteur']],
        ], $token);

        self::assertSame(201, $created->getStatusCode(), (string) $created->getContent());
        self::assertSame('Purchaser', $this->body($created)['i18ns']['en_US']['title'] ?? null);
        self::assertSame('Acheteur', $this->body($created)['i18ns']['fr_FR']['title'] ?? null);

        $patched = $this->jsonRequest('PATCH', '/api/admin/company_roles/'.$this->body($created)['id'], ['i18ns' => ['en_US' => ['title' => 'Buyer in chief']]], $token, 'merge-patch+json');

        self::assertSame('Buyer in chief', $this->body($patched)['i18ns']['en_US']['title'] ?? null);
    }
}
