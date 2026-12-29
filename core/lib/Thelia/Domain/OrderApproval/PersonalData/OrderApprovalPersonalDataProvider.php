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

namespace Thelia\Domain\OrderApproval\PersonalData;

use Propel\Runtime\Propel;
use Thelia\Domain\Customer\Service\CustomerPersonalDataProviderInterface;
use Thelia\Model\Customer;
use Thelia\Model\Map\OrderApprovalRequestTableMap;
use Thelia\Model\OrderApprovalRequestQuery;

/**
 * The approval requests of a buyer, in the export of their personal data, and what is erased of
 * them when the account is anonymized: the copies of the addresses, the note to the approvers,
 * the gift message, and the name of the buyer in the history of every request, theirs or one they decided on. The
 * requests themselves stay, for the company, with their amounts and their lines.
 */
final readonly class OrderApprovalPersonalDataProvider implements CustomerPersonalDataProviderInterface
{
    public const string SECTION_NAME = 'order_approval_requests';

    public function getPersonalDataSectionName(): string
    {
        return self::SECTION_NAME;
    }

    public function exportPersonalData(Customer $customer): array
    {
        $export = [];

        foreach (OrderApprovalRequestQuery::create()->filterByCustomerId((int) $customer->getId())->orderById()->find() as $request) {
            $export[] = [
                'id' => (int) $request->getId(),
                'status' => $request->getStatus(),
                'total_amount' => $request->getTotalAmount(),
                'currency' => $request->getCurrency()?->getCode(),
                'buyer_comment' => $request->getBuyerComment(),
                'gift_message' => $request->getGiftMessage(),
                'delivery_address' => null === $request->getDeliveryAddress() ? null : json_decode($request->getDeliveryAddress(), true),
                'invoice_address' => null === $request->getInvoiceAddress() ? null : json_decode($request->getInvoiceAddress(), true),
                'created_at' => $request->getCreatedAt()?->format(\DATE_ATOM),
                'decided_at' => $request->getDecidedAt()?->format(\DATE_ATOM),
            ];
        }

        return $export;
    }

    public function anonymizePersonalData(Customer $customer): void
    {
        $connection = Propel::getWriteConnection(OrderApprovalRequestTableMap::DATABASE_NAME);
        $customerId = (int) $customer->getId();

        $requests = $connection->prepare('UPDATE order_approval_request SET delivery_address = NULL, invoice_address = NULL, buyer_comment = NULL, gift_message = NULL WHERE customer_id = :customer_id');
        $requests->bindValue(':customer_id', $customerId, \PDO::PARAM_INT);
        $requests->execute();

        $history = $connection->prepare(
            "UPDATE order_approval_request_event SET actor_name = NULL,
                comment = CASE WHEN action = 'commented' THEN NULL ELSE comment END
            WHERE customer_id = :customer_id",
        );
        $history->bindValue(':customer_id', $customerId, \PDO::PARAM_INT);
        $history->execute();
    }
}
