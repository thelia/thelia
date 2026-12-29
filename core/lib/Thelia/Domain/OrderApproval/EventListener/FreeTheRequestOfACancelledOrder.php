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

namespace Thelia\Domain\OrderApproval\EventListener;

use Propel\Runtime\Propel;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Thelia\Core\Event\Order\OrderEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Core\Translation\Translator;
use Thelia\Domain\Company\Service\CompanyMembershipReader;
use Thelia\Domain\OrderApproval\Exception\OrderApprovalException;
use Thelia\Domain\OrderApproval\OrderApprovalActor;
use Thelia\Domain\OrderApproval\OrderApprovalStatus;
use Thelia\Domain\OrderApproval\Service\OrderApprovalDecider;
use Thelia\Model\Map\OrderApprovalRequestTableMap;
use Thelia\Model\Order;
use Thelia\Model\OrderApprovalRequestQuery;
use Thelia\Model\OrderStatusQuery;

/**
 * The order of an approved request that is cancelled gives the request back to its buyer, who pays
 * it again without asking the approver twice. An order that comes back to life takes its request
 * again, unless another order was placed from it meanwhile.
 *
 * The request of a buyer who left the company since is closed instead, as their other requests were
 * when they left.
 */
final readonly class FreeTheRequestOfACancelledOrder implements EventSubscriberInterface
{
    public function __construct(
        private CompanyMembershipReader $membershipReader,
        private OrderApprovalDecider $decider,
    ) {
    }

    /**
     * After the status is written (the core action is at 128).
     */
    public static function getSubscribedEvents(): array
    {
        return [TheliaEvents::ORDER_UPDATE_STATUS => ['onStatusChange', 64]];
    }

    public function onStatusChange(OrderEvent $event): void
    {
        $order = $event->getOrder();
        $previousStatusId = $event->getPreviousStatusId();

        if (null === $previousStatusId) {
            return;
        }

        $isCancelled = $this->isCancelled((int) $order->getStatusId());

        if ($this->isCancelled($previousStatusId) === $isCancelled) {
            return;
        }

        $isCancelled ? $this->free($order) : $this->takeBack($order);
    }

    private function free(Order $order): void
    {
        $request = OrderApprovalRequestQuery::create()->findOneByOrderId((int) $order->getId());

        if (null === $request) {
            return;
        }

        $this->execute(
            'UPDATE `order_approval_request` SET `order_id` = NULL, `updated_at` = NOW() WHERE `id` = :request AND `order_id` = :order',
            ['request' => (int) $request->getId(), 'order' => (int) $order->getId()],
        );

        $customerId = $request->getCustomerId();

        // Read as it is now: a command that cancels many orders outlives the membership it read first.
        if (null !== $customerId) {
            $this->membershipReader->forget((int) $customerId);
        }

        if (null !== $customerId && $this->membershipReader->membershipOf((int) $customerId)?->companyId === (int) $request->getCompanyId()) {
            return;
        }

        try {
            $this->decider->cancel((int) $request->getId(), OrderApprovalActor::system(), Translator::getInstance()->trans('The buyer left the company.'), notify: false);
        } catch (OrderApprovalException) {
            // Closed or ordered at the same moment: nothing is left to close.
        }
    }

    private function takeBack(Order $order): void
    {
        $this->execute(
            'UPDATE `order_approval_request` INNER JOIN `cart` ON `cart`.`order_approval_request_id` = `order_approval_request`.`id` '
            .'SET `order_approval_request`.`order_id` = :order, `order_approval_request`.`updated_at` = NOW() '
            .'WHERE `cart`.`id` = :cart AND `order_approval_request`.`order_id` IS NULL AND `order_approval_request`.`status` = :accepted',
            ['order' => (int) $order->getId(), 'cart' => (int) $order->getCartId(), 'accepted' => OrderApprovalStatus::Accepted->value],
        );
    }

    /**
     * @param array<string, int|string> $parameters
     */
    private function execute(string $sql, array $parameters): void
    {
        $statement = Propel::getWriteConnection(OrderApprovalRequestTableMap::DATABASE_NAME)->prepare($sql);

        foreach ($parameters as $name => $value) {
            $statement->bindValue(':'.$name, $value, \is_int($value) ? \PDO::PARAM_INT : \PDO::PARAM_STR);
        }

        $statement->execute();
        OrderApprovalRequestTableMap::clearInstancePool();
    }

    private function isCancelled(int $statusId): bool
    {
        return OrderStatusQuery::create()->findPk($statusId)?->isCancelled() ?? false;
    }
}
