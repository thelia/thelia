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

use PHPUnit\Framework\Attributes\DataProvider;
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Model\Order;
use Thelia\Model\OrderCoupon;
use Thelia\Model\OrderProduct;
use Thelia\Model\OrderProductTax;
use Thelia\Model\OrderStatus;
use Thelia\Model\OrderStatusQuery;
use Thelia\Test\ApiTestCase;
use Thelia\Test\FixtureFactory;

/**
 * The lines, the coupons and the amounts of a placed order are changed with the right to edit
 * orders, by the API as on the screen; the right on the orders moves everything else.
 */
final class OrderEditRightApiTest extends ApiTestCase
{
    private const array ALL_ACCESSES = [AccessManager::VIEW, AccessManager::CREATE, AccessManager::UPDATE, AccessManager::DELETE];

    private FixtureFactory $factory;

    private Order $order;

    private OrderProduct $line;

    private OrderProduct $otherLine;

    private OrderProductTax $tax;

    private OrderCoupon $coupon;

    protected function setUp(): void
    {
        parent::setUp();

        $this->factory = $this->createFixtureFactory();
        $this->order = $this->factory->order();
        $this->line = $this->factory->orderProduct($this->order);
        $this->otherLine = $this->factory->orderProduct($this->order);
        $this->tax = $this->taxOf($this->line);
        // The order is only written with a tax on each of its lines.
        $this->taxOf($this->otherLine);
        $this->coupon = $this->factory->orderCoupon($this->order, $this->factory->coupon());
        $this->coupon->setSerializedConditions('W10=')->save($this->getPropelConnection());
    }

    /**
     * @return iterable<string, array{string, string, array<string, mixed>}>
     */
    public static function writesOfTheRows(): iterable
    {
        yield 'the price of a line' => ['PATCH', 'line', ['price' => 1.0]];
        yield 'a line removed' => ['DELETE', 'line', []];
        yield 'the tax of a line' => ['PATCH', 'tax', ['amount' => 0.5]];
        yield 'the tax of a line removed' => ['DELETE', 'tax', []];
        yield 'a coupon removed' => ['DELETE', 'coupon', []];
    }

    /**
     * @param array<string, mixed> $payload
     */
    #[DataProvider('writesOfTheRows')]
    public function testARowOfTheOrderIsWrittenWithTheRightToEditOnly(string $method, string $row, array $payload): void
    {
        $url = $this->urlOf($row);
        $before = $this->amounts();

        self::assertSame(200, $this->send('GET', $url, [], $this->onOrders())->getStatusCode(), 'Reading asks for the right on the orders.');
        self::assertSame(403, $this->send($method, $url, $payload, $this->onOrders())->getStatusCode());
        self::assertSame($before, $this->amounts());

        self::assertTrue($this->send($method, $url, $payload, $this->onEdition())->isSuccessful());
        self::assertNotSame($before, $this->amounts());
    }

    #[DataProvider('collections')]
    public function testARowIsNotAddedWithTheRightOnTheOrders(string $collection): void
    {
        self::assertSame(200, $this->send('GET', '/api/admin/'.$collection, [], $this->onOrders())->getStatusCode());
        self::assertSame(403, $this->send('POST', '/api/admin/'.$collection, [], $this->onOrders())->getStatusCode());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function collections(): iterable
    {
        yield 'lines' => ['order_products'];
        yield 'taxes' => ['order_product_taxes'];
        yield 'coupons' => ['order_coupons'];
    }

    /**
     * @return iterable<string, array{\Closure(self): array<string, mixed>}>
     */
    public static function editionsThroughTheOrder(): iterable
    {
        yield 'discount' => [static fn (): array => ['discount' => 3.0]];
        yield 'postage' => [static fn (): array => ['postage' => 1.0]];
        yield 'rate of the currency' => [static fn (): array => ['currencyRate' => 2.0]];
        yield 'a line left out' => [static fn (self $test): array => ['orderProducts' => [$test->urlOf('line')]]];
        yield 'a line of another order' => [static function (self $test): array {
            $foreign = $test->factory->orderProduct($test->factory->order());
            $test->taxOf($foreign);

            return ['orderProducts' => [$test->urlOf('line'), $test->urlOf('otherLine'), '/api/admin/order_products/'.$foreign->getId()]];
        }];
        yield 'the price of a line sent in full' => [static fn (self $test): array => ['orderProducts' => [['price' => 1.0] + $test->read()['orderProducts'][0] + ['virtual' => false], $test->urlOf('otherLine')]]];
        yield 'the quantity of a line sent in full' => [static fn (self $test): array => ['orderProducts' => [['quantity' => 9] + $test->read()['orderProducts'][0] + ['virtual' => false], $test->urlOf('otherLine')]]];
        yield 'the tax of a line sent in full' => [static function (self $test): array {
            $line = $test->read()['orderProducts'][0] + ['virtual' => false];
            $line['orderProductTaxes'][0]['amount'] = 0.1;

            return ['orderProducts' => [$line, $test->urlOf('otherLine')]];
        }];
        yield 'the coupons emptied' => [static fn (): array => ['orderCoupons' => []]];
    }

    /**
     * @param \Closure(self): array<string, mixed> $payload
     */
    #[DataProvider('editionsThroughTheOrder')]
    public function testTheOrderIsNoWayAroundTheRightToEdit(\Closure $payload): void
    {
        $body = $payload($this);
        $before = $this->amounts();

        $response = $this->send('PATCH', $this->urlOf('order'), $body, $this->onOrders());
        self::assertSame(403, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame($before, $this->amounts());

        $response = $this->send('PATCH', $this->urlOf('order'), $body, $this->onBoth());
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        self::assertNotSame($before, $this->amounts());
    }

    /**
     * An order cancelled and edited in one request is refused before the status moves.
     */
    public function testARefusedEditionMovesNoStatus(): void
    {
        $response = $this->send('PATCH', $this->urlOf('order'), ['discount' => 3.0, 'orderStatus' => $this->statusIri(OrderStatus::CODE_CANCELED)], $this->onOrders());

        self::assertSame(403, $response->getStatusCode());
        self::assertSame(OrderStatus::CODE_NOT_PAID, OrderStatusQuery::create()->findPk($this->stored('status_id'))?->getCode());
    }

    /**
     * What an ERP or a logistics tool does with the right on the orders alone.
     */
    public function testTheRightOnTheOrdersStillMovesTheStatusAndTheReferences(): void
    {
        $before = $this->amounts();
        $lines = [$this->urlOf('line'), $this->urlOf('otherLine')];

        foreach ([
            ['deliveryRef' => 'TRACK-1'],
            ['deliveryRef' => 'TRACK-2', 'orderProducts' => $lines],
            ['transactionRef' => 'TR-1', 'orderProducts' => $lines],
            ['orderStatus' => $this->statusIri(OrderStatus::CODE_PAID), 'orderProducts' => $lines],
        ] as $payload) {
            $response = $this->send('PATCH', $this->urlOf('order'), $payload, $this->onOrders());
            self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        }

        self::assertSame('TRACK-2', $this->stored('delivery_ref'));
        self::assertSame('TR-1', $this->stored('transaction_ref'));
        self::assertSame(OrderStatus::CODE_PAID, OrderStatusQuery::create()->findPk($this->stored('status_id'))?->getCode());
        self::assertSame($before, $this->amounts());
    }

    /**
     * A client that replaces the whole order sends back what it read, its own change aside.
     */
    public function testTheOrderSentBackAsItWasReadIsNoEdition(): void
    {
        $this->coupon->delete($this->getPropelConnection());
        $order = $this->read();
        // Asked for by the write, left out of the read.
        $order['orderProducts'] = array_map(static fn (array $line): array => $line + ['virtual' => false], $order['orderProducts']);
        $before = $this->amounts();

        $response = $this->send('PUT', $this->urlOf('order'), ['deliveryRef' => 'TRACK-3'] + $order, $this->onOrders());
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame('TRACK-3', $this->stored('delivery_ref'));
        self::assertSame($before, $this->amounts());

        foreach ([
            ['postageTax' => 0.5],
            ['orderProducts' => [['price' => 1.0] + $order['orderProducts'][0], $order['orderProducts'][1]]],
            ['orderProducts' => [['orderProductTaxes' => [['amount' => 0.1] + $order['orderProducts'][0]['orderProductTaxes'][0]]] + $order['orderProducts'][0], $order['orderProducts'][1]]],
        ] as $edition) {
            self::assertSame(403, $this->send('PUT', $this->urlOf('order'), $edition + $order, $this->onOrders())->getStatusCode(), (string) json_encode($edition));
        }

        self::assertSame($before, $this->amounts());
    }

    public function testPlacingAnOrderDoesNotTakeTheLinesOfAnother(): void
    {
        $body = $this->read();
        unset($body['@id'], $body['id']);
        $before = $this->amounts();

        self::assertSame(403, $this->send('POST', '/api/admin/orders', $body, $this->onOrders())->getStatusCode());
        self::assertSame($before, $this->amounts());
    }

    private function taxOf(OrderProduct $line): OrderProductTax
    {
        $tax = (new OrderProductTax())->setOrderProductId($line->getId())->setTitle('VAT')->setDescription('VAT 20 %')->setAmount('2');
        $tax->save($this->getPropelConnection());

        return $tax;
    }

    private function urlOf(string $row): string
    {
        return match ($row) {
            'order' => '/api/admin/orders/'.$this->order->getId(),
            'line' => '/api/admin/order_products/'.$this->line->getId(),
            'otherLine' => '/api/admin/order_products/'.$this->otherLine->getId(),
            'tax' => '/api/admin/order_product_taxes/'.$this->tax->getId(),
            'coupon' => '/api/admin/order_coupons/'.$this->coupon->getId(),
        };
    }

    private function statusIri(string $code): string
    {
        return '/api/admin/order_statutes/'.OrderStatusQuery::create()->findOneByCode($code)?->getId();
    }

    /**
     * @return array<string, mixed>
     */
    private function read(): array
    {
        return json_decode((string) $this->send('GET', $this->urlOf('order'), [], $this->authenticateAsAdmin())->getContent(), true);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function send(string $method, string $url, array $payload, string $token): \Symfony\Component\HttpFoundation\Response
    {
        return $this->jsonRequest($method, $url, $payload, $token, 'PATCH' === $method ? 'merge-patch+json' : 'jsonld');
    }

    private function onOrders(): string
    {
        return $this->authenticateAsAdmin($this->factory->restrictedAdmin([AdminResources::ORDER => self::ALL_ACCESSES]));
    }

    private function onEdition(): string
    {
        return $this->authenticateAsAdmin($this->factory->restrictedAdmin([AdminResources::ORDER_EDIT => [AccessManager::UPDATE]]));
    }

    private function onBoth(): string
    {
        return $this->authenticateAsAdmin($this->factory->restrictedAdmin([AdminResources::ORDER => self::ALL_ACCESSES, AdminResources::ORDER_EDIT => [AccessManager::UPDATE]]));
    }

    private function stored(string $column): mixed
    {
        return $this->getPropelConnection()->query(\sprintf('SELECT `%s` FROM `order` WHERE `id` = %d', $column, $this->order->getId()))->fetchColumn();
    }

    /**
     * Read from the database: every amount of the order, of its lines, of their taxes and of its coupons.
     *
     * @return list<list<array<string, mixed>>>
     */
    private function amounts(): array
    {
        $id = (int) $this->order->getId();

        return array_map(fn (string $sql): array => $this->getPropelConnection()->query($sql)->fetchAll(\PDO::FETCH_ASSOC), [
            'SELECT `discount`, `postage`, `postage_tax`, `currency_rate` FROM `order` WHERE `id` = '.$id,
            'SELECT `id`, `quantity`, `price`, `promo_price` FROM `order_product` WHERE `order_id` = '.$id.' ORDER BY `id`',
            'SELECT `tax`.`id`, `tax`.`amount` FROM `order_product_tax` `tax` INNER JOIN `order_product` `line` ON `line`.`id` = `tax`.`order_product_id` WHERE `line`.`order_id` = '.$id.' ORDER BY `tax`.`id`',
            'SELECT `id`, `amount` FROM `order_coupon` WHERE `order_id` = '.$id.' ORDER BY `id`',
        ]);
    }
}
