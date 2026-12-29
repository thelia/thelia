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

use Propel\Runtime\ActiveQuery\Criteria;
use Symfony\Component\HttpFoundation\Response;
use Thelia\Model\Map\OrderStatusTableMap;
use Thelia\Model\OrderStatus;
use Thelia\Model\OrderStatusQuery;
use Thelia\Test\ApiTestCase;

/**
 * Order statuses are changed and deleted through the admin API under the rules of the back office.
 */
final class OrderStatusWriteApiTest extends ApiTestCase
{
    public function testAStatusOfTheShopIsReplacedAndPatched(): void
    {
        $status = $this->createFixtureFactory()->orderStatus(['code' => 'awaiting_parts']);
        $url = '/api/admin/order_statutes/'.$status->getId();
        $token = $this->authenticateAsAdmin();

        $replaced = $this->jsonRequest('PUT', $url, [
            'code' => 'awaiting_parts',
            'color' => '#112233',
            'i18ns' => ['en_US' => ['title' => 'Awaiting parts']],
        ], $token);
        self::assertSame(200, $replaced->getStatusCode(), (string) $replaced->getContent());
        self::assertSame('#112233', $this->stored($status->getId())?->getColor());

        $patched = $this->jsonRequest('PATCH', $url, ['color' => '#445566'], $token, 'merge-patch+json');
        self::assertJsonResponseSuccessful($patched);
        self::assertSame('#445566', $this->stored($status->getId())?->getColor());
    }

    public function testAStatusTheShopInstallsKeepsItsCodeAndItsProtection(): void
    {
        $paid = OrderStatusQuery::create()->findOneByCode(OrderStatus::CODE_PAID);
        self::assertInstanceOf(OrderStatus::class, $paid);

        $response = $this->jsonRequest('PATCH', '/api/admin/order_statutes/'.$paid->getId(), [
            'code' => 'settled',
            'protectedStatus' => false,
            'equivalentCode' => OrderStatus::CODE_SENT,
            'color' => '#101010',
        ], $this->authenticateAsAdmin(), 'merge-patch+json');

        self::assertJsonResponseSuccessful($response);
        $stored = $this->stored($paid->getId());
        self::assertSame(OrderStatus::CODE_PAID, $stored?->getCode());
        self::assertTrue((bool) $stored?->getProtectedStatus());
        self::assertNull($stored?->getEquivalentCode());
        self::assertSame('#101010', $stored?->getColor());
    }

    public function testAStatusStandsOnlyForAStatusOfTheShop(): void
    {
        $status = $this->createFixtureFactory()->orderStatus();

        $response = $this->jsonRequest('PATCH', '/api/admin/order_statutes/'.$status->getId(), [
            'equivalentCode' => 'nothing',
        ], $this->authenticateAsAdmin(), 'merge-patch+json');

        self::assertSame(422, $response->getStatusCode(), (string) $response->getContent());
        self::assertNull($this->stored($status->getId())?->getEquivalentCode());
    }

    public function testAStatusIsCreatedUnderTheRulesOfTheBackOffice(): void
    {
        $token = $this->authenticateAsAdmin();
        $last = (int) OrderStatusQuery::create()->orderByPosition(Criteria::DESC)->findOne()?->getPosition();
        $create = fn (array $body): Response => $this->jsonRequest('POST', '/api/admin/order_statutes', $body + ['i18ns' => ['en_US' => ['title' => 'Awaiting parts']]], $token);

        $created = $create(['code' => 'awaiting_parts', 'protectedStatus' => true, 'equivalentCode' => OrderStatus::CODE_PAID]);
        self::assertSame(201, $created->getStatusCode(), (string) $created->getContent());
        $stored = $this->stored(json_decode((string) $created->getContent(), true)['id']);
        self::assertFalse((bool) $stored?->getProtectedStatus(), 'Only the shop installs a protected status.');
        self::assertSame(OrderStatus::CODE_PAID, $stored?->getEquivalentCode());
        self::assertSame($last + 1, $stored?->getPosition());

        foreach (['unknown equivalence' => ['code' => 'nowhere', 'equivalentCode' => 'nothing'], 'code taken' => ['code' => OrderStatus::CODE_PAID], 'blank code' => ['code' => ''], 'no code' => []] as $case => $body) {
            $statuses = OrderStatusQuery::create()->count();
            $refused = $create($body);
            self::assertSame(422, $refused->getStatusCode(), $case.' '.$refused->getContent());
            self::assertSame($statuses, OrderStatusQuery::create()->count(), $case);
        }
    }

    public function testAStatusCannotTakeTheCodeOfAnother(): void
    {
        $status = $this->createFixtureFactory()->orderStatus(['code' => 'awaiting_parts']);

        $response = $this->jsonRequest('PATCH', '/api/admin/order_statutes/'.$status->getId(), ['code' => OrderStatus::CODE_PAID], $this->authenticateAsAdmin(), 'merge-patch+json');

        self::assertSame(422, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame('awaiting_parts', $this->stored($status->getId())?->getCode());
    }

    public function testAStatusNobodyUsesIsDeletedAndAProtectedOneIsNot(): void
    {
        $status = $this->createFixtureFactory()->orderStatus();
        $token = $this->authenticateAsAdmin();

        $deleted = $this->jsonRequest('DELETE', '/api/admin/order_statutes/'.$status->getId(), token: $token);
        self::assertSame(204, $deleted->getStatusCode(), (string) $deleted->getContent());
        self::assertNull($this->stored($status->getId()));

        $paid = OrderStatusQuery::create()->findOneByCode(OrderStatus::CODE_PAID);
        self::assertInstanceOf(OrderStatus::class, $paid);

        $refused = $this->jsonRequest('DELETE', '/api/admin/order_statutes/'.$paid->getId(), token: $token);
        self::assertSame(409, $refused->getStatusCode(), (string) $refused->getContent());
        self::assertNotNull($this->stored($paid->getId()));
    }

    private function stored(int $id): ?OrderStatus
    {
        OrderStatusTableMap::clearInstancePool();

        return OrderStatusQuery::create()->findPk($id);
    }
}
