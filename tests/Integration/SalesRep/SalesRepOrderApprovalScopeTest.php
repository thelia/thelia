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

namespace Thelia\Tests\Integration\SalesRep;

use Thelia\Domain\OrderApproval\DTO\OrderApprovalListFilter;
use Thelia\Domain\OrderApproval\Service\OrderApprovalReader;
use Thelia\Domain\Sales\Service\SalesRepPortfolioManager;
use Thelia\Tests\Integration\OrderApproval\OrderApprovalTestCase;

/**
 * The back office list of the approval requests, and its counter, given the administrator of a
 * sales representative, hold the requests of the customers of its portfolio only. The reader
 * called without administrator, as the front side does, is unchanged.
 */
final class SalesRepOrderApprovalScopeTest extends OrderApprovalTestCase
{
    public function testTheAdminListAndCounterOfARepresentativeHoldItsPortfolioOnly(): void
    {
        [$buyer] = $this->buyerAndApprover();
        [$otherBuyer] = $this->buyerAndApprover();
        $mine = $this->submit($this->readyCart($buyer, '300'), $buyer);
        $theirs = $this->submit($this->readyCart($otherBuyer, '300'), $otherBuyer);

        $rep = $this->fixtures->admin();
        $rep->setIsSalesRep(1)->save();
        $this->getService(SalesRepPortfolioManager::class)->assignCustomers((int) $rep->getId(), [(int) $buyer->getId()]);
        $plain = $this->fixtures->admin();
        $reader = $this->getService(OrderApprovalReader::class);

        $scoped = $reader->list(new OrderApprovalListFilter(), (int) $rep->getId());
        self::assertSame([(int) $mine->getId()], array_map(static fn ($summary): int => $summary->id, $scoped->items));
        self::assertSame(1, $scoped->total);
        self::assertSame(1, $reader->pendingCount(null, (int) $rep->getId()));

        foreach ([null, (int) $plain->getId()] as $adminId) {
            $ids = array_map(static fn ($summary): int => $summary->id, $reader->list(new OrderApprovalListFilter(perPage: 100), $adminId)->items);

            self::assertContains((int) $mine->getId(), $ids);
            self::assertContains((int) $theirs->getId(), $ids);
            self::assertGreaterThanOrEqual(2, $reader->pendingCount(null, $adminId));
        }
    }
}
