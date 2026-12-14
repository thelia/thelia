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

namespace Thelia\Tests\Unit\Domain\Purchasing;

use PHPUnit\Framework\TestCase;
use Thelia\Domain\Purchasing\Enum\SupplierSendingMode;
use Thelia\Domain\Purchasing\Supplier\LeadTime;

final class LeadTimeTest extends TestCase
{
    public function testTheOwnLeadTimeOfTheLinkWins(): void
    {
        $leadTime = LeadTime::resolve(3, 10);

        self::assertSame(3, $leadTime->days);
        self::assertTrue($leadTime->known);
    }

    public function testTheLeadTimeOfTheSupplierIsTheFallback(): void
    {
        $leadTime = LeadTime::resolve(null, 10);

        self::assertSame(10, $leadTime->days);
        self::assertTrue($leadTime->known);
    }

    public function testNoLeadTimeAtAllIsZeroDaysMarkedUnknown(): void
    {
        $leadTime = LeadTime::resolve(null, null);

        self::assertSame(0, $leadTime->days);
        self::assertFalse($leadTime->known);
    }

    public function testNoLeadTimeAtAllTakesTheDefaultOfTheShopMarkedEstimated(): void
    {
        $leadTime = LeadTime::resolve(null, null, 7);

        self::assertSame(7, $leadTime->days);
        self::assertFalse($leadTime->known);
        self::assertTrue($leadTime->isEstimated());
    }

    public function testADefaultOfZeroDaysIsTheDeliveryTheSameDayNotAnEstimate(): void
    {
        $leadTime = LeadTime::resolve(null, null, 0);

        self::assertSame(0, $leadTime->days);
        self::assertFalse($leadTime->known);
        self::assertFalse($leadTime->isEstimated(), 'shown as an unknown lead time, as before the default');
    }

    public function testALeadTimeOfTheLinkOrOfTheSupplierWinsOverTheDefault(): void
    {
        self::assertSame([10, true, false], [LeadTime::resolve(null, 10, 7)->days, LeadTime::resolve(null, 10, 7)->known, LeadTime::resolve(null, 10, 7)->isEstimated()]);
        self::assertSame([0, true, false], [LeadTime::resolve(0, null, 7)->days, LeadTime::resolve(0, null, 7)->known, LeadTime::resolve(0, null, 7)->isEstimated()], 'a zero entered on the link is known');
    }

    public function testAZeroOwnLeadTimeIsKnownAndStillWins(): void
    {
        $leadTime = LeadTime::resolve(0, 10);

        self::assertSame(0, $leadTime->days);
        self::assertTrue($leadTime->known);
    }

    public function testAnUnknownSendingModeFallsBackOnManual(): void
    {
        self::assertSame(SupplierSendingMode::Automatic, SupplierSendingMode::fromStored('automatic'));
        self::assertSame(SupplierSendingMode::Manual, SupplierSendingMode::fromStored('whatever'));
        self::assertSame(SupplierSendingMode::Manual, SupplierSendingMode::fromStored(null));
    }
}
