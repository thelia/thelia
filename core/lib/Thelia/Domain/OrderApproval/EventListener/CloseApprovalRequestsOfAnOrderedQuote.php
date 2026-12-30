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
use Thelia\Domain\OrderApproval\Exception\OrderApprovalException;
use Thelia\Domain\OrderApproval\OrderApprovalActor;
use Thelia\Domain\OrderApproval\OrderApprovalStatus;
use Thelia\Domain\OrderApproval\Service\OrderApprovalDecider;
use Thelia\Domain\Quote\Event\QuoteOrderedEvent;
use Thelia\Model\OrderApprovalRequestQuery;

/**
 * A quote is ordered once: the other requests still waiting for its order, and the accepted ones not
 * ordered yet, have nothing left to approve and are closed by the shop. Nobody is mailed.
 */
final readonly class CloseApprovalRequestsOfAnOrderedQuote implements EventSubscriberInterface
{
    public function __construct(private OrderApprovalDecider $decider)
    {
    }

    public static function getSubscribedEvents(): array
    {
        return [TheliaEvents::QUOTE_ORDERED => 'closeRequests'];
    }

    public function closeRequests(QuoteOrderedEvent $event): void
    {
        $ids = OrderApprovalRequestQuery::create()
            ->filterByQuoteId((int) $event->getQuote()->getId())
            ->filterByStatus([OrderApprovalStatus::Pending->value, OrderApprovalStatus::Accepted->value], Criteria::IN)
            ->filterByOrderId(null, Criteria::ISNULL)
            ->select(['Id'])
            ->find()
            ->getData();

        foreach ($ids as $id) {
            try {
                $this->decider->cancel((int) $id, OrderApprovalActor::system(), Translator::getInstance()->trans('The quote was ordered.'), notify: false);
            } catch (OrderApprovalException) {
                // Decided or ordered at the same moment: nothing is left to close.
            }
        }
    }
}
