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

namespace Thelia\Domain\Order\StatusAction;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Thelia\Core\Event\Order\OrderEditEvent;
use Thelia\Core\Event\Order\OrderEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Domain\Order\Enum\OrderStatusActionTrigger;
use Thelia\Domain\Order\Exception\InvalidOrderStatusActionPayloadException;
use Thelia\Domain\Order\Service\OrderStatusCatalog;
use Thelia\Domain\Order\StatusAction\Effect\AbstractEmailAction;
use Thelia\Domain\Order\StatusAction\Effect\AdjustStockAction;
use Thelia\Exception\TheliaProcessException;
use Thelia\Log\Tlog;
use Thelia\Mailer\Exception\EmailNotSentException;
use Thelia\Model\Order;
use Thelia\Model\OrderStatusAction;
use Thelia\Model\OrderStatusActionFailure;
use Thelia\Model\OrderStatusActionQuery;

/**
 * Runs the actions configured for a status change, once the core has persisted it.
 *
 * Priority 5 places the runner after the status write (128), the invoice
 * numbering (64) and the coupon accounting (10): what the core does by itself
 * is done when the configured actions start. Actions run in their position
 * order, and an action that fails is recorded and skipped: the status stays
 * changed and the next actions still run.
 */
final class OrderStatusActionRunner
{
    /** @var array<string, list<OrderStatusAction>> */
    private array $actionsByTransition = [];

    /** @var array<int, array<string, mixed>> normalized payload by action id */
    private array $normalizedPayloadByAction = [];

    public function __construct(
        private readonly OrderStatusActionRegistry $registry,
        private readonly OrderStatusCatalog $catalog,
    ) {
    }

    #[AsEventListener(event: TheliaEvents::ORDER_UPDATE_STATUS, priority: 5)]
    public function onOrderStatusUpdate(OrderEvent $event): void
    {
        $previousStatusId = $event->getPreviousStatusId();
        $newStatusId = $event->getStatus();

        if (null === $previousStatusId || null === $newStatusId || $previousStatusId === $newStatusId) {
            return;
        }

        $newStatus = $this->catalog->get($newStatusId);

        if (null === $newStatus) {
            return;
        }

        // The actions are matched on the EFFECTIVE code (equivalences resolved), so the exit has to
        // reason on it too: moving to a custom status equivalent to the current one does not enter
        // that status again, and its ENTER actions - a customer e-mail, a stock movement - do not
        // run a second time on an order whose effective status never changed.
        $previousStatus = $this->catalog->get($previousStatusId);

        if (null !== $previousStatus && $previousStatus->getEffectiveCode() === $newStatus->getEffectiveCode()) {
            return;
        }

        $context = static fn (array $payload, Order $order, ?\Thelia\Model\OrderStatus $previousStatus, \Thelia\Model\OrderStatus $newStatus): OrderStatusActionContext => new OrderStatusActionContext($order, $previousStatus, $newStatus, $payload);
        $order = $event->getOrder();

        foreach ($this->actionsFor($previousStatusId, $newStatusId) as $action) {
            // A stock action is not run here: StockOperationActionResolver already chose the
            // stock operation with it, and the core moved the stock in the transaction of the
            // status change. Running it again would move the stock twice.
            if (AdjustStockAction::getType() === $action->getActionType()) {
                continue;
            }

            $this->run($action, $order, static fn (array $payload): OrderStatusActionContext => $context($payload, $order, $previousStatus, $newStatus));
        }
    }

    /**
     * Runs the actions an order edit fires, once the edit is committed: those of the EDIT trigger
     * declared on the status the order stands in. Only the e-mail actions make sense after an
     * edit (stock, invoice numbering and coupons have already followed the edited lines), so
     * any other type is left alone.
     */
    #[AsEventListener(event: TheliaEvents::ORDER_AFTER_EDIT, priority: 5)]
    public function onOrderEdited(OrderEditEvent $event): void
    {
        $order = $event->getOrder();
        $statusId = $order->getStatusId();
        $status = null === $statusId ? null : $this->catalog->get($statusId);

        if (null === $status) {
            return;
        }

        foreach ($this->editActionsFor($statusId) as $action) {
            if (!$this->registry->get($action->getActionType()) instanceof AbstractEmailAction) {
                continue;
            }

            $this->run($action, $order, static fn (array $payload): OrderStatusActionContext => new OrderStatusActionContext($order, null, $status, $payload, $event->getSummary()));
        }
    }

    /**
     * @return list<OrderStatusAction>
     */
    public function editActionsFor(int $statusId): array
    {
        $key = 'edit>'.$statusId;

        if (isset($this->actionsByTransition[$key])) {
            return $this->actionsByTransition[$key];
        }

        $actions = OrderStatusActionQuery::create()
            ->filterByActive(true)
            ->filterByTriggerType(OrderStatusActionTrigger::EDIT->value)
            ->filterByToStatusId($this->catalog->equivalentIds($statusId), \Propel\Runtime\ActiveQuery\Criteria::IN)
            ->orderByPosition()
            ->orderById()
            ->find()
            ->getData();

        return $this->actionsByTransition[$key] = array_values($actions);
    }

    /**
     * The active actions fired by entering a status, whatever the order came from, in position
     * order, equivalences included: what applies to an order placed in that status.
     *
     * @return list<OrderStatusAction>
     */
    public function enterActionsFor(int $statusId): array
    {
        $key = 'enter>'.$statusId;

        if (isset($this->actionsByTransition[$key])) {
            return $this->actionsByTransition[$key];
        }

        $actions = OrderStatusActionQuery::create()
            ->filterByActive(true)
            ->filterByTriggerType(OrderStatusActionTrigger::ENTER->value)
            ->filterByToStatusId($this->catalog->equivalentIds($statusId), \Propel\Runtime\ActiveQuery\Criteria::IN)
            ->orderByPosition()
            ->orderById()
            ->find()
            ->getData();

        return $this->actionsByTransition[$key] = array_values($actions);
    }

    /**
     * The active actions of a transition, in position order: those fired by
     * entering the new status, and those fired by this precise transition.
     * Equivalences count, so an action on the canonical "paid" status fires
     * for a custom status declared equivalent to it.
     *
     * @return list<OrderStatusAction>
     */
    public function actionsFor(int $previousStatusId, int $newStatusId): array
    {
        $key = $previousStatusId.'>'.$newStatusId;

        if (isset($this->actionsByTransition[$key])) {
            return $this->actionsByTransition[$key];
        }

        $fromIds = $this->catalog->equivalentIds($previousStatusId);
        $toIds = $this->catalog->equivalentIds($newStatusId);

        // WHERE active = 1 AND to_status_id IN (:toIds)
        //   AND (trigger_type = 'enter' OR (trigger_type = 'transition' AND from_status_id IN (:fromIds)))
        // ORDER BY position, id
        $actions = OrderStatusActionQuery::create()
            ->filterByActive(true)
            ->filterByToStatusId($toIds, \Propel\Runtime\ActiveQuery\Criteria::IN)
            ->condition('enter', 'order_status_action.trigger_type = ?', OrderStatusActionTrigger::ENTER->value)
            ->condition('transition', 'order_status_action.trigger_type = ?', OrderStatusActionTrigger::TRANSITION->value)
            ->condition('from', 'order_status_action.from_status_id IN ?', $fromIds)
            ->combine(['transition', 'from'], \Propel\Runtime\ActiveQuery\Criteria::LOGICAL_AND, 'precise')
            ->where(['enter', 'precise'], \Propel\Runtime\ActiveQuery\Criteria::LOGICAL_OR)
            ->orderByPosition()
            ->orderById()
            ->find()
            ->getData();

        return $this->actionsByTransition[$key] = array_values($actions);
    }

    /**
     * Forgets the actions read so far. The statuses events cover an equivalence or a
     * status that changes; whoever writes order_status_action rows in the same process
     * (a back-office save, a command) calls this too, there is no event for those yet.
     */
    #[AsEventListener(event: TheliaEvents::ORDER_STATUS_CREATE, priority: -128)]
    #[AsEventListener(event: TheliaEvents::ORDER_STATUS_UPDATE, priority: -128)]
    #[AsEventListener(event: TheliaEvents::ORDER_STATUS_DELETE, priority: -128)]
    #[AsEventListener(event: TheliaEvents::ORDER_STATUS_UPDATE_POSITION, priority: -128)]
    public function reset(): void
    {
        $this->actionsByTransition = [];
        $this->normalizedPayloadByAction = [];
    }

    /**
     * @param callable(array<string, mixed>): OrderStatusActionContext $contextFor
     */
    private function run(OrderStatusAction $action, Order $order, callable $contextFor): void
    {
        $service = $this->registry->get($action->getActionType());

        if (null === $service) {
            $this->recordFailure($action, $order, \sprintf('Unknown action type "%s": the module providing it is missing or disabled.', $action->getActionType()));

            return;
        }

        try {
            $payload = $this->normalizedPayloadByAction[$action->getId()]
                ??= $service->normalizePayload($action->getDecodedPayload());

            $service->execute($contextFor($payload));
        } catch (\Throwable $throwable) {
            $this->recordFailure($action, $order, $this->failureMessage($throwable));
        }
    }

    /**
     * What the back office may show about a failure. The message of an exception the
     * domain raised on purpose is meant to be read; anything else (a driver, a mail
     * transport, a module) may carry a DSN or an address, so only its class is kept
     * and the full text stays in the server log.
     */
    private function failureMessage(\Throwable $throwable): string
    {
        if ($throwable instanceof InvalidOrderStatusActionPayloadException
            || $throwable instanceof EmailNotSentException
            || $throwable instanceof TheliaProcessException) {
            return $throwable->getMessage();
        }

        Tlog::getInstance()->addError('Order status action failure detail: '.$throwable->getMessage());

        return \sprintf('The action failed (%s). See the server log for details.', $throwable::class);
    }

    /**
     * Keeps a failure for the back office to show on the action, and in the server log.
     * Never throws: a failure that cannot be kept must not undo the status change.
     */
    public function recordFailure(OrderStatusAction $action, Order $order, string $message): void
    {
        Tlog::getInstance()->addError(\sprintf(
            'Order status action #%d (%s) failed on order %s: %s',
            $action->getId(),
            $action->getActionType(),
            $order->getRef(),
            $message,
        ));

        try {
            (new OrderStatusActionFailure())
                ->setActionId($action->getId())
                ->setOrderId($order->getId())
                ->setMessage($message)
                ->save();
        } catch (\Throwable $throwable) {
            Tlog::getInstance()->addError('Could not record the order status action failure: '.$throwable->getMessage());
        }
    }
}
