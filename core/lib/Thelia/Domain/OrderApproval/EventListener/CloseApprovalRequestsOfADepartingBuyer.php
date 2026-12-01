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

use Propel\Runtime\ActiveQuery\Criteria;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Core\Translation\Translator;
use Thelia\Domain\Company\Event\CompanyCustomerDetachedEvent;
use Thelia\Domain\OrderApproval\Exception\OrderApprovalException;
use Thelia\Domain\OrderApproval\OrderApprovalActor;
use Thelia\Domain\OrderApproval\OrderApprovalStatus;
use Thelia\Domain\OrderApproval\Service\OrderApprovalDecider;
use Thelia\Model\OrderApprovalRequestQuery;

/**
 * A buyer who leaves their company — detached, or anonymized — no longer orders for it: their
 * requests still waiting, and the accepted ones not ordered yet, are closed by the shop. The cart
 * rebuilt from one loses its frozen prices. The buyer is not mailed: they left.
 */
final readonly class CloseApprovalRequestsOfADepartingBuyer implements EventSubscriberInterface
{
    public function __construct(private OrderApprovalDecider $decider)
    {
    }

    public static function getSubscribedEvents(): array
    {
        return [TheliaEvents::COMPANY_CUSTOMER_DETACH => 'closeRequests'];
    }

    public function closeRequests(CompanyCustomerDetachedEvent $event): void
    {
        $ids = OrderApprovalRequestQuery::create()
            ->filterByCompanyId($event->getCompanyId())
            ->filterByCustomerId($event->getCustomerId())
            ->filterByStatus([OrderApprovalStatus::Pending->value, OrderApprovalStatus::Accepted->value], Criteria::IN)
            ->filterByOrderId(null, Criteria::ISNULL)
            ->select(['Id'])
            ->find()
            ->getData();

        foreach ($ids as $id) {
            try {
                $this->decider->cancel((int) $id, OrderApprovalActor::system(), Translator::getInstance()->trans('The buyer left the company.'), notify: false);
            } catch (OrderApprovalException) {
                // Decided or ordered at the same moment: nothing is left to close.
            }
        }
    }
}
