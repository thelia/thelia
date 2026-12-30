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

use Thelia\Domain\Catalog\Bundle\BundleCompositionService;
use Thelia\Domain\Catalog\Stock\OutOfStockPolicy;
use Thelia\Domain\OrderApproval\Exception\OrderApprovalLinesUnavailableException;
use Thelia\Domain\OrderApproval\OrderApprovalStatus;
use Thelia\Model\Cart;
use Thelia\Model\ConfigQuery;
use Thelia\Model\ProductSaleElements;
use Thelia\Tests\Integration\Domain\Catalog\Bundle\BuildsBundles;
use Thelia\Tests\Support\Order\PlacesBundleOrders;

/**
 * An acceptance asks of each line what the cart asked when it was added: whether the shop can
 * still supply it.
 */
final class OrderApprovalAvailabilityTest extends OrderApprovalTestCase
{
    use BuildsBundles;
    use PlacesBundleOrders;

    protected function setUp(): void
    {
        parent::setUp();

        ConfigQuery::write('check-available-stock', '1');
    }

    public function testABundleIsSuppliedByItsComponents(): void
    {
        [$buyer, $approver] = $this->buyerAndApprover('5.000000');
        $example = $this->exampleBundle($this->fixtures, $this->getService(BundleCompositionService::class));
        $cart = $this->readyCart($buyer, '10');
        $cart->getCartItems()->getFirst()->delete();
        $this->addBundleLine($cart, $example['bundle'], [(int) $example['bike']->getId() => '1', (int) $example['helmet']->getId() => '2', (int) $example['lock']->getId() => '1']);
        $cart->clearCartItems();
        $request = $this->submit($cart, $buyer);

        $this->accept($request, $approver);

        self::assertSame(OrderApprovalStatus::Accepted->value, $this->fresh($request)->getStatus());
    }

    public function testAProductSoldBelowZeroIsAccepted(): void
    {
        [$buyer, $approver] = $this->buyerAndApprover();
        $cart = $this->readyCart($buyer, '300');
        $this->soldIn($cart)->setQuantity(0)->setOutOfStockPolicy(OutOfStockPolicy::Unlimited->value)->save($this->getPropelConnection());
        $request = $this->submit($cart, $buyer);

        $this->accept($request, $approver);

        self::assertSame(OrderApprovalStatus::Accepted->value, $this->fresh($request)->getStatus());
    }

    public function testAProductThatRanOutIsStillRefused(): void
    {
        [$buyer, $approver] = $this->buyerAndApprover();
        $cart = $this->readyCart($buyer, '300');
        $saleElements = $this->soldIn($cart);
        $request = $this->submit($cart, $buyer);
        $saleElements->setQuantity(0)->setOutOfStockPolicy(OutOfStockPolicy::Refuse->value)->save($this->getPropelConnection());

        $this->expectException(OrderApprovalLinesUnavailableException::class);

        $this->accept($request, $approver);
    }

    private function soldIn(Cart $cart): ProductSaleElements
    {
        return $cart->getCartItems()->getFirst()->getProductSaleElements();
    }
}
