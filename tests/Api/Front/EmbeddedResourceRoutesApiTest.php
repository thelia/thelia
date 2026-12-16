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

use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Thelia\Api\Resource\DeliveryPickupLocation;
use Thelia\Api\Resource\PickupLocationAddress;
use Thelia\Core\Event\Delivery\PickupLocationEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Model\Template;
use Thelia\Test\ApiTestCase;

/**
 * `FilterValue` and `PickupLocationAddress` only exist inside other resources (the facets of
 * `/api/front/tfilters`, the address of a pickup location). They have no provider, so the routes
 * the API generates for them answer 404 for every caller: the documentation must not list them.
 *
 * The output in which they are embedded is public and stays as it is.
 */
final class EmbeddedResourceRoutesApiTest extends ApiTestCase
{
    private const ABSENT_PATHS = [
        '/api/filter_values',
        '/api/filter_values/{id}',
        '/api/pickup_location_addresses',
        '/api/pickup_location_addresses/{id}',
    ];

    private ?\Closure $pickupListener = null;

    private int $categoryId;

    protected function setUp(): void
    {
        parent::setUp();

        $connection = $this->getPropelConnection();
        $factory = $this->createFixtureFactory();

        $template = new Template();
        $template->setLocale('en_US');
        $template->setName('Embedded output template');
        $template->save($connection);

        $category = $factory->category();
        $category->setDefaultTemplateId($template->getId())->save($connection);
        $factory->product($category, $factory->taxRule(), $factory->currency(), ['ref' => 'EMBEDDED-STOCKED', 'baseQuantity' => 5]);
        $this->categoryId = (int) $category->getId();
    }

    protected function tearDown(): void
    {
        if (null !== $this->pickupListener) {
            $this->getService(EventDispatcherInterface::class)->removeListener(TheliaEvents::MODULE_DELIVERY_GET_PICKUP_LOCATIONS, $this->pickupListener);
        }

        parent::tearDown();
    }

    public function testTheValuesOfAFacetAreEmbeddedAsLinkedDataWithTheirIri(): void
    {
        $values = $this->availabilityValues('jsonld');

        self::assertSame([
            ['@id' => '/api/filter_values/1', '@type' => 'FilterValue', 'id' => 1, 'title' => 'In stock', 'count' => 1],
        ], $values);
    }

    public function testTheValuesOfAFacetAreEmbeddedAsPlainJson(): void
    {
        self::assertSame([
            ['id' => 1, 'title' => 'In stock', 'count' => 1],
        ], $this->availabilityValues('json'));
    }

    public function testTheAddressOfAPickupLocationIsEmbeddedAsLinkedData(): void
    {
        $address = $this->pickupLocation('jsonld')['address'];

        self::assertSame(['@id' => '/api/pickup_location_addresses/RELAY-42', '@type' => 'PickupLocationAddress'] + $this->expectedAddress(), $address);
    }

    public function testTheAddressOfAPickupLocationIsEmbeddedAsPlainJson(): void
    {
        self::assertSame($this->expectedAddress(), $this->pickupLocation('json')['address']);
    }

    public function testTheDocumentationListsNoRouteForTheEmbeddedResources(): void
    {
        $this->client->request('GET', '/api/docs.jsonopenapi', server: ['HTTP_ACCEPT' => 'application/vnd.openapi+json']);
        $documentation = json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);

        self::assertSame([], array_values(array_intersect(self::ABSENT_PATHS, array_keys($documentation['paths']))), 'These routes answer 404 to every caller.');
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function availabilityValues(string $format): array
    {
        $response = $this->jsonRequest('GET', '/api/front/tfilters/products?tfilters[category][eq]='.$this->categoryId, format: $format);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());

        $data = json_decode((string) $response->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        $facets = $data['hydra:member'] ?? $data;
        $availability = array_values(array_filter($facets, static fn (array $facet): bool => 'availability' === $facet['type']));
        self::assertCount(1, $availability, 'The availability facet is offered for a browsed category.');

        return $availability[0]['values'];
    }

    /**
     * @return array<string, mixed>
     */
    private function pickupLocation(string $format): array
    {
        $this->pickupListener = static function (PickupLocationEvent $event): void {
            $address = (new PickupLocationAddress())
                ->setId('RELAY-42')
                ->setIsDefault(false)
                ->setLabel('Relay 42')
                ->setTitle('Mr')
                ->setFirstName('Ada')
                ->setLastName('Lovelace')
                ->setCellphoneNumber('0600000000')
                ->setPhoneNumber('0100000000')
                ->setCompany('Relay shop')
                ->setAddress1('1 relay street')
                ->setAddress2('')
                ->setAddress3('')
                ->setZipCode('75001')
                ->setCity('Paris')
                ->setCountryCode('FR');

            $event->appendLocation((new DeliveryPickupLocation())->setId('RELAY-42')->setTitle('Relay 42')->setAddress($address));
        };
        $this->getService(EventDispatcherInterface::class)->addListener(TheliaEvents::MODULE_DELIVERY_GET_PICKUP_LOCATIONS, $this->pickupListener);

        $response = $this->jsonRequest('GET', '/api/front/delivery_pickup_locations/Paris/75001', format: $format);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());

        $data = json_decode((string) $response->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        $locations = $data['hydra:member'] ?? $data;
        self::assertCount(1, $locations);

        return $locations[0];
    }

    /**
     * @return array<string, mixed>
     */
    private function expectedAddress(): array
    {
        return [
            'id' => 'RELAY-42',
            'label' => 'Relay 42',
            'title' => 'Mr',
            'firstName' => 'Ada',
            'lastName' => 'Lovelace',
            'cellphoneNumber' => '0600000000',
            'phoneNumber' => '0100000000',
            'company' => 'Relay shop',
            'address1' => '1 relay street',
            'address2' => '',
            'address3' => '',
            'zipCode' => '75001',
            'city' => 'Paris',
            'countryCode' => 'FR',
        ];
    }
}
