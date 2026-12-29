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

namespace Thelia\Tests\Api\Filter;

use Thelia\Domain\Company\CompanyFacade;
use Thelia\Domain\Company\CompanyRoleCode;
use Thelia\Domain\Purchasing\SupplierOrder\SupplierOrderService;
use Thelia\Model\Company;
use Thelia\Tests\Api\Quote\QuoteApiTestCase;
use Thelia\Tests\Integration\Domain\Purchasing\PurchasingFixtures;

/**
 * The collections that filter on a supplier or a customer by id also take the relation form the
 * other resources publish, so that one name is never silently ignored.
 */
final class RelationFilterAliasApiTest extends QuoteApiTestCase
{
    use PurchasingFixtures;

    public function testTheSupplierAndCustomerAreFilteredUnderBothNames(): void
    {
        $service = $this->getService(SupplierOrderService::class);
        $supplier = $this->supplier();
        $mine = (int) $service->createDraft($supplier->getId())->getId();
        $service->createDraft($this->supplier()->getId());

        $buyer = $this->customer();
        $quote = (int) $this->requestedQuote($buyer)['quote']->getId();
        $this->requestedQuote();

        $company = (new Company())->setName('Alias');
        $company->save($this->getPropelConnection());
        $facade = $this->getService(CompanyFacade::class);
        $account = (int) $facade->attach($company, $buyer, CompanyRoleCode::BUYER, null, null, null)->getId();
        $facade->attach($company, $this->customer(), CompanyRoleCode::BUYER, null, null, null);

        $token = $this->authenticateAsAdmin();
        $expected = [
            'supplier_orders?supplierId='.$supplier->getId() => [$mine],
            'supplier_orders?supplier.id='.$supplier->getId() => [$mine],
            'quotes?customerId='.$buyer->getId() => [$quote],
            'quotes?customer.id='.$buyer->getId() => [$quote],
            'company_customers?customerId='.$buyer->getId() => [$account],
            'company_customers?customer.id='.$buyer->getId() => [$account],
        ];

        foreach ($expected as $query => $ids) {
            $response = $this->jsonRequest('GET', '/api/admin/'.$query, token: $token);
            self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
            self::assertSame($ids, $this->memberIds($response), $query);
        }
    }
}
