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

namespace Thelia\Tests\Integration\OrderApproval;

use Symfony\Component\HttpFoundation\Request;
use Thelia\Core\Event\Cart\CartEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Core\HttpFoundation\Request as TheliaRequest;
use Thelia\Domain\OrderApproval\Exception\OrderApprovalLinesUnavailableException;
use Thelia\Domain\OrderApproval\Service\OrderApprovalLinks;
use Thelia\Domain\SaleUnit\Resolver\DomainSaleUnitResolver;
use Thelia\Domain\SaleUnit\SaleUnitActivityChecker;
use Thelia\Domain\SaleUnit\SaleUnitContext;
use Thelia\Model\Cart;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Customer;
use Thelia\Model\OrderApprovalRequest;
use Thelia\Model\SaleUnit;
use Thelia\Model\SaleUnitProductSaleElementsQuery;

/**
 * An order approved for a sale unit on its own domain stays an order of that unit: judged on its
 * stock, resumed on its domain and placed for it, wherever the approver decides from.
 */
final class OrderApprovalSaleUnitTest extends OrderApprovalTestCase
{
    private bool $wasAdminEnv = false;

    protected function setUp(): void
    {
        parent::setUp();

        $this->wasAdminEnv = TheliaRequest::$isAdminEnv;
        TheliaRequest::$isAdminEnv = false;
        $this->getService(SaleUnitActivityChecker::class)->reset();
        ConfigQuery::write('check-available-stock', '1');
        ConfigQuery::write('url_site', 'https://www.example.com');
        ConfigQuery::resetCache();
    }

    protected function tearDown(): void
    {
        $this->getService(SaleUnitContext::class)->reset();
        $this->getService(SaleUnitActivityChecker::class)->reset();
        TheliaRequest::$isAdminEnv = $this->wasAdminEnv;
        ConfigQuery::resetCache();

        parent::tearDown();
    }

    public function testTheApprovedOrderIsAnOrderOfTheUnit(): void
    {
        [$buyer, $approver] = $this->buyerAndApprover();
        $unit = $this->fixtures->saleUnit(['url' => 'lyon.example.com']);
        $request = $this->submit($this->cartOfTheUnit($buyer, $unit, unitStock: 50.0), $buyer);
        $this->getService(SaleUnitContext::class)->reset();
        $this->accept($request, $approver);

        $url = $this->resumeUrl($request);
        $followed = $this->getService(DomainSaleUnitResolver::class)->resolve(Request::create($url));
        self::assertSame($unit->getId(), $followed?->getId(), 'The link opens the domain of the unit: '.$url);

        $rebuilt = $this->resume($request, $buyer);
        $this->getService(SaleUnitContext::class)->setSaleUnit($followed);
        $this->dispatcher->dispatch(new CartEvent($rebuilt), TheliaEvents::CART_FOLLOW_SALE_UNIT);
        $order = $this->place($rebuilt, $buyer);

        self::assertSame($unit->getId(), $order->getSaleUnitId());
        self::assertSame((int) $order->getId(), (int) $this->fresh($request)->getOrderId());
    }

    public function testTheStockTheUnitLacksIsNotTheNationalOne(): void
    {
        [$buyer, $approver] = $this->buyerAndApprover();
        $unit = $this->fixtures->saleUnit(['url' => 'lyon.example.com']);
        $request = $this->submit($this->cartOfTheUnit($buyer, $unit, unitStock: 50.0, nationalStock: 100.0), $buyer);
        $this->unitStockOf($unit, $request, 0.0);
        $this->getService(SaleUnitContext::class)->reset();

        $this->expectException(OrderApprovalLinesUnavailableException::class);

        try {
            $this->accept($request, $approver);
        } finally {
            self::assertNull($this->getService(SaleUnitContext::class)->getSaleUnit(), 'The approver is left on the unit they were on.');
        }
    }

    public function testTheLinkKeepsTheAddressOfTheShopButItsDomain(): void
    {
        $links = $this->getService(OrderApprovalLinks::class);
        $request = (new OrderApprovalRequest())->setId(42)->setSaleUnitId($this->fixtures->saleUnit(['url' => 'lyon.example.com'])->getId());
        ConfigQuery::write('url_site', 'https://www.example.com:8443/boutique/');

        self::assertStringStartsWith('https://lyon.example.com:8443/boutique/checkout/approval/resume?', $links->resumeUrl($request));
        self::assertStringStartsWith('https://www.example.com:8443/boutique/', $links->viewUrl($request), 'A decision is made on the shop.');
    }

    public function testTheRequestOfAUnitTurnedOffIsResumedOnTheShop(): void
    {
        $request = (new OrderApprovalRequest())->setId(42)->setSaleUnitId($this->fixtures->saleUnit(['url' => 'lyon.example.com', 'active' => false])->getId());

        self::assertStringStartsWith('https://www.example.com/', $this->getService(OrderApprovalLinks::class)->resumeUrl($request));
    }

    public function testTheRequestOfAUnitTurnedOffIsJudgedOnTheStockOfTheShop(): void
    {
        [$buyer, $approver] = $this->buyerAndApprover();
        $unit = $this->fixtures->saleUnit(['url' => 'lyon.example.com']);
        $request = $this->submit($this->cartOfTheUnit($buyer, $unit, unitStock: 50.0, nationalStock: 100.0), $buyer);
        $this->unitStockOf($unit, $request, 0.0);
        $unit->setActive(false)->save($this->getPropelConnection());
        $this->getService(SaleUnitContext::class)->reset();

        self::assertSame('accepted', $this->accept($request, $approver)->getStatus());
    }

    private function cartOfTheUnit(Customer $buyer, SaleUnit $unit, float $unitStock, float $nationalStock = 0.0): Cart
    {
        $cart = $this->readyCart($buyer, '300');
        $saleElements = $cart->getCartItems()->getFirst()->getProductSaleElements();
        $saleElements->setQuantity($nationalStock)->save($this->getPropelConnection());
        $this->fixtures->saleUnitProductSaleElements($unit, $saleElements, $unitStock);
        $this->fixtures->saleUnitProductPrice($unit, $saleElements, $cart->getCurrency(), 300.0);
        $this->getService(SaleUnitContext::class)->setSaleUnit($unit);
        $cart->setSaleUnitId($unit->getId())->save($this->getPropelConnection());

        return $cart;
    }

    private function unitStockOf(SaleUnit $unit, OrderApprovalRequest $request, float $quantity): void
    {
        $item = $request->getOrderApprovalRequestItems()->getFirst();
        SaleUnitProductSaleElementsQuery::create()
            ->filterBySaleUnitId($unit->getId())
            ->filterByProductSaleElementsId($item->getProductSaleElementsId())
            ->findOne()
            ?->setQuantity((string) $quantity)
            ->save($this->getPropelConnection());
    }
}
