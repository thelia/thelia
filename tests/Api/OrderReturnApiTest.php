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

namespace Thelia\Tests\Api;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Domain\Catalog\Quantity\QuantityScale;
use Thelia\Domain\OrderReturn\Service\ReturnEligibilityChecker;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Customer;
use Thelia\Model\Map\ConfigTableMap;
use Thelia\Model\Order;
use Thelia\Model\OrderProduct as OrderProductModel;
use Thelia\Model\OrderReturn;
use Thelia\Model\OrderReturnLine;
use Thelia\Model\OrderReturnQuery;
use Thelia\Model\OrderReturnReason;
use Thelia\Model\OrderReturnStatus;
use Thelia\Model\OrderReturnStatusQuery;
use Thelia\Model\OrderStatus;
use Thelia\Test\ApiTestCase;
use Thelia\Test\FixtureFactory;

/**
 * The return API keeps every customer to their own returns, refuses a customer
 * token on the administration operations, and lets an authorized administrator
 * drive the return through its cycle.
 */
final class OrderReturnApiTest extends ApiTestCase
{
    private FixtureFactory $factory;

    protected function setUp(): void
    {
        parent::setUp();
        // The figures of this class are the ones of the historical rounding, not of a new shop.
        ConfigQuery::write('order_rounding_mode', (string) ConfigQuery::ROUNDING_MODE_SUM_OF_ROUNDINGS);
        $this->factory = $this->createFixtureFactory();

        // The whole returns surface is off on a shop that did not turn the
        // feature on, so every case but the one testing that has to turn it on.
        ConfigQuery::write(ReturnEligibilityChecker::ENABLED_CONFIG_KEY, '1');
    }

    protected function tearDown(): void
    {
        // ConfigQuery keeps a static cache the transaction rollback cannot reach.
        ConfigQuery::resetCache();
        OrderReturnStatusQuery::resetCache();

        try {
            parent::tearDown();
        } finally {
            // Read again once the rollback is done: a setting a case wrote must
            // not outlive it in the process, the next test class would read it,
            // from the cache and from the Propel pool the rollback leaves as it was.
            ConfigTableMap::clearInstancePool();
            ConfigQuery::resetCache();
        }
    }

    public function testACustomerOnlySeesTheirOwnReturns(): void
    {
        $owner = $this->customer();
        $stranger = $this->customer();

        $return = $this->returnFor($owner, OrderReturnStatus::CODE_REQUESTED);

        $ownerToken = $this->authenticateAsCustomer($owner);
        $response = $this->jsonRequest('GET', '/api/front/account/order_returns', token: $ownerToken);
        self::assertJsonResponseSuccessful($response);
        self::assertHydraTotalItems(1, $response);

        $strangerToken = $this->authenticateAsCustomer($stranger);
        $response = $this->jsonRequest('GET', '/api/front/account/order_returns', token: $strangerToken);
        self::assertJsonResponseSuccessful($response);
        self::assertHydraTotalItems(0, $response);

        self::assertSame(
            $return->getId(),
            $this->decodeMembers($this->jsonRequest('GET', '/api/front/account/order_returns', token: $ownerToken))[0]['id'] ?? null,
            'The one item the owner sees has to be their own return.',
        );
    }

    /**
     * The ownership guard is what has to answer here, and a 404 is also what a
     * misspelt uriTemplate or an unregistered resource answers: the owner
     * reading the same URL proves the route exists before the stranger is
     * turned away from it.
     */
    public function testACustomerCannotReadAnotherCustomersReturn(): void
    {
        $owner = $this->customer();
        $stranger = $this->customer();

        $return = $this->returnFor($owner, OrderReturnStatus::CODE_REQUESTED);
        $uri = '/api/front/account/order_returns/'.$return->getId();

        self::assertJsonResponseSuccessful(
            $this->jsonRequest('GET', $uri, token: $this->authenticateAsCustomer($owner)),
        );

        $token = $this->authenticateAsCustomer($stranger);

        self::assertSame(403, $this->jsonRequest('GET', $uri, token: $token)->getStatusCode());
    }

    public function testAClientTokenIsRejectedOnTheAdminTransition(): void
    {
        $customer = $this->customer();
        $return = $this->returnFor($customer, OrderReturnStatus::CODE_ACCEPTED);
        $uri = '/api/admin/order_returns/'.$return->getId().'/transition';
        $payload = ['statusCode' => OrderReturnStatus::CODE_RECEIVED];

        $token = $this->authenticateAsCustomer($customer);
        self::assertSame(403, $this->jsonRequest('POST', $uri, $payload, token: $token)->getStatusCode());

        // The same call with an administrator token goes through, so the 403
        // above is the firewall refusing a customer and not a dead route.
        self::assertJsonResponseSuccessful(
            $this->jsonRequest('POST', $uri, $payload, token: $this->authenticateAsAdmin()),
        );
    }

    /**
     * The whole /api/admin surface only asks the firewall for ROLE_ADMIN, which
     * every administrator holds. What each one may reach is decided by their
     * profile, and every other case here logs in as a superadministrator - which
     * short-circuits that check entirely.
     */
    public function testAnAdminWithoutTheReturnsPermissionIsRefused(): void
    {
        $customer = $this->customer();
        $return = $this->returnWithLine($customer, OrderReturnStatus::CODE_ACCEPTED);
        $line = $return->getOrderReturnLines()->getFirst();

        $admin = $this->factory->restrictedAdmin([AdminResources::ORDER => [AccessManager::VIEW]]);
        $token = $this->authenticateAsAdmin($admin);

        $refused = [
            'collection' => ['GET', '/api/admin/order_returns', []],
            'item' => ['GET', '/api/admin/order_returns/'.$return->getId(), []],
            'transition' => ['POST', '/api/admin/order_returns/'.$return->getId().'/transition', ['statusCode' => OrderReturnStatus::CODE_RECEIVED]],
            'deletion' => ['DELETE', '/api/admin/order_returns/'.$return->getId(), []],
            'line collection' => ['GET', '/api/admin/order_return_lines', []],
            'line item' => ['GET', '/api/admin/order_return_lines/'.$line->getId(), []],
        ];

        foreach ($refused as $label => [$method, $uri, $payload]) {
            self::assertSame(
                403,
                $this->jsonRequest($method, $uri, $payload, token: $token)->getStatusCode(),
                \sprintf('An admin with no returns permission reached the %s.', $label),
            );
        }

        self::assertSame(
            403,
            $this->jsonRequest('PATCH', '/api/admin/order_return_lines/'.$line->getId(), ['quantityReceived' => 1.0], $token, 'merge-patch+json')->getStatusCode(),
            'An admin with no returns permission patched a return line.',
        );
    }

    /**
     * The counterpart: the permission is what was missing, not the token. An
     * administrator granted `admin.order-return` goes through the same calls.
     */
    public function testAnAdminGrantedTheReturnsPermissionIsAllowed(): void
    {
        $customer = $this->customer();
        $return = $this->returnFor($customer, OrderReturnStatus::CODE_ACCEPTED);

        $admin = $this->factory->restrictedAdmin([
            AdminResources::ORDER_RETURN => [AccessManager::VIEW, AccessManager::UPDATE],
        ]);
        $token = $this->authenticateAsAdmin($admin);

        self::assertJsonResponseSuccessful($this->jsonRequest('GET', '/api/admin/order_returns', token: $token));
        self::assertJsonResponseSuccessful(
            $this->jsonRequest(
                'POST',
                '/api/admin/order_returns/'.$return->getId().'/transition',
                ['statusCode' => OrderReturnStatus::CODE_RECEIVED],
                token: $token,
            ),
        );
    }

    public function testTheVisibleFilterOfTheReasonsReadsItsWords(): void
    {
        $visible = $this->reason(true);
        $hidden = $this->reason(false);
        $token = $this->authenticateAsAdmin();

        foreach (['visible=true' => [true, false], 'visible=1' => [true, false], 'visible=false' => [false, true], 'visible[]=true' => [true, false], 'visible[]=true&visible[]=false' => [true, true]] as $query => [$listsVisible, $listsHidden]) {
            $response = $this->jsonRequest('GET', '/api/admin/order_return_reasons?itemsPerPage=100&'.$query, token: $token);
            $codes = array_column($this->decodeMembers($response), 'code');

            self::assertSame($listsVisible, \in_array($visible->getCode(), $codes, true), $query);
            self::assertSame($listsHidden, \in_array($hidden->getCode(), $codes, true), $query);
        }
    }

    public function testAnAdminMovesAReturnThroughItsCycle(): void
    {
        $customer = $this->customer();
        $return = $this->returnFor($customer, OrderReturnStatus::CODE_ACCEPTED);

        $token = $this->authenticateAsAdmin();
        $response = $this->jsonRequest(
            'POST',
            '/api/admin/order_returns/'.$return->getId().'/transition',
            ['statusCode' => OrderReturnStatus::CODE_RECEIVED],
            token: $token,
        );

        self::assertJsonResponseSuccessful($response);

        $received = OrderReturnStatusQuery::create()->findOneByCode(OrderReturnStatus::CODE_RECEIVED);
        $return->reload(false, $this->getPropelConnection());
        self::assertSame((int) $received?->getId(), (int) $return->getStatusId());
    }

    public function testAnAdminCannotApplyAnIllegalTransition(): void
    {
        $customer = $this->customer();
        $return = $this->returnFor($customer, OrderReturnStatus::CODE_REQUESTED);

        $token = $this->authenticateAsAdmin();
        $response = $this->jsonRequest(
            'POST',
            '/api/admin/order_returns/'.$return->getId().'/transition',
            ['statusCode' => OrderReturnStatus::CODE_SETTLED],
            token: $token,
        );

        self::assertSame(422, $response->getStatusCode());
    }

    public function testACustomerOpensAReturnOnTheirOwnOrder(): void
    {
        ConfigQuery::write(ReturnEligibilityChecker::ENABLED_CONFIG_KEY, '1');

        $customer = $this->customer();
        [$order, $orderProduct] = $this->paidOrderWithProduct($customer);

        $token = $this->authenticateAsCustomer($customer);
        $response = $this->jsonRequest(
            'POST',
            '/api/front/account/order_returns',
            [
                'order' => '/api/front/account/orders/'.$order->getId(),
                'orderReturnLines' => [
                    ['orderProduct' => '/api/front/account/order_products/'.$orderProduct->getId(), 'quantity' => 1.0],
                ],
            ],
            token: $token,
        );

        self::assertSame(201, $response->getStatusCode());

        $created = OrderReturnQuery::create()
            ->filterByCustomerId((int) $customer->getId())
            ->findOne($this->getPropelConnection());

        self::assertNotNull($created);
        self::assertFalse((bool) $created->getCreatedByAdmin());
        self::assertSame(
            (int) OrderReturnStatusQuery::create()->findIdByCode(OrderReturnStatus::CODE_REQUESTED),
            (int) $created->getStatusId(),
        );
        self::assertSame(10.0, (float) $created->getRefundAmount());
    }

    /**
     * Two lines of 1.25 kg at 14.82 were charged 37.05, the order rounding their
     * sum: a return opened through the API refunds that, as one opened by
     * ORDER_RETURN_CREATE does, not the 37.06 of the two rounded lines.
     */
    public function testAReturnOpenedThroughTheApiRefundsWhatTheOrderCharged(): void
    {
        ConfigQuery::write(ReturnEligibilityChecker::ENABLED_CONFIG_KEY, '1');

        $customer = $this->customer();
        $order = $this->factory->order($customer, ['statusCode' => OrderStatus::CODE_PAID]);
        $first = $this->orderProductFor($order, 1.25, '14.820000');
        $second = $this->orderProductFor($order, 1.25, '14.820000');

        $response = $this->jsonRequest(
            'POST',
            '/api/front/account/order_returns',
            [
                'order' => '/api/front/account/orders/'.$order->getId(),
                'orderReturnLines' => [
                    ['orderProduct' => '/api/front/account/order_products/'.$first->getId(), 'quantity' => 1.25],
                    ['orderProduct' => '/api/front/account/order_products/'.$second->getId(), 'quantity' => 1.25],
                ],
            ],
            token: $this->authenticateAsCustomer($customer),
        );

        self::assertSame(201, $response->getStatusCode());

        $created = OrderReturnQuery::create()
            ->filterByCustomerId((int) $customer->getId())
            ->findOne($this->getPropelConnection());

        self::assertSame(37.05, $order->getTotalAmount(), 'The fixture is not the order this test needs.');
        self::assertSame(37.05, (float) $created?->getRefundAmount());
    }

    public function testACustomerSaysWhatTheyWishToReceiveInExchange(): void
    {
        ConfigQuery::write(ReturnEligibilityChecker::ENABLED_CONFIG_KEY, '1');

        $customer = $this->customer();
        [$order, $orderProduct] = $this->paidOrderWithProduct($customer);

        $token = $this->authenticateAsCustomer($customer);
        $response = $this->jsonRequest(
            'POST',
            '/api/front/account/order_returns',
            [
                'order' => '/api/front/account/orders/'.$order->getId(),
                'expectedResolution' => OrderReturn::RESOLUTION_EXCHANGE,
                'customerComment' => 'Too small.',
                'expectedExchange' => 'The same one in size L.',
                'orderReturnLines' => [
                    ['orderProduct' => '/api/front/account/order_products/'.$orderProduct->getId(), 'quantity' => 1.0],
                ],
            ],
            token: $token,
        );

        self::assertSame(201, $response->getStatusCode());

        $created = OrderReturnQuery::create()
            ->filterByCustomerId((int) $customer->getId())
            ->findOne($this->getPropelConnection());

        self::assertNotNull($created);
        self::assertSame('Too small.', $created->getCustomerComment(), 'The comment keeps the reason of the return.');
        self::assertSame('The same one in size L.', $created->getExpectedExchange(), 'The wish is kept apart from the comment.');

        $read = $this->jsonRequest('GET', '/api/front/account/order_returns/'.$created->getId(), token: $token);
        self::assertJsonResponseSuccessful($read);
        self::assertSame('The same one in size L.', self::decodeJson($read)['expectedExchange'] ?? null, 'The customer reads their wish back on their return.');
    }

    public function testAWishIsKeptOnAnExchangeOnly(): void
    {
        ConfigQuery::write(ReturnEligibilityChecker::ENABLED_CONFIG_KEY, '1');

        $customer = $this->customer();
        [$order, $orderProduct] = $this->paidOrderWithProduct($customer);

        $response = $this->jsonRequest(
            'POST',
            '/api/front/account/order_returns',
            [
                'order' => '/api/front/account/orders/'.$order->getId(),
                'expectedResolution' => OrderReturn::RESOLUTION_REFUND,
                'expectedExchange' => 'The same one in size L.',
                'orderReturnLines' => [
                    ['orderProduct' => '/api/front/account/order_products/'.$orderProduct->getId(), 'quantity' => 1.0],
                ],
            ],
            token: $this->authenticateAsCustomer($customer),
        );

        self::assertSame(201, $response->getStatusCode());
        $created = OrderReturnQuery::create()->filterByCustomerId((int) $customer->getId())->findOne($this->getPropelConnection());
        self::assertNotNull($created);
        self::assertNull($created->getExpectedExchange(), 'A refund is not something sent back in exchange.');
    }

    public function testAWishLongerThanAReturnKeepsIsRefused(): void
    {
        ConfigQuery::write(ReturnEligibilityChecker::ENABLED_CONFIG_KEY, '1');

        $customer = $this->customer();
        [$order, $orderProduct] = $this->paidOrderWithProduct($customer);

        $response = $this->jsonRequest(
            'POST',
            '/api/front/account/order_returns',
            [
                'order' => '/api/front/account/orders/'.$order->getId(),
                'expectedResolution' => OrderReturn::RESOLUTION_EXCHANGE,
                'expectedExchange' => str_repeat('L', \Thelia\Api\Resource\OrderReturn::MAX_EXPECTED_EXCHANGE_LENGTH + 1),
                'orderReturnLines' => [
                    ['orderProduct' => '/api/front/account/order_products/'.$orderProduct->getId(), 'quantity' => 1.0],
                ],
            ],
            token: $this->authenticateAsCustomer($customer),
        );

        self::assertSame(422, $response->getStatusCode());
        self::assertSame(0, OrderReturnQuery::create()->filterByCustomerId((int) $customer->getId())->count($this->getPropelConnection()), 'Nothing is written.');
    }

    /**
     * The wish is the customer's, written with the return: an admin update goes round the
     * hydrator, so it would keep a wish under a refund or one of any length.
     */
    public function testAnAdminUpdateLeavesTheWishAsTheCustomerWroteIt(): void
    {
        $customer = $this->customer();
        $return = $this->returnWithLine($customer, OrderReturnStatus::CODE_ACCEPTED, quantity: 1.0);

        $response = $this->jsonRequest(
            'PATCH',
            '/api/admin/order_returns/'.$return->getId(),
            ['expectedExchange' => str_repeat('L', \Thelia\Api\Resource\OrderReturn::MAX_EXPECTED_EXCHANGE_LENGTH + 1)],
            $this->authenticateAsAdmin(),
            'merge-patch+json',
        );

        self::assertJsonResponseSuccessful($response);
        $return->reload(false, $this->getPropelConnection());
        self::assertNull($return->getExpectedExchange());
    }

    public function testAnAdminOpensAReturnOnBehalfOfACustomer(): void
    {
        $customer = $this->customer();
        [$order, $orderProduct] = $this->paidOrderWithProduct($customer);

        $token = $this->authenticateAsAdmin();
        $response = $this->jsonRequest(
            'POST',
            '/api/admin/order_returns',
            [
                'order' => '/api/admin/orders/'.$order->getId(),
                'orderReturnLines' => [
                    ['orderProduct' => '/api/admin/order_products/'.$orderProduct->getId(), 'quantity' => 1.0],
                ],
            ],
            token: $token,
        );

        self::assertSame(201, $response->getStatusCode());

        $created = OrderReturnQuery::create()
            ->filterByCustomerId((int) $customer->getId())
            ->findOne($this->getPropelConnection());

        self::assertNotNull($created);
        self::assertTrue((bool) $created->getCreatedByAdmin());
    }

    /**
     * A shop that turns returns off after having collected some must stop
     * serving them everywhere, not just stop accepting new ones: recette point
     * 9 of the story asks for nothing to appear on either side.
     */
    public function testNothingOfTheReturnsSurfaceAnswersWhenTheFeatureIsDisabled(): void
    {
        $customer = $this->customer();
        [$order, $orderProduct] = $this->paidOrderWithProduct($customer);
        $return = $this->returnFor($customer, OrderReturnStatus::CODE_ACCEPTED);
        $reason = $this->reason(visible: true);

        $customerToken = $this->authenticateAsCustomer($customer);
        $adminToken = $this->authenticateAsAdmin();

        ConfigQuery::write(ReturnEligibilityChecker::ENABLED_CONFIG_KEY, '0');
        ConfigQuery::resetCache();

        $silenced = [
            'front collection' => ['GET', '/api/front/account/order_returns', [], $customerToken],
            'front item' => ['GET', '/api/front/account/order_returns/'.$return->getId(), [], $customerToken],
            'front reasons' => ['GET', '/api/front/account/order_return_reasons', [], $customerToken],
            'front reason' => ['GET', '/api/front/account/order_return_reasons/'.$reason->getId(), [], $customerToken],
            'front statuses' => ['GET', '/api/front/account/order_return_statutes', [], $customerToken],
            'front creation' => ['POST', '/api/front/account/order_returns', [
                'order' => '/api/front/account/orders/'.$order->getId(),
                'orderReturnLines' => [
                    ['orderProduct' => '/api/front/account/order_products/'.$orderProduct->getId(), 'quantity' => 1.0],
                ],
            ], $customerToken],
            'admin collection' => ['GET', '/api/admin/order_returns', [], $adminToken],
            'admin item' => ['GET', '/api/admin/order_returns/'.$return->getId(), [], $adminToken],
            'admin reasons' => ['GET', '/api/admin/order_return_reasons', [], $adminToken],
            'admin transition' => ['POST', '/api/admin/order_returns/'.$return->getId().'/transition', [
                'statusCode' => OrderReturnStatus::CODE_RECEIVED,
            ], $adminToken],
            'admin deletion' => ['DELETE', '/api/admin/order_returns/'.$return->getId(), [], $adminToken],
        ];

        foreach ($silenced as $label => [$method, $uri, $payload, $token]) {
            self::assertSame(
                404,
                $this->jsonRequest($method, $uri, $payload, token: $token)->getStatusCode(),
                \sprintf('The %s still answers on a shop where returns are disabled.', $label),
            );
        }
    }

    /**
     * The reasons and the statuses are what a customer picks from when opening
     * a return, so they used to sit outside `^/api/front/account` - the pattern
     * the kernel asks ROLE_CUSTOMER on - and were served to anyone at all.
     */
    public function testTheFrontReferenceEndpointsAreNotPublic(): void
    {
        $this->reason(visible: true);

        // The paths outside the authenticated prefix must be gone, not merely
        // duplicated: left in place they would keep serving the reference data
        // to anyone.
        foreach (['/api/front/order_return_reasons', '/api/front/order_return_statutes'] as $uri) {
            self::assertSame(
                404,
                $this->jsonRequest('GET', $uri)->getStatusCode(),
                \sprintf('%s is still served outside the authenticated prefix.', $uri),
            );
        }

        foreach (['/api/front/account/order_return_reasons', '/api/front/account/order_return_statutes'] as $uri) {
            self::assertSame(
                401,
                $this->jsonRequest('GET', $uri)->getStatusCode(),
                \sprintf('%s answers without a token.', $uri),
            );
        }

        $token = $this->authenticateAsCustomer($this->customer());

        foreach (['/api/front/account/order_return_reasons', '/api/front/account/order_return_statutes'] as $uri) {
            self::assertJsonResponseSuccessful($this->jsonRequest('GET', $uri, token: $token));
        }
    }

    /**
     * `visible` is the merchant's choice, not the caller's: a reason retired
     * from the list must not come back by dropping the filter, by asking for
     * the invisible ones, or by reading the reason by its id.
     */
    public function testAReasonTheMerchantHidesIsNeverServedOnTheFront(): void
    {
        $shown = $this->reason(visible: true);
        $hidden = $this->reason(visible: false);

        $token = $this->authenticateAsCustomer($this->customer());

        foreach (['', '?visible=false', '?visible=0'] as $queryString) {
            $response = $this->jsonRequest('GET', '/api/front/account/order_return_reasons'.$queryString, token: $token);
            self::assertJsonResponseSuccessful($response);

            $codes = array_column($this->decodeMembers($response), 'code');
            self::assertNotContains((string) $hidden->getCode(), $codes, \sprintf('The hidden reason is served on "%s".', $queryString));
        }

        self::assertSame(
            404,
            $this->jsonRequest('GET', '/api/front/account/order_return_reasons/'.$hidden->getId(), token: $token)->getStatusCode(),
        );
        self::assertJsonResponseSuccessful(
            $this->jsonRequest('GET', '/api/front/account/order_return_reasons/'.$shown->getId(), token: $token),
        );
    }

    /**
     * The gate reads what other returns already hold from the database, where
     * the lines of the request being checked are not written yet. One ordered
     * unit split over several lines used to pass the gate once per line.
     */
    public function testSeveralLinesOnTheSameOrderProductCannotExceedTheOrderedQuantity(): void
    {
        $customer = $this->customer();
        [$order, $orderProduct] = $this->paidOrderWithProduct($customer);

        $line = ['orderProduct' => '/api/front/account/order_products/'.$orderProduct->getId(), 'quantity' => 1.0];

        $token = $this->authenticateAsCustomer($customer);
        $response = $this->jsonRequest(
            'POST',
            '/api/front/account/order_returns',
            [
                'order' => '/api/front/account/orders/'.$order->getId(),
                'orderReturnLines' => array_fill(0, 10, $line),
            ],
            token: $token,
        );

        self::assertSame(422, $response->getStatusCode());
        self::assertStringContainsString('exceeds the returnable quantity', (string) $response->getContent());

        self::assertSame(
            0,
            OrderReturnQuery::create()->filterByCustomerId((int) $customer->getId())->count($this->getPropelConnection()),
            'A return was written for ten times the ordered quantity.',
        );
    }

    public function testACustomerCannotReturnMoreThanTheOrderedQuantity(): void
    {
        ConfigQuery::write(ReturnEligibilityChecker::ENABLED_CONFIG_KEY, '1');

        $customer = $this->customer();
        [$order, $orderProduct] = $this->paidOrderWithProduct($customer);

        $token = $this->authenticateAsCustomer($customer);
        $response = $this->jsonRequest(
            'POST',
            '/api/front/account/order_returns',
            [
                'order' => '/api/front/account/orders/'.$order->getId(),
                'orderReturnLines' => [
                    ['orderProduct' => '/api/front/account/order_products/'.$orderProduct->getId(), 'quantity' => 5.0],
                ],
            ],
            token: $token,
        );

        self::assertSame(422, $response->getStatusCode());

        // A 422 alone tells the customer nothing: the story asks for a business
        // error they can read, so the reason has to reach the body.
        self::assertStringContainsString(
            'exceeds the returnable quantity',
            (string) $response->getContent(),
            'The refusal carries no readable reason.',
        );
    }

    /**
     * A return line without its article is unusable: a decoupled front reads
     * the return and has nothing to show the customer but a quantity. The line
     * carries the order product as a nested object, and nothing on
     * `OrderProduct` used to declare the return read groups - so it normalised
     * to an empty object on both surfaces.
     */
    public function testAReturnLineNamesTheArticleItIsAbout(): void
    {
        $customer = $this->customer();
        [$order, $orderProduct] = $this->paidOrderWithProduct($customer);
        $token = $this->authenticateAsCustomer($customer);

        self::assertSame(201, $this->jsonRequest(
            'POST',
            '/api/front/account/order_returns',
            [
                'order' => '/api/front/account/orders/'.$order->getId(),
                'orderReturnLines' => [
                    ['orderProduct' => '/api/front/account/order_products/'.$orderProduct->getId(), 'quantity' => 1.0],
                ],
            ],
            token: $token,
        )->getStatusCode());

        $created = OrderReturnQuery::create()->filterByCustomerId((int) $customer->getId())->findOne($this->getPropelConnection());
        self::assertNotNull($created);

        foreach ([
            'front' => ['/api/front/account/order_returns/'.$created->getId(), $token],
            'admin' => ['/api/admin/order_returns/'.$created->getId(), $this->authenticateAsAdmin()],
        ] as $surface => [$uri, $surfaceToken]) {
            $response = $this->jsonRequest('GET', $uri, token: $surfaceToken);
            self::assertJsonResponseSuccessful($response);

            $decoded = json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);
            $line = $decoded['orderReturnLines'][0] ?? null;

            self::assertIsArray($line, \sprintf('The %s return carries no line at all.', $surface));
            self::assertIsArray($line['orderProduct'] ?? null, \sprintf('The %s return line carries no order product.', $surface));

            self::assertSame(
                $orderProduct->getTitle(),
                $line['orderProduct']['title'] ?? null,
                \sprintf('The %s return line does not say which article it is about.', $surface),
            );
            self::assertSame(
                $orderProduct->getProductRef(),
                $line['orderProduct']['productRef'] ?? null,
                \sprintf('The %s return line carries no product reference.', $surface),
            );
        }
    }

    /**
     * `quantityReceived` is what the reception restocks and what the refund is
     * recomputed on. The admin patch exposed both it and `quantity` with no
     * check at all, so a merchant typing 20 instead of 2 inflated the stock and
     * the refund by the difference.
     */
    public function testAnAdminCannotRecordMoreReceivedThanTheCustomerAskedFor(): void
    {
        $customer = $this->customer();
        $return = $this->returnWithLine($customer, OrderReturnStatus::CODE_ACCEPTED, quantity: 2.0);
        $line = $return->getOrderReturnLines()->getFirst();

        $token = $this->authenticateAsAdmin();
        $response = $this->jsonRequest(
            'PATCH',
            '/api/admin/order_return_lines/'.$line->getId(),
            ['quantityReceived' => 20.0],
            $token,
            'merge-patch+json',
        );

        self::assertSame(422, $response->getStatusCode());
        self::assertStringContainsString('received quantity', (string) $response->getContent());

        $line->reload(false, $this->getPropelConnection());
        self::assertSame(0.0, (float) $line->getQuantityReceived(), 'The excessive received quantity was written anyway.');
    }

    public function testAnAdminCannotRecordPartOfAPiece(): void
    {
        $return = $this->returnWithLine($this->customer(), OrderReturnStatus::CODE_ACCEPTED, quantity: 2.0);
        $line = $return->getOrderReturnLines()->getFirst();
        $token = $this->authenticateAsAdmin();

        foreach (['quantityReceived', 'quantity'] as $field) {
            $response = $this->jsonRequest('PATCH', '/api/admin/order_return_lines/'.$line->getId(), [$field => 1.5], $token, 'merge-patch+json');

            self::assertSame(422, $response->getStatusCode(), $field.': '.$response->getContent());
            self::assertStringContainsString('The quantity must be a whole number.', (string) $response->getContent(), $field);
        }

        $line->reload(false, $this->getPropelConnection());
        self::assertSame(0.0, (float) $line->getQuantityReceived());
        self::assertSame(2.0, (float) $line->getQuantity());
    }

    public function testAnAdminCanRecordUpToTheRequestedQuantity(): void
    {
        $customer = $this->customer();
        $return = $this->returnWithLine($customer, OrderReturnStatus::CODE_ACCEPTED, quantity: 2.0);
        $line = $return->getOrderReturnLines()->getFirst();

        $response = $this->jsonRequest(
            'PATCH',
            '/api/admin/order_return_lines/'.$line->getId(),
            ['quantityReceived' => 2.0],
            $this->authenticateAsAdmin(),
            'merge-patch+json',
        );

        self::assertJsonResponseSuccessful($response);

        $line->reload(false, $this->getPropelConnection());
        self::assertSame(2.0, (float) $line->getQuantityReceived());
    }

    /**
     * What a line refunds caps the next return on its order product: a new
     * quantity prices the line, and its return, again.
     */
    public function testAnAdminChangingTheQuantityOfALinePricesItsReturnAgain(): void
    {
        $customer = $this->customer();
        $return = $this->returnWithLine($customer, OrderReturnStatus::CODE_ACCEPTED, quantity: 2.0);
        $line = $return->getOrderReturnLines()->getFirst();
        $line->setRefundAmount('20.000000')->save($this->getPropelConnection());
        $return->setRefundAmount('20.00')->save($this->getPropelConnection());

        $response = $this->jsonRequest(
            'PATCH',
            '/api/admin/order_return_lines/'.$line->getId(),
            ['quantity' => 1.0],
            $this->authenticateAsAdmin(),
            'merge-patch+json',
        );

        self::assertJsonResponseSuccessful($response);
        self::assertEqualsWithDelta(10.0, json_decode((string) $response->getContent(), true)['refundAmount'] ?? null, 0.000001, 'The answer shows the amount the line now refunds.');

        $line->reload(false, $this->getPropelConnection());
        $return->reload(false, $this->getPropelConnection());
        self::assertSame(10.0, (float) $line->getRefundAmount());
        self::assertSame(10.0, (float) $return->getRefundAmount());
    }

    /**
     * Raising `quantity` on an existing line is opening a bigger return, and it
     * has to pass the same gate the creation does - the ordered quantity of the
     * line included.
     */
    public function testAnAdminCannotRaiseALineAboveTheOrderedQuantity(): void
    {
        $customer = $this->customer();
        $return = $this->returnWithLine($customer, OrderReturnStatus::CODE_ACCEPTED, quantity: 1.0);
        $line = $return->getOrderReturnLines()->getFirst();

        $response = $this->jsonRequest(
            'PATCH',
            '/api/admin/order_return_lines/'.$line->getId(),
            ['quantity' => 9.0],
            $this->authenticateAsAdmin(),
            'merge-patch+json',
        );

        self::assertSame(422, $response->getStatusCode());
        self::assertStringContainsString('exceeds the returnable quantity', (string) $response->getContent());

        $line->reload(false, $this->getPropelConnection());
        self::assertSame(1.0, (float) $line->getQuantity());
    }

    /**
     * A return may carry two lines on the same order product. Raising one of
     * them is checked against what the other still holds: leaving the whole
     * return out of the count handed the second line's units out again.
     */
    public function testAnAdminCannotRaiseALineAboveWhatTheOtherLinesOfItsReturnLeave(): void
    {
        $customer = $this->customer();
        $return = $this->returnWithLine($customer, OrderReturnStatus::CODE_ACCEPTED, quantity: 2.0);
        $line = $return->getOrderReturnLines()->getFirst();
        $line->setQuantity(1.0)->save($this->getPropelConnection());

        (new OrderReturnLine())
            ->setOrderReturnId((int) $return->getId())
            ->setOrderProductId((int) $line->getOrderProductId())
            ->setProductSaleElementsId($line->getProductSaleElementsId())
            ->setQuantity(1.0)
            ->setQuantityReceived(0.0)
            ->save($this->getPropelConnection());

        $response = $this->jsonRequest(
            'PATCH',
            '/api/admin/order_return_lines/'.$line->getId(),
            ['quantity' => 2.0],
            $this->authenticateAsAdmin(),
            'merge-patch+json',
        );

        self::assertSame(422, $response->getStatusCode(), 'Two units ordered, one held by the other line: the patched line cannot take two.');
        self::assertStringContainsString('exceeds the returnable quantity', (string) $response->getContent());

        $line->reload(false, $this->getPropelConnection());
        self::assertSame(1.0, (float) $line->getQuantity());
    }

    /**
     * The order product and the return of a line are what the patch locks and
     * what the reception restocks from. A patch naming another one would move
     * the line onto an order line it never locked, or into another return, and
     * the reception would restock the wrong sale element: the request is
     * refused whole, the field it may change included.
     */
    #[DataProvider('anotherParent')]
    public function testAPatchCannotMoveALineToAnotherOrderLineOrReturn(string $field, string $iriPattern): void
    {
        $return = $this->returnWithLine($this->customer(), OrderReturnStatus::CODE_ACCEPTED, quantity: 1.0);
        $line = $return->getOrderReturnLines()->getFirst();
        $orderProductId = (int) $line->getOrderProductId();
        $other = $this->returnWithLine($this->customer(), OrderReturnStatus::CODE_ACCEPTED, quantity: 1.0);
        $otherLine = $other->getOrderReturnLines()->getFirst();

        $response = $this->jsonRequest(
            'PATCH',
            '/api/admin/order_return_lines/'.$line->getId(),
            [
                $field => \sprintf($iriPattern, 'orderProduct' === $field ? $otherLine->getOrderProductId() : $other->getId()),
                'quantityReceived' => 1.0,
            ],
            $this->authenticateAsAdmin(),
            'merge-patch+json',
        );

        self::assertSame(400, $response->getStatusCode(), (string) $response->getContent());
        $refusal = json_decode((string) $response->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($refusal);
        self::assertStringContainsString('"'.$field.'"', (string) ($refusal['detail'] ?? ''));

        $line->reload(false, $this->getPropelConnection());
        self::assertSame($orderProductId, (int) $line->getOrderProductId());
        self::assertSame((int) $return->getId(), (int) $line->getOrderReturnId());
        self::assertSame(0.0, (float) $line->getQuantityReceived());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function anotherParent(): iterable
    {
        yield 'admin order product' => ['orderProduct', '/api/admin/order_products/%d'];
        yield 'front order product' => ['orderProduct', '/api/front/account/order_products/%d'];
        yield 'admin return' => ['orderReturn', '/api/admin/order_returns/%d'];
        yield 'front return' => ['orderReturn', '/api/front/account/order_returns/%d'];
    }

    /**
     * Only the two relations of a line are refused. A client that sends back
     * what a GET gave it - its own `@id`, the read-only `refundAmount` - is
     * answered as before: those keys are ignored, and the writable field of the
     * body is the only thing that changes.
     */
    public function testAPatchStillIgnoresTheReadOnlyAttributesOfALine(): void
    {
        $return = $this->returnWithLine($this->customer(), OrderReturnStatus::CODE_ACCEPTED, quantity: 1.0);
        $line = $return->getOrderReturnLines()->getFirst();
        $line->setRefundAmount('7.500000')->save($this->getPropelConnection());
        $orderProductId = (int) $line->getOrderProductId();

        $response = $this->jsonRequest(
            'PATCH',
            '/api/admin/order_return_lines/'.$line->getId(),
            [
                '@id' => '/api/admin/order_return_lines/'.$line->getId(),
                'id' => (int) $line->getId(),
                'refundAmount' => 12345.0,
                'productSaleElementsId' => 99999,
                'quantityReceived' => 1.0,
            ],
            $this->authenticateAsAdmin(),
            'merge-patch+json',
        );

        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());

        $line->reload(false, $this->getPropelConnection());
        self::assertSame(1.0, (float) $line->getQuantityReceived());
        self::assertSame($orderProductId, (int) $line->getOrderProductId());
        self::assertSame((int) $return->getId(), (int) $line->getOrderReturnId());
        self::assertSame(7.5, (float) $line->getRefundAmount(), 'The refund amount of a line is read only: the PATCH must leave the stored one as it is.');
        self::assertNotSame(99999, (int) $line->getProductSaleElementsId());
    }

    /**
     * Once a return can no longer be received - received, settled, refused,
     * expired - its stock and its refund are settled on its lines as they
     * are: a patch changing a quantity, the condition or the resellable flag
     * would leave them behind.
     *
     * @param array<string, mixed> $body
     */
    #[DataProvider('aChangeToALineOfAReturnPastReception')]
    public function testALineOfAReturnPastReceptionCannotBeChanged(string $statusCode, array $body): void
    {
        $return = $this->returnWithLine($this->customer(), $statusCode, quantity: 2.0);
        $line = $return->getOrderReturnLines()->getFirst();
        $line->setQuantityReceived(2.0)->setResellable(false)->setReceivedCondition('new')->save($this->getPropelConnection());

        $response = $this->jsonRequest(
            'PATCH',
            '/api/admin/order_return_lines/'.$line->getId(),
            $body,
            $this->authenticateAsAdmin(),
            'merge-patch+json',
        );

        self::assertSame(422, $response->getStatusCode(), (string) $response->getContent());
        self::assertStringContainsString('can no longer be changed', (string) $response->getContent());

        $line->reload(false, $this->getPropelConnection());
        self::assertSame(2.0, (float) $line->getQuantity());
        self::assertSame(2.0, (float) $line->getQuantityReceived());
        self::assertFalse((bool) $line->getResellable());
        self::assertSame('new', $line->getReceivedCondition());
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>}>
     */
    public static function aChangeToALineOfAReturnPastReception(): iterable
    {
        yield 'received, quantity' => [OrderReturnStatus::CODE_RECEIVED, ['quantity' => 1.0]];
        yield 'received, received quantity' => [OrderReturnStatus::CODE_RECEIVED, ['quantityReceived' => 1.0]];
        yield 'received, resellable' => [OrderReturnStatus::CODE_RECEIVED, ['resellable' => true]];
        yield 'received, condition' => [OrderReturnStatus::CODE_RECEIVED, ['receivedCondition' => 'damaged']];
        yield 'settled, received quantity' => [OrderReturnStatus::CODE_SETTLED, ['quantityReceived' => 1.0]];
        yield 'refused, quantity' => [OrderReturnStatus::CODE_REFUSED, ['quantity' => 1.0]];
        yield 'expired, resellable' => [OrderReturnStatus::CODE_EXPIRED, ['resellable' => true]];
    }

    /**
     * Refusing a change is not refusing the request: one that leaves the line
     * of a received return as it is goes through.
     */
    public function testAPatchLeavingALineOfAReceivedReturnAsItIsGoesThrough(): void
    {
        $return = $this->returnWithLine($this->customer(), OrderReturnStatus::CODE_RECEIVED, quantity: 2.0);
        $line = $return->getOrderReturnLines()->getFirst();
        $line->setQuantityReceived(2.0)->save($this->getPropelConnection());

        $response = $this->jsonRequest(
            'PATCH',
            '/api/admin/order_return_lines/'.$line->getId(),
            ['quantity' => 2.0, 'quantityReceived' => 2.0],
            $this->authenticateAsAdmin(),
            'merge-patch+json',
        );

        self::assertJsonResponseSuccessful($response);
    }

    /**
     * The rate limiter is the shop's protection against a flood of requests,
     * not a punishment for getting a form wrong: consuming a token before the
     * eligibility check let twenty refused attempts close the hour for the
     * customer's one valid return.
     */
    public function testRefusedRequestsDoNotEatTheQuotaOfAValidOne(): void
    {
        $customer = $this->customer();
        [$order, $orderProduct] = $this->paidOrderWithProduct($customer);
        $token = $this->authenticateAsCustomer($customer);

        $body = static fn (float $quantity): array => [
            'order' => '/api/front/account/orders/'.$order->getId(),
            'orderReturnLines' => [
                ['orderProduct' => '/api/front/account/order_products/'.$orderProduct->getId(), 'quantity' => $quantity],
            ],
        ];

        // The quota is twenty requests an hour: exactly enough refused attempts
        // to use it up if a refusal counted.
        for ($attempt = 1; $attempt <= 20; ++$attempt) {
            self::assertSame(
                422,
                $this->jsonRequest('POST', '/api/front/account/order_returns', $body(9.0), token: $token)->getStatusCode(),
                \sprintf('Attempt %d was expected to be refused on its quantity.', $attempt),
            );
        }

        self::assertSame(
            201,
            $this->jsonRequest('POST', '/api/front/account/order_returns', $body(1.0), token: $token)->getStatusCode(),
            'Twenty refused attempts closed the hour for a legitimate return.',
        );
    }

    /**
     * The counterpart of the case above: moving the quota behind the
     * eligibility gate must not disarm it. Twenty returns opened for real do
     * use the hour up.
     */
    public function testTheHourlyQuotaStillClosesAfterTwentyReturns(): void
    {
        $customer = $this->customer();
        $order = $this->factory->order($customer, ['statusCode' => OrderStatus::CODE_PAID]);
        $orderProduct = $this->orderProductFor($order, 21.0);
        $token = $this->authenticateAsCustomer($customer);

        $payload = [
            'order' => '/api/front/account/orders/'.$order->getId(),
            'orderReturnLines' => [
                ['orderProduct' => '/api/front/account/order_products/'.$orderProduct->getId(), 'quantity' => 1.0],
            ],
        ];

        for ($opened = 1; $opened <= 20; ++$opened) {
            self::assertSame(
                201,
                $this->jsonRequest('POST', '/api/front/account/order_returns', $payload, token: $token)->getStatusCode(),
                \sprintf('Return %d was expected to be accepted.', $opened),
            );
        }

        self::assertSame(
            429,
            $this->jsonRequest('POST', '/api/front/account/order_returns', $payload, token: $token)->getStatusCode(),
            'The twenty-first return of the hour was accepted: the quota is no longer enforced.',
        );
    }

    /**
     * The snapshot is the only place the reason survives the merchant deleting
     * it, so it must never be empty. A reason the merchant added without
     * translating it into every language of the shop used to snapshot nothing
     * at all on an order placed in one of the others.
     */
    public function testTheReasonSnapshotFallsBackWhenTheOrderLanguageHasNoTranslation(): void
    {
        $customer = $this->customer();
        [$order, $orderProduct] = $this->paidOrderWithProduct($customer);
        $reason = $this->reasonTranslatedIn(['en_US' => 'Damaged on arrival']);

        self::assertNotSame(
            'en_US',
            $order->getLang()?->getLocale(),
            'The order is expected to be in a language the reason has no title in: this test has lost its subject.',
        );

        $response = $this->jsonRequest(
            'POST',
            '/api/front/account/order_returns',
            [
                'order' => '/api/front/account/orders/'.$order->getId(),
                'orderReturnReason' => '/api/front/account/order_return_reasons/'.$reason->getId(),
                'orderReturnLines' => [
                    ['orderProduct' => '/api/front/account/order_products/'.$orderProduct->getId(), 'quantity' => 1.0],
                ],
            ],
            token: $this->authenticateAsCustomer($customer),
        );

        self::assertSame(201, $response->getStatusCode());

        $created = OrderReturnQuery::create()
            ->filterByCustomerId((int) $customer->getId())
            ->findOne($this->getPropelConnection());

        self::assertNotNull($created);
        self::assertSame('Damaged on arrival', $created->getReasonTitle());
    }

    /**
     * A merchant retiring a reason must not take the returns that named it down
     * with them: the reason is nulled and the wording stays on the return as the
     * snapshot taken when it was opened.
     */
    public function testDeletingAReasonLeavesTheExistingReturnsReadable(): void
    {
        $customer = $this->customer();
        [$order, $orderProduct] = $this->paidOrderWithProduct($customer);
        $reason = $this->reason(visible: true);

        $token = $this->authenticateAsCustomer($customer);
        $response = $this->jsonRequest(
            'POST',
            '/api/front/account/order_returns',
            [
                'order' => '/api/front/account/orders/'.$order->getId(),
                'orderReturnReason' => '/api/front/account/order_return_reasons/'.$reason->getId(),
                'orderReturnLines' => [
                    ['orderProduct' => '/api/front/account/order_products/'.$orderProduct->getId(), 'quantity' => 1.0],
                ],
            ],
            token: $token,
        );

        self::assertSame(201, $response->getStatusCode());

        $created = OrderReturnQuery::create()
            ->filterByCustomerId((int) $customer->getId())
            ->findOne($this->getPropelConnection());
        self::assertNotNull($created);
        self::assertSame((int) $reason->getId(), (int) $created->getReasonId());
        // The snapshot is taken in the language of the order, which the test
        // database serves first: fr_FR.
        self::assertSame('Un motif', $created->getReasonTitle());

        $reason->delete($this->getPropelConnection());

        $created->reload(false, $this->getPropelConnection());
        self::assertNull($created->getReasonId(), 'The return still points at a reason that no longer exists.');
        self::assertSame('Un motif', $created->getReasonTitle(), 'The wording the customer chose is gone with the reason.');

        self::assertJsonResponseSuccessful(
            $this->jsonRequest('GET', '/api/front/account/order_returns/'.$created->getId(), token: $token),
        );
    }

    public function testAStatusIsReadableByIdAndByCode(): void
    {
        $token = $this->authenticateAsAdmin();
        $requested = OrderReturnStatusQuery::create()->findOneByCode(OrderReturnStatus::CODE_REQUESTED);
        self::assertNotNull($requested);

        self::assertJsonResponseSuccessful(
            $this->jsonRequest('GET', '/api/admin/order_return_statutes/'.$requested->getId(), token: $token),
        );
        self::assertJsonResponseSuccessful(
            $this->jsonRequest('GET', '/api/admin/order_return_statutes/code/'.OrderReturnStatus::CODE_REQUESTED, token: $token),
        );
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function orderForms(): iterable
    {
        yield 'IRI' => [true];
        yield 'bare identifier' => [false];
    }

    /**
     * Naming somebody else's order and naming an id that exists nowhere answer
     * the same status and the same body on this request, whether the order is
     * given as an IRI or as a bare identifier.
     */
    #[DataProvider('orderForms')]
    public function testAForeignOrderAndAMissingOrderGetTheSameAnswer(bool $asIri): void
    {
        $customer = $this->customer();
        $foreign = $this->factory->order($this->customer(), ['statusCode' => OrderStatus::CODE_PAID]);
        $foreignProduct = $this->orderProductFor($foreign);
        $missingOrderId = (int) $foreign->getId() + 1_000_000;

        $token = $this->authenticateAsCustomer($customer);

        $answers = [];
        foreach ([(int) $foreign->getId(), $missingOrderId] as $orderId) {
            $response = $this->jsonRequest(
                'POST',
                '/api/front/account/order_returns',
                [
                    'order' => $asIri ? '/api/front/account/orders/'.$orderId : $orderId,
                    'orderReturnLines' => [
                        ['orderProduct' => '/api/front/account/order_products/'.$foreignProduct->getId(), 'quantity' => 1.0],
                    ],
                ],
                token: $token,
            );
            $answers[] = [$response->getStatusCode(), (string) $response->getContent()];
        }

        self::assertSame($answers[0], $answers[1], 'A foreign order and a missing order must not be told apart.');
        self::assertSame(422, $answers[0][0]);
        self::assertStringContainsString('This order cannot be used for a return.', $answers[0][1]);
        self::assertSame(
            0,
            OrderReturnQuery::create()->filterByCustomerId((int) $customer->getId())->count($this->getPropelConnection()),
        );
    }

    /**
     * Same for the lines: an order product of somebody else's order and an id
     * that exists nowhere are not told apart either.
     */
    public function testAForeignOrderProductAndAMissingOrderProductGetTheSameAnswer(): void
    {
        $customer = $this->customer();
        [$order] = $this->paidOrderWithProduct($customer);
        $foreign = $this->factory->order($this->customer(), ['statusCode' => OrderStatus::CODE_PAID]);
        $foreignProduct = $this->orderProductFor($foreign);

        $token = $this->authenticateAsCustomer($customer);

        $answers = [];
        foreach ([(int) $foreignProduct->getId(), (int) $foreignProduct->getId() + 1_000_000] as $orderProductId) {
            $response = $this->jsonRequest(
                'POST',
                '/api/front/account/order_returns',
                [
                    'order' => '/api/front/account/orders/'.$order->getId(),
                    'orderReturnLines' => [
                        ['orderProduct' => '/api/front/account/order_products/'.$orderProductId, 'quantity' => 1.0],
                    ],
                ],
                token: $token,
            );
            $answers[] = [$response->getStatusCode(), (string) $response->getContent()];
        }

        self::assertSame($answers[0], $answers[1], 'A foreign order product and a missing one must not be told apart.');
        self::assertSame(422, $answers[0][0]);
    }

    /**
     * Only the order and the order products are told like a foreign row: a
     * reason that does not exist is not something a caller can learn anything
     * from, and keeps its own answer.
     */
    public function testAMissingReasonKeepsItsOwnAnswer(): void
    {
        $customer = $this->customer();
        [$order, $orderProduct] = $this->paidOrderWithProduct($customer);

        $response = $this->jsonRequest(
            'POST',
            '/api/front/account/order_returns',
            [
                'order' => '/api/front/account/orders/'.$order->getId(),
                'orderReturnReason' => '/api/front/account/order_return_reasons/'.(1_000_000 + (int) $order->getId()),
                'orderReturnLines' => [
                    ['orderProduct' => '/api/front/account/order_products/'.$orderProduct->getId(), 'quantity' => 1.0],
                ],
            ],
            token: $this->authenticateAsCustomer($customer),
        );

        self::assertSame(400, $response->getStatusCode(), (string) $response->getContent());
        self::assertStringContainsString('Item not found', (string) $response->getContent());
        self::assertStringNotContainsString(ReturnEligibilityChecker::ORDER_NOT_USABLE_MESSAGE, (string) $response->getContent());
    }

    /**
     * Bodies with `{order}` and `{product}` standing for the IRI of the order
     * and of the order product the case opens a return on.
     *
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function incompleteBodies(): iterable
    {
        yield 'no order' => [['orderReturnLines' => [['orderProduct' => '{product}', 'quantity' => 1.0]]]];
        yield 'no lines' => [['order' => '{order}']];
        yield 'empty lines' => [['order' => '{order}', 'orderReturnLines' => []]];
        yield 'neither order nor lines' => [['customerComment' => 'Too small']];
        yield 'line without product' => [['order' => '{order}', 'orderReturnLines' => [['quantity' => 1.0]]]];
        yield 'line without quantity' => [['order' => '{order}', 'orderReturnLines' => [['orderProduct' => '{product}']]]];
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function malformedBodies(): iterable
    {
        yield 'null order' => [['order' => null, 'orderReturnLines' => [['orderProduct' => '{product}', 'quantity' => 1.0]]]];
        yield 'null lines' => [['order' => '{order}', 'orderReturnLines' => null]];
        yield 'lines that are not a list' => [['order' => '{order}', 'orderReturnLines' => 'one']];
        yield 'null order product' => [['order' => '{order}', 'orderReturnLines' => [['orderProduct' => null, 'quantity' => 1.0]]]];
        yield 'null quantity' => [['order' => '{order}', 'orderReturnLines' => [['orderProduct' => '{product}', 'quantity' => null]]]];
        yield 'quantity that is not a number' => [['order' => '{order}', 'orderReturnLines' => [['orderProduct' => '{product}', 'quantity' => 'many']]]];
    }

    /**
     * @param array<string, mixed> $body
     */
    #[DataProvider('malformedBodies')]
    public function testAMalformedRequestIsRefusedWithA4xxOnTheFront(array $body): void
    {
        $customer = $this->customer();
        [$order, $orderProduct] = $this->paidOrderWithProduct($customer);

        $response = $this->jsonRequest(
            'POST',
            '/api/front/account/order_returns',
            $this->withIris($body, '/api/front/account/orders/'.$order->getId(), '/api/front/account/order_products/'.$orderProduct->getId()),
            token: $this->authenticateAsCustomer($customer),
        );

        self::assertContains($response->getStatusCode(), [400, 422], (string) $response->getContent());
        self::assertSame(
            0,
            OrderReturnQuery::create()->filterByCustomerId((int) $customer->getId())->count($this->getPropelConnection()),
            'A return was written from a malformed request.',
        );
    }

    /**
     * @param array<string, mixed> $body
     */
    #[DataProvider('incompleteBodies')]
    public function testAnIncompleteRequestIsRefusedWith422OnTheFront(array $body): void
    {
        $customer = $this->customer();
        [$order, $orderProduct] = $this->paidOrderWithProduct($customer);

        $response = $this->jsonRequest(
            'POST',
            '/api/front/account/order_returns',
            $this->withIris($body, '/api/front/account/orders/'.$order->getId(), '/api/front/account/order_products/'.$orderProduct->getId()),
            token: $this->authenticateAsCustomer($customer),
        );

        self::assertSame(422, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame(
            0,
            OrderReturnQuery::create()->filterByCustomerId((int) $customer->getId())->count($this->getPropelConnection()),
            'A return was written from an incomplete request.',
        );
    }

    /**
     * @param array<string, mixed> $body
     */
    #[DataProvider('incompleteBodies')]
    public function testAnIncompleteRequestIsRefusedWith422OnTheAdmin(array $body): void
    {
        $customer = $this->customer();
        [$order, $orderProduct] = $this->paidOrderWithProduct($customer);

        $response = $this->jsonRequest(
            'POST',
            '/api/admin/order_returns',
            $this->withIris($body, '/api/admin/orders/'.$order->getId(), '/api/admin/order_products/'.$orderProduct->getId()),
            token: $this->authenticateAsAdmin(),
        );

        self::assertSame(422, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame(
            0,
            OrderReturnQuery::create()->filterByCustomerId((int) $customer->getId())->count($this->getPropelConnection()),
            'A return was written from an incomplete request.',
        );
    }

    /**
     * @return iterable<string, array{float}>
     */
    public static function invalidQuantities(): iterable
    {
        yield 'zero' => [0.0];
        yield 'negative' => [-1.0];
    }

    #[DataProvider('invalidQuantities')]
    public function testALineWithAQuantityThatIsNotPositiveIsRefusedWith422(float $quantity): void
    {
        $customer = $this->customer();
        [$order, $orderProduct] = $this->paidOrderWithProduct($customer);

        $response = $this->jsonRequest(
            'POST',
            '/api/front/account/order_returns',
            [
                'order' => '/api/front/account/orders/'.$order->getId(),
                'orderReturnLines' => [
                    ['orderProduct' => '/api/front/account/order_products/'.$orderProduct->getId(), 'quantity' => $quantity],
                ],
            ],
            token: $this->authenticateAsCustomer($customer),
        );

        self::assertSame(422, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame(
            0,
            OrderReturnQuery::create()->filterByCustomerId((int) $customer->getId())->count($this->getPropelConnection()),
            'A return was written with a quantity that is not positive.',
        );
    }

    public function testALineOfAnotherOrderOfTheSameCustomerIsRefusedWith422(): void
    {
        $customer = $this->customer();
        [$order] = $this->paidOrderWithProduct($customer);
        [, $otherProduct] = $this->paidOrderWithProduct($customer);

        $response = $this->jsonRequest(
            'POST',
            '/api/front/account/order_returns',
            [
                'order' => '/api/front/account/orders/'.$order->getId(),
                'orderReturnLines' => [
                    ['orderProduct' => '/api/front/account/order_products/'.$otherProduct->getId(), 'quantity' => 1.0],
                ],
            ],
            token: $this->authenticateAsCustomer($customer),
        );

        self::assertSame(422, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame(
            0,
            OrderReturnQuery::create()->filterByCustomerId((int) $customer->getId())->count($this->getPropelConnection()),
        );
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function refusedOrderStatuses(): iterable
    {
        yield 'cancelled' => [OrderStatus::CODE_CANCELED, 'This order has been cancelled and can no longer be returned.'];
        yield 'refunded' => [OrderStatus::CODE_REFUNDED, 'This order has already been refunded and can no longer be returned.'];
        yield 'unpaid' => [OrderStatus::CODE_NOT_PAID, 'This order has not been paid yet and cannot be returned.'];
    }

    /**
     * A cancelled, refunded or unpaid order gets a refusal that names the
     * reason, not the "window has closed" message a customer would misread as
     * "you were too slow".
     */
    #[DataProvider('refusedOrderStatuses')]
    public function testAnOrderThatCannotBeReturnedIsRefusedWithItsOwnMessage(string $statusCode, string $message): void
    {
        $customer = $this->customer();
        $order = $this->factory->order($customer, ['statusCode' => $statusCode]);
        $orderProduct = $this->orderProductFor($order);

        $response = $this->jsonRequest(
            'POST',
            '/api/front/account/order_returns',
            [
                'order' => '/api/front/account/orders/'.$order->getId(),
                'orderReturnLines' => [
                    ['orderProduct' => '/api/front/account/order_products/'.$orderProduct->getId(), 'quantity' => 1.0],
                ],
            ],
            token: $this->authenticateAsCustomer($customer),
        );

        self::assertSame(422, $response->getStatusCode());
        self::assertStringContainsString($message, (string) $response->getContent());
        self::assertSame(
            0,
            OrderReturnQuery::create()->filterByCustomerId((int) $customer->getId())->count($this->getPropelConnection()),
        );
    }

    /**
     * The explicit refusals only apply when the status is not one the shop
     * opens returns on: a status the merchant lists keeps being accepted.
     */
    #[DataProvider('refusedOrderStatuses')]
    public function testAStatusTheShopOpensReturnsOnIsStillAccepted(string $statusCode): void
    {
        ConfigQuery::write(ReturnEligibilityChecker::ORDER_STATUSES_CONFIG_KEY, $statusCode);

        $customer = $this->customer();
        $order = $this->factory->order($customer, ['statusCode' => $statusCode]);
        $orderProduct = $this->orderProductFor($order);

        $response = $this->jsonRequest(
            'POST',
            '/api/front/account/order_returns',
            [
                'order' => '/api/front/account/orders/'.$order->getId(),
                'orderReturnLines' => [
                    ['orderProduct' => '/api/front/account/order_products/'.$orderProduct->getId(), 'quantity' => 1.0],
                ],
            ],
            token: $this->authenticateAsCustomer($customer),
        );

        self::assertSame(201, $response->getStatusCode(), (string) $response->getContent());
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed>
     */
    private function withIris(array $body, string $orderIri, string $orderProductIri): array
    {
        $encoded = str_replace(
            ['{order}', '{product}'],
            [$orderIri, $orderProductIri],
            (string) json_encode($body, \JSON_THROW_ON_ERROR),
        );

        return json_decode($encoded, true, flags: \JSON_THROW_ON_ERROR);
    }

    private function customer(): Customer
    {
        return $this->factory->customer($this->factory->customerTitle());
    }

    /**
     * A reason as the install seeds them: translated in every language of the
     * shop, because the snapshot kept on a return is taken in the language of
     * the order.
     */
    private function reason(bool $visible): OrderReturnReason
    {
        return $this->reasonTranslatedIn(['en_US' => 'A reason', 'fr_FR' => 'Un motif'], $visible);
    }

    /**
     * @param array<string, string> $titles title per locale
     */
    private function reasonTranslatedIn(array $titles, bool $visible = true): OrderReturnReason
    {
        $reason = (new OrderReturnReason())
            ->setCode('reason-'.uniqid())
            ->setVisible($visible)
            ->setPosition(1);

        foreach ($titles as $locale => $title) {
            $reason->setLocale($locale)->setTitle($title);
        }

        $reason->save($this->getPropelConnection());

        return $reason;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function decodeMembers(Response $response): array
    {
        $decoded = json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);

        self::assertIsArray($decoded);

        return $decoded['member'] ?? $decoded['hydra:member'] ?? [];
    }

    /**
     * A return that already holds one line, as the administration screens see
     * it: the line is what the merchant patches on reception.
     */
    private function returnWithLine(Customer $customer, string $statusCode, float $quantity = 1.0): OrderReturn
    {
        $order = $this->factory->order($customer, ['statusCode' => OrderStatus::CODE_PAID]);
        $orderProduct = $this->orderProductFor($order, $quantity);

        $status = OrderReturnStatusQuery::create()->findOneByCode($statusCode);

        $return = (new OrderReturn())
            ->setOrder($order)
            ->setCustomer($customer)
            ->setOrderReturnStatus($status);
        $return->save($this->getPropelConnection());

        $line = (new OrderReturnLine())
            ->setOrderReturn($return)
            ->setOrderProduct($orderProduct)
            ->setProductSaleElementsId($orderProduct->getProductSaleElementsId())
            ->setQuantity($quantity)
            ->setQuantityReceived(0.0);
        $line->save($this->getPropelConnection());

        $return->clearOrderReturnLines();

        return $return;
    }

    private function returnFor(Customer $customer, string $statusCode): OrderReturn
    {
        $order = $this->factory->order($customer, ['statusCode' => OrderStatus::CODE_PAID]);
        $this->orderProductFor($order);

        $status = OrderReturnStatusQuery::create()->findOneByCode($statusCode);

        $return = (new OrderReturn())
            ->setOrder($order)
            ->setCustomer($customer)
            ->setOrderReturnStatus($status);
        $return->save($this->getPropelConnection());

        return $return;
    }

    /**
     * @return array{0: Order, 1: OrderProductModel}
     */
    private function paidOrderWithProduct(Customer $customer): array
    {
        $order = $this->factory->order($customer, ['statusCode' => OrderStatus::CODE_PAID]);

        return [$order, $this->orderProductFor($order)];
    }

    private function orderProductFor(Order $order, float $quantity = 1.0, string $price = '10.000000'): OrderProductModel
    {
        $orderProduct = (new OrderProductModel())
            ->setOrderId((int) $order->getId())
            ->setProductRef('REF-'.uniqid())
            ->setProductSaleElementsRef('PSE-'.uniqid())
            ->setProductSaleElementsId(1)
            ->setTitle('A returnable product')
            ->setQuantity($quantity)
            ->setQuantityDecimals(QuantityScale::fits($quantity, 0) ? 0 : 3)
            ->setPrice($price)
            ->setPromoPrice($price)
            ->setWasNew(1)
            ->setWasInPromo(0)
            ->setVirtual(0);
        $orderProduct->save($this->getPropelConnection());

        return $orderProduct;
    }
}
