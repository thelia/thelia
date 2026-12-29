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

use Thelia\Model\Country;
use Thelia\Model\CountryQuery;
use Thelia\Model\StateQuery;
use Thelia\Test\ApiTestCase;

final class CountryStateCreationApiTest extends ApiTestCase
{
    public function testACountryIsCreated(): void
    {
        $response = $this->jsonRequest('POST', '/api/admin/countries', [
            'visible' => true,
            'isocode' => '999',
            'isoalpha2' => 'QZ',
            'isoalpha3' => 'QZZ',
            'hasStates' => false,
            'needZipCode' => false,
            'i18ns' => ['en_US' => ['title' => 'Nowhere']],
        ], $this->authenticateAsAdmin());

        self::assertSame(201, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame(1, CountryQuery::create()->filterByIsoalpha3('QZZ')->count());
    }

    public function testAStateIsCreated(): void
    {
        $country = CountryQuery::create()->orderById()->findOne();
        self::assertInstanceOf(Country::class, $country);

        $response = $this->jsonRequest('POST', '/api/admin/states', [
            'visible' => true,
            'isocode' => 'QZ',
            'country' => '/api/admin/countries/'.$country->getId(),
            'i18ns' => ['en_US' => ['title' => 'Nowhere County']],
        ], $this->authenticateAsAdmin());

        self::assertSame(201, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame(1, StateQuery::create()->filterByIsocode('QZ')->filterByCountryId($country->getId())->count());
    }
}
