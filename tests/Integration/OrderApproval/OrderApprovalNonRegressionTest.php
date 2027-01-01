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

use Thelia\Model\Order;
use Thelia\Tests\Support\Order\RecordsStatements;

/**
 * A customer who belongs to no company goes from the cart to the payment as before: the approval
 * asks the database nothing about them, beyond the one membership lookup the checkout already made.
 */
final class OrderApprovalNonRegressionTest extends OrderApprovalTestCase
{
    use RecordsStatements;

    public function testACustomerWithoutACompanyIsPlacedWithoutAStatementOfTheApproval(): void
    {
        $customer = $this->customer();
        $cart = $this->readyCart($customer, '5000');

        $statements = $this->statementsDuring(fn (): Order => $this->place($cart, $customer));

        self::assertNotEmpty($statements, 'The statements were recorded.');
        self::assertSame([], array_values(array_filter($statements, static fn (string $sql): bool => 1 === preg_match('/\b(FROM|INTO|UPDATE|JOIN)\s+`?order_approval_request/i', $sql))));
        self::assertCount(1, array_filter($statements, static fn (string $sql): bool => 1 === preg_match('/\bFROM\s+`?company_customer`?/i', $sql)), 'The membership is looked up once, as before.');
    }
}
