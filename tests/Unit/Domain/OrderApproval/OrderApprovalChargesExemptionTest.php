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

namespace Thelia\Tests\Unit\Domain\OrderApproval;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Thelia\Domain\OrderApproval\DTO\OrderApprovalCharges;
use Thelia\Domain\OrderApproval\DTO\OrderApprovalLineView;
use Thelia\Model\OrderApprovalRequest;

/**
 * A buyer exempted of VAT pays the postage without its tax, though the request keeps it as quoted.
 */
final class OrderApprovalChargesExemptionTest extends TestCase
{
    #[DataProvider('totals')]
    public function testTheDeliveryIsTheOneTheTotalCounts(string $total, string $taxedUnitPrice, string $delivery): void
    {
        $request = (new OrderApprovalRequest())
            ->setPostage('12.000000')
            ->setPostageTax('2.000000')
            ->setDiscount('0.000000')
            ->setTotalAmount($total);

        $line = new OrderApprovalLineView(1, 0, 1, 1, 'REF', null, 'Product', 1.0, '100.000000', $taxedUnitPrice, $taxedUnitPrice, null, null, OrderApprovalLineView::AVAILABLE);

        self::assertSame($delivery, OrderApprovalCharges::of($request, [$line])->deliveryAmount);
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function totals(): iterable
    {
        yield 'exempted buyer' => ['110.000000', '100.000000', '10.000000'];
        yield 'buyer who pays the tax' => ['132.000000', '120.000000', '12.000000'];
        yield 'untaxed goods, taxed delivery' => ['112.000000', '100.000000', '12.000000'];
    }
}
