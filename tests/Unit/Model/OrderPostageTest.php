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

namespace Thelia\Tests\Unit\Model;

use PHPUnit\Framework\TestCase;
use Thelia\Model\OrderPostage;

final class OrderPostageTest extends TestCase
{
    public function testConstructorAssignsItsArguments(): void
    {
        $postage = new OrderPostage(10.0, 2.0, 'TVA 20%');

        $this->assertSame(10.0, $postage->getAmount());
        $this->assertSame(2.0, $postage->getAmountTax());
        $this->assertSame('TVA 20%', $postage->getTaxRuleTitle());
        $this->assertSame(8.0, $postage->getUntaxedAmount());
    }

    public function testConstructorDefaultsToNull(): void
    {
        $postage = new OrderPostage();

        $this->assertNull($postage->getAmount());
        $this->assertNull($postage->getAmountTax());
        $this->assertNull($postage->getTaxRuleTitle());
    }

    public function testConstructorRoundsTheTaxAmount(): void
    {
        $postage = new OrderPostage(10.0, 1.999);

        $this->assertSame(2.0, $postage->getAmountTax());
    }

    /**
     * 10.00 of postage at 20% VAT carries 1.6666... of tax: it is kept to the cent,
     * rounded to the nearest, whether it comes through the constructor or the setter.
     */
    public function testTheTaxOfAPostageIsKeptToTheNearestCent(): void
    {
        $tax = 10.0 - 10.0 / 1.2;

        $constructed = new OrderPostage(10.0, $tax);
        $set = new OrderPostage(10.0);
        $set->setAmountTax($tax);

        $this->assertSame(1.67, $constructed->getAmountTax());
        $this->assertSame(1.67, $set->getAmountTax());
        $this->assertEqualsWithDelta(8.33, $set->getUntaxedAmount(), 0.001);
    }

    public function testATaxBelowHalfACentIsRoundedDown(): void
    {
        $constructed = new OrderPostage(5.0, 0.834);
        $set = new OrderPostage(5.0);
        $set->setAmountTax(0.834);

        $this->assertSame(0.83, $constructed->getAmountTax());
        $this->assertSame(0.83, $set->getAmountTax());
    }

    public function testLoadFromPostageAcceptsAFloat(): void
    {
        $postage = OrderPostage::loadFromPostage(12.5);

        $this->assertSame(12.5, $postage->getAmount());
    }

    public function testLoadFromPostageReturnsTheSameInstance(): void
    {
        $original = new OrderPostage(5.0);

        $this->assertSame($original, OrderPostage::loadFromPostage($original));
    }

    public function testSetAmountTaxKeepsNull(): void
    {
        $postage = new OrderPostage();
        $postage->setAmountTax(null);

        $this->assertNull($postage->getAmountTax());
    }

    public function testATaxComputedAtHalfACentIsRoundedUp(): void
    {
        // 0.75 x 0.7 is 0.52499999… as a float: PHP 8.4 rounds it to 0.52, the cent is 0.53.
        $constructed = new OrderPostage(10.0, 0.75 * 0.7);
        $set = new OrderPostage(10.0);
        $set->setAmountTax(0.75 * 0.7);

        $this->assertSame(0.53, $constructed->getAmountTax());
        $this->assertSame(0.53, $set->getAmountTax());
    }

    public function testATaxWithSevenDecimalsJustBelowHalfACentIsRoundedUp(): void
    {
        // 0.333333 x 0.015 is 0.004999995, 0.0000005 below half a cent: stored at six decimals it is 0.005, the cent is 0.01.
        $constructed = new OrderPostage(10.0, 0.333333 * 0.015);
        $set = new OrderPostage(10.0);
        $set->setAmountTax(0.333333 * 0.015);

        $this->assertSame(0.01, $constructed->getAmountTax());
        $this->assertSame(0.01, $set->getAmountTax());
    }
}
