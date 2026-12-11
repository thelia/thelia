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

use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Model\Customer;
use Thelia\Model\Order;
use Thelia\Model\OrderProduct;
use Thelia\Test\ApiTestCase;

/**
 * The cost frozen on the order lines and the margin of an order: read by the administrators who
 * hold the right on the purchase prices and margins, and by nobody else, the customer included.
 */
final class OrderMarginApiTest extends ApiTestCase
{
    private const array ALL_ACCESSES = [AccessManager::VIEW, AccessManager::CREATE, AccessManager::UPDATE, AccessManager::DELETE];

    public function testWithTheRightTheOrderCarriesItsMarginAndItsLinesTheirCost(): void
    {
        [$order, $line] = $this->orderWithACost();
        $token = $this->authenticateAsAdmin($this->createFixtureFactory()->restrictedAdmin([
            AdminResources::ORDER => self::ALL_ACCESSES,
            AdminResources::PURCHASE_PRICE => [AccessManager::VIEW],
        ]));

        $orderData = $this->read('/api/admin/orders/'.$order->getId(), $token);
        $lineData = $this->read('/api/admin/order_products/'.$line->getId(), $token);

        self::assertSame('15.000000', $orderData['margin']['amount']);
        self::assertSame('60.00', $orderData['margin']['markupRate']);
        self::assertSame('2.50', $orderData['margin']['coefficient']);
        self::assertSame('10.000000', $lineData['unitCost']);
    }

    public function testWithoutTheRightNeitherCostNorMarginIsRead(): void
    {
        [$order, $line] = $this->orderWithACost();
        $token = $this->authenticateAsAdmin($this->createFixtureFactory()->restrictedAdmin([AdminResources::ORDER => self::ALL_ACCESSES]));

        $orderResponse = $this->jsonRequest('GET', '/api/admin/orders/'.$order->getId(), token: $token);
        $lineResponse = $this->jsonRequest('GET', '/api/admin/order_products/'.$line->getId(), token: $token);

        self::assertJsonResponseSuccessful($orderResponse);
        self::assertJsonResponseSuccessful($lineResponse);
        self::assertArrayNotHasKey('margin', json_decode((string) $orderResponse->getContent(), true));
        self::assertArrayNotHasKey('unitCost', json_decode((string) $lineResponse->getContent(), true));
        self::assertStringNotContainsString('unitCost', (string) $orderResponse->getContent());
    }

    public function testTheCustomerNeverReadsTheCostOfHisOrder(): void
    {
        $factory = $this->createFixtureFactory();
        $customer = $factory->customer($factory->customerTitle(), ['password' => 'password']);
        [$order] = $this->orderWithACost($customer);

        $response = $this->jsonRequest('GET', '/api/front/account/orders/'.$order->getId(), token: $this->authenticateAsCustomer($customer));

        self::assertJsonResponseSuccessful($response);
        $data = json_decode((string) $response->getContent(), true);
        self::assertNotEmpty($data['orderProducts'], 'The lines are read: the cost is missing from them, not the lines.');
        self::assertStringNotContainsString('unitCost', (string) $response->getContent());
        self::assertStringNotContainsString('margin', (string) $response->getContent());
        self::assertStringNotContainsString('7.654321', (string) $response->getContent());
    }

    /**
     * @return array{Order, OrderProduct}
     */
    private function orderWithACost(?Customer $customer = null): array
    {
        $factory = $this->createFixtureFactory();
        $order = $factory->order($customer, ['statusCode' => 'paid']);
        $line = $factory->orderProduct($order, ['price' => '25.000000', 'promoPrice' => '25.000000']);
        $line->setUnitCost(null === $customer ? '10.000000' : '7.654321')->save($this->getPropelConnection());

        return [$order, $line];
    }

    /**
     * @return array<string, mixed>
     */
    private function read(string $uri, string $token): array
    {
        $response = $this->jsonRequest('GET', $uri, token: $token);
        self::assertJsonResponseSuccessful($response);

        return json_decode((string) $response->getContent(), true);
    }
}
