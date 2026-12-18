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

namespace Thelia\Tests\Integration\Api;

use Thelia\Api\Resource\Order;
use Thelia\Model\Order as OrderModel;
use Thelia\Test\IntegrationTestCase;

/**
 * An order read through the API gives the amounts of the order model: the goods it states before the
 * discount are the goods the model charged, whatever PHP the shop runs.
 */
final class OrderResourceTotalRoundingTest extends IntegrationTestCase
{
    /**
     * 0.7 kg at 0.75 is 0.52499999999999991: the model charges 0.53 for the line and 0.53 for a postage
     * of the same weight, and the API has to take the one from the other back to 0.53.
     */
    public function testTheGoodsBeforeTheDiscountOfAnOrderReadThroughTheApiAreThoseOfTheModel(): void
    {
        $order = $this->orderOfAMeasuredLine(postage: '0.525');
        $resource = $this->resourceOf($order);
        $resource->setPostage(0.75 * 0.7);
        $resource->setDiscount(0.0);

        self::assertSame(1.06, $resource->getTotalAmount());
        self::assertSame($order->getTotalAmountWithTaxesAfterDiscount(), $resource->getTotalAmountWithTaxBeforeDiscount());
        self::assertSame(0.53, $resource->getTotalAmountWithTaxBeforeDiscount());
    }

    /**
     * A discount computed from a measure carries the same half cent: with nothing else in the order,
     * the goods before the discount are that discount, to the cent.
     */
    public function testADiscountComputedFromAMeasureIsTakenBackToTheCent(): void
    {
        $resource = new Order();
        $resource->setId(2147483000);
        $resource->setPostage(0.0);
        $resource->setDiscount(0.75 * 0.7);

        self::assertSame(0.53, $resource->getTotalAmountWithTaxBeforeDiscount());
    }

    /**
     * A discount of 1.5 % of 0.333333 is 0.004999995, 0.0000005 below half a cent: stored at six
     * decimals it is 0.005, and the goods before the discount are that discount, 0.01.
     */
    public function testADiscountOfSevenDecimalsJustBelowHalfACentIsTakenUpToTheCent(): void
    {
        $resource = new Order();
        $resource->setId(2147483000);
        $resource->setPostage(0.0);
        $resource->setDiscount(0.333333 * 0.015);

        self::assertSame(0.01, $resource->getTotalAmountWithTaxBeforeDiscount());
    }

    private function orderOfAMeasuredLine(string $postage): OrderModel
    {
        $factory = $this->createFixtureFactory();
        $order = $factory->order(overrides: ['postage' => $postage]);
        $factory->orderProduct($order, ['quantity' => 0.7, 'price' => '0.75', 'promoPrice' => '0.75']);
        OrderModel::forgetCachedTotals((int) $order->getId());

        return $order;
    }

    private function resourceOf(OrderModel $order): Order
    {
        $resource = new Order();
        $resource->setId((int) $order->getId());
        $resource->setPropelModel($order);

        return $resource;
    }
}
