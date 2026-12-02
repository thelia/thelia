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

use Symfony\Component\HttpFoundation\Response;
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Model\Company;
use Thelia\Model\ProductSaleElements;
use Thelia\Model\QuantityRule;
use Thelia\Test\ApiTestCase;

abstract class QuantityRuleApiTestCase extends ApiTestCase
{
    private static int $sequence = 0;

    protected function quantityRule(): QuantityRule
    {
        $rule = (new QuantityRule())->setCode('QR-'.(++self::$sequence).'-'.bin2hex(random_bytes(3)));
        $rule->setLocale('en_US')->setTitle('Resellers');
        $rule->save();

        return $rule;
    }

    protected function saleElement(): ProductSaleElements
    {
        $factory = $this->createFixtureFactory();

        return $factory->product($factory->category(), $factory->taxRule(), $factory->currency())->getDefaultSaleElements();
    }

    protected function company(): Company
    {
        $company = (new Company())->setName('Acme '.bin2hex(random_bytes(3)));
        $company->save();

        return $company;
    }

    protected function catalogAdminToken(): string
    {
        return $this->authenticateAsAdmin($this->createFixtureFactory()->restrictedAdmin([
            AdminResources::PRODUCT => [AccessManager::VIEW, AccessManager::CREATE, AccessManager::UPDATE, AccessManager::DELETE],
        ]));
    }

    protected function adminWithoutProductToken(): string
    {
        return $this->authenticateAsAdmin($this->createFixtureFactory()->restrictedAdmin([
            AdminResources::PRICING => [AccessManager::VIEW, AccessManager::CREATE, AccessManager::UPDATE, AccessManager::DELETE],
            AdminResources::CUSTOMER_GROUP => [AccessManager::VIEW, AccessManager::CREATE, AccessManager::UPDATE, AccessManager::DELETE],
        ]));
    }

    /**
     * @return array<string, mixed>
     */
    protected function decode(Response $response, int $expectedStatus = 200): array
    {
        self::assertSame($expectedStatus, $response->getStatusCode(), (string) $response->getContent());

        return json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);
    }

    /**
     * @return list<string>
     */
    protected function violationPaths(Response $response): array
    {
        self::assertSame(422, $response->getStatusCode(), (string) $response->getContent());
        $body = json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);

        return array_values(array_map(static fn (array $violation): string => $violation['propertyPath'], $body['violations'] ?? []));
    }
}
