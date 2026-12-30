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

namespace Thelia\Tests\Api\SalesRep;

use PHPUnit\Framework\Attributes\DataProvider;
use Propel\Runtime\Propel;
use Thelia\Api\Bridge\Propel\Extension\SalesRepPortfolioExtension;
use Thelia\Api\Resource\PropelResourceInterface;
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Domain\Sales\Service\SalesRepPortfolioService;
use Thelia\Model\AddressQuery;
use Thelia\Model\Admin;
use Thelia\Model\CatalogRestriction;
use Thelia\Model\CatalogRestrictionQuery;
use Thelia\Model\CountryQuery;
use Thelia\Model\Customer;
use Thelia\Model\Map\AddressTableMap;
use Thelia\Model\Map\OrderTableMap;
use Thelia\Model\OrderQuery;
use Thelia\Model\PriceList;
use Thelia\Model\PriceListAssignment;
use Thelia\Model\PriceListAssignmentQuery;
use Thelia\Model\QuoteQuery;
use Thelia\Model\TagElement;
use Thelia\Model\TagElementQuery;
use Thelia\Tests\Api\Quote\QuoteApiTestCase;

/**
 * A sales representative reaches, through the admin API, the customers of their portfolio and what
 * belongs to them, and nothing of the others: a collection leaves them out, an item and what hangs
 * under it answer 404, a write for a customer out of the portfolio is refused. An administrator not
 * marked a sales representative reaches everything as before.
 */
final class SalesRepPortfolioAdminApiTest extends QuoteApiTestCase
{
    private const array ALL = [AccessManager::VIEW, AccessManager::CREATE, AccessManager::UPDATE, AccessManager::DELETE];

    private Customer $mine;

    private Customer $theirs;

    protected function setUp(): void
    {
        parent::setUp();

        $this->mine = $this->customer();
        $this->theirs = $this->customer();
    }

    public function testASalesRepListsTheCustomersOfTheirPortfolioOnly(): void
    {
        $token = $this->authenticateAsAdmin($this->salesRep());

        self::assertSame([(int) $this->mine->getId()], $this->ids('/api/admin/customers?itemsPerPage=1000', $token));
        self::assertSame(200, $this->jsonRequest('GET', '/api/admin/customers/'.$this->mine->getId(), token: $token)->getStatusCode());
        self::assertSame(404, $this->jsonRequest('GET', '/api/admin/customers/'.$this->theirs->getId(), token: $token)->getStatusCode());
        self::assertSame(404, $this->jsonRequest('PATCH', '/api/admin/customers/'.$this->theirs->getId(), ['firstname' => 'X'], $token, 'merge-patch+json')->getStatusCode());
    }

    public function testTheOrdersOfACustomerOutOfThePortfolioAreOutOfReach(): void
    {
        $mine = $this->fixtures->order($this->mine);
        $theirs = $this->fixtures->order($this->theirs);
        $myLine = $this->fixtures->orderProduct($mine);
        $theirLine = $this->fixtures->orderProduct($theirs);
        $token = $this->authenticateAsAdmin($this->salesRep());

        $orders = $this->ids('/api/admin/orders?itemsPerPage=1000', $token);
        self::assertContains((int) $mine->getId(), $orders);
        self::assertNotContains((int) $theirs->getId(), $orders);
        self::assertSame(404, $this->jsonRequest('GET', '/api/admin/orders/'.$theirs->getId(), token: $token)->getStatusCode());

        $lines = $this->ids('/api/admin/order_products?itemsPerPage=1000', $token);
        self::assertContains((int) $myLine->getId(), $lines);
        self::assertNotContains((int) $theirLine->getId(), $lines);
        self::assertSame(404, $this->jsonRequest('GET', '/api/admin/order_products/'.$theirLine->getId(), token: $token)->getStatusCode());

        self::assertSame(200, $this->jsonRequest('GET', '/api/admin/orders/'.$mine->getId().'/history', token: $token)->getStatusCode());
        self::assertSame(404, $this->jsonRequest('GET', '/api/admin/orders/'.$theirs->getId().'/history', token: $token)->getStatusCode());
        self::assertSame(404, $this->jsonRequest('GET', '/api/admin/orders/'.$theirs->getId().'/payment_transactions', token: $token)->getStatusCode());
    }

    public function testTheQuotesOfACustomerOutOfThePortfolioAreOutOfReach(): void
    {
        $mine = $this->requestedQuote($this->mine)['quote'];
        $theirs = $this->requestedQuote($this->theirs)['quote'];
        $token = $this->authenticateAsAdmin($this->salesRep());

        self::assertSame([(int) $mine->getId()], $this->ids('/api/admin/quotes?itemsPerPage=1000', $token));
        self::assertSame(200, $this->jsonRequest('GET', '/api/admin/quotes/'.$mine->getId(), token: $token)->getStatusCode());
        self::assertSame(404, $this->jsonRequest('GET', '/api/admin/quotes/'.$theirs->getId(), token: $token)->getStatusCode());
        self::assertSame(200, $this->jsonRequest('GET', '/api/admin/quotes/'.$mine->getId().'/revisions', token: $token)->getStatusCode());
        self::assertSame(404, $this->jsonRequest('GET', '/api/admin/quotes/'.$theirs->getId().'/revisions', token: $token)->getStatusCode());
        self::assertSame(404, $this->jsonRequest('GET', '/api/admin/quotes/'.$theirs->getId().'/revisions/1/items', token: $token)->getStatusCode());
    }

    public function testAnAdministratorNotMarkedASalesRepSeesEverything(): void
    {
        $order = $this->fixtures->order($this->theirs);
        $quote = $this->requestedQuote($this->theirs)['quote'];
        $token = $this->authenticateAsAdmin($this->profiledAdmin());

        self::assertContains((int) $this->theirs->getId(), $this->ids('/api/admin/customers?itemsPerPage=1000', $token));
        self::assertContains((int) $this->mine->getId(), $this->ids('/api/admin/customers?itemsPerPage=1000', $token));
        self::assertSame(200, $this->jsonRequest('GET', '/api/admin/orders/'.$order->getId(), token: $token)->getStatusCode());
        self::assertSame(200, $this->jsonRequest('GET', '/api/admin/orders/'.$order->getId().'/history', token: $token)->getStatusCode());
        self::assertSame(200, $this->jsonRequest('GET', '/api/admin/quotes/'.$quote->getId().'/revisions', token: $token)->getStatusCode());
    }

    public function testASalesRepCannotCreateForACustomerOutOfThePortfolio(): void
    {
        $token = $this->authenticateAsAdmin($this->salesRep());

        $refused = $this->jsonRequest('POST', '/api/admin/quotes', ['customerId' => $this->theirs->getId()], $token, 'json');
        self::assertSame(422, $refused->getStatusCode());
        self::assertSame(0, QuoteQuery::create()->filterByCustomerId($this->theirs->getId())->count());

        self::assertSame(201, $this->jsonRequest('POST', '/api/admin/quotes', ['customerId' => $this->mine->getId()], $token, 'json')->getStatusCode());

        $country = CountryQuery::create()->findOneByIsoalpha3('FRA');
        self::assertNotNull($country);
        $address = static fn (Customer $customer): array => [
            'label' => 'Home',
            'firstname' => 'John',
            'lastname' => 'Doe',
            'address1' => '1 Main Street',
            'address2' => '',
            'address3' => '',
            'city' => 'Springfield',
            'zipcode' => '12345',
            'country' => '/api/admin/countries/'.$country->getId(),
            'customer' => '/api/admin/customers/'.$customer->getId(),
            'customerTitle' => '/api/admin/customer_titles/'.$customer->getTitleId(),
        ];

        // The customer is out of reach before any check of the write: their IRI resolves to
        // nothing, the answer an unknown customer gets.
        self::assertSame(400, $this->jsonRequest('POST', '/api/admin/addresses', $address($this->theirs), $token)->getStatusCode());
        self::assertSame(0, AddressQuery::create()->filterByCustomerId($this->theirs->getId())->filterByLabel('Home')->count());
        self::assertSame(201, $this->jsonRequest('POST', '/api/admin/addresses', $address($this->mine), $token)->getStatusCode());
    }

    public function testASalesRepCannotWriteTheAddressOfAnotherCustomerThroughTheirOwn(): void
    {
        $address = $this->fixtures->address($this->theirs);
        $country = CountryQuery::create()->findOneByIsoalpha3('FRA');
        self::assertNotNull($country);
        $body = static fn (?int $id): array => ['addresses' => [array_filter(['id' => $id]) + [
            'label' => 'Moved',
            'firstname' => 'John',
            'lastname' => 'Doe',
            'address1' => '1 Main Street',
            'city' => 'Springfield',
            'zipcode' => '12345',
            'country' => '/api/admin/countries/'.$country->getId(),
            'customerTitle' => '/api/admin/customer_titles/'.$address->getTitleId(),
        ]]];
        $token = $this->authenticateAsAdmin($this->salesRep());
        $uri = '/api/admin/customers/'.$this->mine->getId();

        self::assertSame(400, $this->jsonRequest('PATCH', $uri, $body((int) $address->getId()), $token, 'merge-patch+json')->getStatusCode());
        AddressTableMap::clearInstancePool();
        $stored = AddressQuery::create()->findPk($address->getId());
        self::assertSame($this->theirs->getId(), $stored?->getCustomerId());
        self::assertNotSame('Moved', $stored->getLabel());

        $own = $this->fixtures->address($this->mine);
        $accepted = $this->jsonRequest('PATCH', $uri, $body((int) $own->getId()), $token, 'merge-patch+json');
        self::assertSame(200, $accepted->getStatusCode(), (string) $accepted->getContent());
        AddressTableMap::clearInstancePool();
        self::assertSame('Moved', AddressQuery::create()->findPk($own->getId())?->getLabel());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function relationsOfAnOrder(): iterable
    {
        yield 'its customer' => ['customer'];
        yield 'its invoice address' => ['invoiceOrderAddress'];
        yield 'its delivery address' => ['deliveryOrderAddress'];
    }

    #[DataProvider('relationsOfAnOrder')]
    public function testAnOrderIsNotTiedToWhatIsOutOfThePortfolio(string $relation): void
    {
        $order = $this->fixtures->order($this->mine);
        $this->fixtures->orderProduct($order);
        $foreign = $this->fixtures->order($this->theirs);
        $id = match ($relation) {
            'customer' => (int) $this->theirs->getId(),
            'invoiceOrderAddress' => (int) $foreign->getInvoiceOrderAddressId(),
            'deliveryOrderAddress' => (int) $foreign->getDeliveryOrderAddressId(),
        };

        $response = $this->jsonRequest('PATCH', '/api/admin/orders/'.$order->getId(), [$relation => ['id' => $id]], $this->authenticateAsAdmin($this->salesRep()), 'merge-patch+json');

        self::assertSame(400, $response->getStatusCode(), (string) $response->getContent());
        OrderTableMap::clearInstancePool();
        $stored = OrderQuery::create()->findPk($order->getId());
        self::assertSame(
            [$this->mine->getId(), $order->getInvoiceOrderAddressId(), $order->getDeliveryOrderAddressId()],
            [$stored?->getCustomerId(), $stored?->getInvoiceOrderAddressId(), $stored?->getDeliveryOrderAddressId()],
        );
    }

    public function testThePriceListsAndAssortmentOfACustomerOutOfThePortfolioAreOutOfReach(): void
    {
        $list = (new PriceList())->setCode('portfolio-list')->setCurrencyId($this->createFixtureFactory()->currency()->getId());
        $list->save($this->getPropelConnection());
        $category = $this->createFixtureFactory()->category();
        $group = $this->createFixtureFactory()->customerGroup();
        $rows = ['price_list_assignments' => [], 'catalog_restrictions' => []];

        foreach (['mine' => $this->mine->getId(), 'theirs' => $this->theirs->getId(), 'group' => null] as $whose => $customerId) {
            $assignment = (new PriceListAssignment())->setPriceListId($list->getId())->setCustomerId($customerId)->setCustomerGroupId(null === $customerId ? $group->getId() : null);
            $assignment->save($this->getPropelConnection());
            $rule = (new CatalogRestriction())->setCategoryId($category->getId())->setMode('deny')->setCustomerId($customerId)->setCustomerGroupId(null === $customerId ? $group->getId() : null);
            $rule->save($this->getPropelConnection());
            $rows['price_list_assignments'][$whose] = (int) $assignment->getId();
            $rows['catalog_restrictions'][$whose] = (int) $rule->getId();
        }

        $token = $this->authenticateAsAdmin($this->salesRep());

        foreach ($rows as $resource => $ids) {
            $listed = $this->ids('/api/admin/'.$resource.'?itemsPerPage=1000', $token);
            self::assertContains($ids['mine'], $listed, $resource);
            self::assertContains($ids['group'], $listed, $resource);
            self::assertNotContains($ids['theirs'], $listed, $resource);
            self::assertSame(200, $this->jsonRequest('GET', '/api/admin/'.$resource.'/'.$ids['group'], token: $token)->getStatusCode(), $resource);
            self::assertSame(404, $this->jsonRequest('GET', '/api/admin/'.$resource.'/'.$ids['theirs'], token: $token)->getStatusCode(), $resource);
            self::assertSame(404, $this->jsonRequest('DELETE', '/api/admin/'.$resource.'/'.$ids['theirs'], token: $token)->getStatusCode(), $resource);

            $toMine = ['customer' => '/api/admin/customers/'.$this->mine->getId()];
            $toTheirs = ['customer' => '/api/admin/customers/'.$this->theirs->getId()];
            self::assertSame(404, $this->jsonRequest('PATCH', '/api/admin/'.$resource.'/'.$ids['theirs'], $toMine, $token, 'merge-patch+json')->getStatusCode(), $resource);
            self::assertSame(400, $this->jsonRequest('PATCH', '/api/admin/'.$resource.'/'.$ids['mine'], $toTheirs, $token, 'merge-patch+json')->getStatusCode(), $resource);
            self::assertSame(400, $this->jsonRequest('POST', '/api/admin/'.$resource, $toTheirs + ['priceList' => '/api/admin/price_lists/'.$list->getId(), 'category' => '/api/admin/categories/'.$category->getId(), 'mode' => 'deny'], $token)->getStatusCode(), $resource);
            self::assertSame(204, $this->jsonRequest('DELETE', '/api/admin/'.$resource.'/'.$ids['mine'], token: $token)->getStatusCode(), $resource);
        }

        self::assertTrue(PriceListAssignmentQuery::create()->filterById($rows['price_list_assignments']['theirs'])->exists());
        self::assertTrue(CatalogRestrictionQuery::create()->filterById($rows['catalog_restrictions']['theirs'])->exists());
    }

    public function testTheTagsOfACustomerOutOfThePortfolioAreOutOfReach(): void
    {
        $factory = $this->createFixtureFactory();
        $tag = $factory->tag();
        $theirs = (int) $factory->tagElement($tag, TagElement::ELEMENT_KEY_CUSTOMER, (int) $this->theirs->getId())->getId();
        $mine = (int) $factory->tagElement($tag, TagElement::ELEMENT_KEY_CUSTOMER, (int) $this->mine->getId())->getId();
        $other = (int) $factory->tagElement($tag, 'product', (int) $this->theirs->getId())->getId();
        $token = $this->authenticateAsAdmin($this->salesRep());

        $listed = $this->ids('/api/admin/tag-elements?itemsPerPage=1000', $token);
        self::assertContains($mine, $listed);
        self::assertContains($other, $listed);
        self::assertNotContains($theirs, $listed);
        self::assertSame(404, $this->jsonRequest('GET', '/api/admin/tag-elements/'.$theirs, token: $token)->getStatusCode());
        self::assertSame(404, $this->jsonRequest('DELETE', '/api/admin/tag-elements/'.$theirs, token: $token)->getStatusCode());
        self::assertTrue(TagElementQuery::create()->filterById($theirs)->exists());

        $second = '/api/admin/tags/'.$factory->tag()->getId();
        $refused = $this->jsonRequest('POST', '/api/admin/tag-elements', ['tag' => $second, 'elementKey' => TagElement::ELEMENT_KEY_CUSTOMER, 'elementId' => $this->theirs->getId()], $token);
        self::assertSame(404, $refused->getStatusCode(), (string) $refused->getContent());

        // The column reads an accented letter as the plain one: this key names a customer too.
        $disguised = $this->jsonRequest('POST', '/api/admin/tag-elements', ['tag' => $second, 'elementKey' => 'customér', 'elementId' => $this->theirs->getId()], $token);
        self::assertSame(404, $disguised->getStatusCode(), (string) $disguised->getContent());

        $accepted = $this->jsonRequest('POST', '/api/admin/tag-elements', ['tag' => $second, 'elementKey' => TagElement::ELEMENT_KEY_CUSTOMER, 'elementId' => $this->mine->getId()], $token);
        self::assertSame(201, $accepted->getStatusCode(), (string) $accepted->getContent());
    }

    public function testTheCustomerASalesRepCreatesJoinsTheirPortfolio(): void
    {
        $title = $this->createFixtureFactory()->customerTitle();
        $token = $this->authenticateAsAdmin($this->salesRep());

        $created = $this->jsonRequest('POST', '/api/admin/customers', [
            'customerTitle' => '/api/admin/customer_titles/'.$title->getId(),
            'firstname' => 'Jane',
            'lastname' => 'Doe',
            'email' => 'portfolio-newcomer@example.com',
            'password' => 'Admin-password-1!',
        ], $token);

        self::assertSame(201, $created->getStatusCode(), (string) $created->getContent());
        $id = json_decode((string) $created->getContent(), true)['id'];
        self::assertSame(200, $this->jsonRequest('GET', '/api/admin/customers/'.$id, token: $token)->getStatusCode());
    }

    public function testEveryResourceNamingACustomerIsBoundedToThePortfolio(): void
    {
        $bounded = [];

        foreach ((new \ReflectionClass(SalesRepPortfolioExtension::class))->getConstants() as $constant) {
            if (\is_array($constant)) {
                $bounded = [...$bounded, ...array_keys($constant)];
            }
        }

        $unbounded = [];

        foreach (glob(\dirname((new \ReflectionClass(Customer::class))->getFileName(), 3).'/Api/Resource/*.php') ?: [] as $file) {
            $class = 'Thelia\\Api\\Resource\\'.basename($file, '.php');
            $tableMap = is_subclass_of($class, PropelResourceInterface::class) ? $class::getPropelRelatedTableMap() : null;

            if (null === $tableMap || !str_contains((string) file_get_contents($file), "'/admin/")) {
                continue;
            }

            if (Propel::getServiceContainer()->getDatabaseMap('TheliaMain')->addTableFromMapClass($tableMap::class)->hasColumn('customer_id') && !\in_array($class, $bounded, true)) {
                $unbounded[] = $class;
            }
        }

        self::assertSame([], $unbounded);
    }

    private function profiledAdmin(): Admin
    {
        return $this->fixtures->restrictedAdmin([
            AdminResources::CUSTOMER => self::ALL,
            AdminResources::ADDRESS => self::ALL,
            AdminResources::ORDER => self::ALL,
            AdminResources::QUOTE => self::ALL,
            AdminResources::PRICING => self::ALL,
        ]);
    }

    private function salesRep(): Admin
    {
        $admin = $this->profiledAdmin();
        $admin->setIsSalesRep(1)->save($this->getPropelConnection());
        $this->getService(SalesRepPortfolioService::class)->assignCustomers((int) $admin->getId(), [(int) $this->mine->getId()]);

        return $admin;
    }

    /**
     * @return list<int> the ids of the members of a collection
     */
    private function ids(string $uri, string $token): array
    {
        $response = $this->jsonRequest('GET', $uri, token: $token);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());

        return $this->memberIds($response);
    }
}
