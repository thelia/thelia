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

namespace Thelia\Domain\Credit\PersonalData;

use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\Propel;
use Thelia\Domain\Customer\Service\CustomerPersonalDataProviderInterface;
use Thelia\Model\Customer;
use Thelia\Model\Map\OrderSettlementTableMap;
use Thelia\Model\OrderSettlementQuery;

/**
 * The payments recorded on the orders of a customer, in the export of their personal data. When
 * the account is anonymized the payments stay with the orders, with their amounts and their
 * reference, which the accounting needs, without what an administrator wrote about them.
 */
final readonly class OrderSettlementPersonalDataProvider implements CustomerPersonalDataProviderInterface
{
    public const string SECTION_NAME = 'order_settlements';

    public function getPersonalDataSectionName(): string
    {
        return self::SECTION_NAME;
    }

    public function exportPersonalData(Customer $customer): array
    {
        $settlements = OrderSettlementQuery::create()
            ->useOrderQuery()
                ->filterByCustomerId((int) $customer->getId())
            ->endUse()
            ->orderById()
            ->find();

        $export = [];

        foreach ($settlements as $settlement) {
            $export[] = [
                'order_reference' => $settlement->getOrder()?->getRef(),
                'amount' => $settlement->getAmount(),
                'currency' => $settlement->getCurrency()?->getCode(),
                'paid_at' => $settlement->getPaidAt()?->format('Y-m-d'),
                'method' => $settlement->getMethod(),
                'reference' => $settlement->getReference(),
                'note' => $settlement->getNote(),
                'cancelled_at' => $settlement->getCancelledAt()?->format(\DATE_ATOM),
                'cancel_reason' => $settlement->getCancelReason(),
            ];
        }

        return $export;
    }

    public function anonymizePersonalData(Customer $customer): void
    {
        $connection = Propel::getWriteConnection(OrderSettlementTableMap::DATABASE_NAME);
        $settlementIds = OrderSettlementQuery::create()
            ->useOrderQuery()
                ->filterByCustomerId((int) $customer->getId())
            ->endUse()
            ->select('Id')
            ->find($connection)
            ->toArray();

        if ([] === $settlementIds) {
            return;
        }

        OrderSettlementQuery::create()
            ->filterById($settlementIds, Criteria::IN)
            ->update(['Note' => null, 'CancelReason' => null], $connection);
        OrderSettlementTableMap::clearInstancePool();
    }
}
