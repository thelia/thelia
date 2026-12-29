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

namespace Thelia\Domain\OrderApproval\Service;

use Propel\Runtime\ActiveQuery\Criteria;
use Psr\Clock\ClockInterface;
use Thelia\Core\Translation\Translator;
use Thelia\Domain\Company\CompanyPermission;
use Thelia\Domain\Company\Service\CompanyPermissionChecker;
use Thelia\Domain\OrderApproval\DTO\OrderApprovalCharges;
use Thelia\Domain\OrderApproval\DTO\OrderApprovalEventView;
use Thelia\Domain\OrderApproval\DTO\OrderApprovalListFilter;
use Thelia\Domain\OrderApproval\DTO\OrderApprovalPage;
use Thelia\Domain\OrderApproval\DTO\OrderApprovalSummary;
use Thelia\Domain\OrderApproval\DTO\OrderApprovalView;
use Thelia\Domain\OrderApproval\Exception\OrderApprovalNotFoundException;
use Thelia\Domain\OrderApproval\OrderApprovalStatus;
use Thelia\Domain\OrderApproval\Rule\OrderApprovalTrigger;
use Thelia\Domain\Sales\Service\PortfolioResolver;
use Thelia\Model\Customer;
use Thelia\Model\Map\OrderApprovalRequestTableMap;
use Thelia\Model\OrderApprovalRequest;
use Thelia\Model\OrderApprovalRequestEventQuery;
use Thelia\Model\OrderApprovalRequestQuery;

/**
 * Reads the requests for their screens: the lists, paged by the database, and one request with
 * its lines, their gaps and their availability, and its history.
 *
 * The status read is the status as it is now: a pending request past its delay reads expired,
 * in a list as in a detail, whether or not the expiry command has written it yet.
 */
final readonly class OrderApprovalReader
{
    public function __construct(
        private OrderApprovalExpiry $expiry,
        private OrderApprovalLineInspector $lineInspector,
        private CompanyPermissionChecker $permissions,
        private OrderApprovalAccess $access,
        private ClockInterface $clock,
        private OrderApprovalReasons $reasons,
    ) {
    }

    public function find(int $requestId): ?OrderApprovalRequest
    {
        return OrderApprovalRequestQuery::create()->findPk($requestId);
    }

    /**
     * The request, for a customer who may see it.
     *
     * @throws OrderApprovalNotFoundException when it does not exist or the customer may not see it
     */
    public function viewFor(int $requestId, Customer $customer): OrderApprovalView
    {
        $request = $this->find($requestId);

        if (null === $request || !$this->access->mayView($customer, $request)) {
            throw new OrderApprovalNotFoundException();
        }

        return $this->viewOf($request);
    }

    /**
     * The request, for the back office, whose rights are checked by the back office.
     *
     * @throws OrderApprovalNotFoundException
     */
    public function view(int $requestId): OrderApprovalView
    {
        return $this->viewOf($this->find($requestId) ?? throw new OrderApprovalNotFoundException());
    }

    public function viewOf(OrderApprovalRequest $request): OrderApprovalView
    {
        $requester = $request->getRequester();
        $deliveryModule = $request->getDeliveryModule();
        $paymentModule = $request->getPaymentModule();
        $lines = $this->lineInspector->linesOf($request);
        $charges = OrderApprovalCharges::of($request, $lines);

        return new OrderApprovalView(
            (int) $request->getId(),
            (int) $request->getCompanyId(),
            (string) $request->getCompany()?->getName(),
            null === $request->getCustomerId() ? null : (int) $request->getCustomerId(),
            null === $requester ? null : trim($requester->getFirstname().' '.$requester->getLastname()),
            $requester?->getEmail(),
            $this->expiry->statusOf($request),
            $this->reasons->of($request, Translator::getInstance()->getLocale()),
            $request->getBuyerComment(),
            (int) $request->getCurrencyId(),
            (string) $request->getCurrency()?->getCode(),
            OrderApprovalAmount::normalize($request->getTotalAmount()),
            OrderApprovalAmount::normalize($request->getTotalAmountDefaultCurrency()),
            OrderApprovalAmount::normalize($request->getPostage()),
            OrderApprovalAmount::normalize($request->getDiscount()),
            self::decode($request->getDeliveryAddress()),
            self::decode($request->getInvoiceAddress()),
            null === $request->getDeliveryModuleId() ? null : (int) $request->getDeliveryModuleId(),
            $deliveryModule?->getCode(),
            null === $request->getPaymentModuleId() ? null : (int) $request->getPaymentModuleId(),
            $paymentModule?->getCode(),
            self::immutable($request->getCreatedAt()) ?? $this->clock->now(),
            self::immutable($request->getExpiresAt()) ?? $this->clock->now(),
            self::immutable($request->getDecidedAt()),
            null === $request->getDecidedByCustomerId() ? null : (int) $request->getDecidedByCustomerId(),
            null === $request->getDecidedByAdminId() ? null : (int) $request->getDecidedByAdminId(),
            $request->getDecisionReason(),
            null === $request->getOrderId() ? null : (int) $request->getOrderId(),
            $lines,
            $this->eventsOf((int) $request->getId()),
            $charges->deliveryAmount,
            $charges->giftWrappingAmount,
            $charges->giftWrappingTitle,
        );
    }

    /**
     * Every request, for the back office: by company, by status, by buyer. Given the administrator of a
     * sales representative, only the requests of the customers of their portfolio (a request without
     * requester is then left out).
     */
    public function list(OrderApprovalListFilter $filter, ?int $portfolioOfAdminId = null): OrderApprovalPage
    {
        return $this->page($this->inPortfolio($this->filtered($filter), $portfolioOfAdminId), $filter);
    }

    /**
     * The requests a customer may see: the ones of their company when they approve orders or see
     * the orders of the company, their own otherwise. A filter naming another company lists nothing.
     */
    public function listFor(Customer $customer, OrderApprovalListFilter $filter): OrderApprovalPage
    {
        $customerId = (int) $customer->getId();
        $companyId = $this->permissions->visibleCompanyIdFor($customerId, CompanyPermission::ORDER_APPROVE)
            ?? $this->permissions->visibleCompanyIdFor($customerId, CompanyPermission::ORDER_VIEW_COMPANY);

        if (null !== $filter->companyId && $filter->companyId !== $companyId) {
            return new OrderApprovalPage([], 0, $filter->page(), $filter->perPage());
        }

        $query = $this->filtered($filter);

        if (null === $companyId) {
            $query->filterByCustomerId($customerId);
        } else {
            $query->filterByCompanyId($companyId);
        }

        return $this->page($query, $filter);
    }

    /**
     * How many requests of the company wait for a decision now: one aggregate, for a counter.
     */
    public function pendingCount(?int $companyId = null, ?int $portfolioOfAdminId = null): int
    {
        $query = OrderApprovalRequestQuery::create()
            ->filterByStatus(OrderApprovalStatus::Pending->value)
            ->filterByExpiresAt($this->clock->now(), Criteria::GREATER_THAN);

        if (null !== $companyId) {
            $query->filterByCompanyId($companyId);
        }

        return $this->inPortfolio($query, $portfolioOfAdminId)->count();
    }

    /**
     * The reasons as they are kept, in the language the buyer paid in ({@see OrderApprovalReasons} for the one of a reader).
     *
     * @return list<OrderApprovalTrigger>
     */
    public static function triggersOf(OrderApprovalRequest $request): array
    {
        $decoded = json_decode((string) $request->getTriggerReasons(), true);

        if (!\is_array($decoded)) {
            return [];
        }

        return array_values(array_map(
            static fn (mixed $row): OrderApprovalTrigger => OrderApprovalTrigger::fromArray(\is_array($row) ? $row : []),
            $decoded,
        ));
    }

    /**
     * The requests of the customers of the portfolio of the administrator: left alone when none is asked
     * for or when the administrator is not a sales representative.
     */
    private function inPortfolio(OrderApprovalRequestQuery $query, ?int $adminId): OrderApprovalRequestQuery
    {
        $subquery = null === $adminId ? null : (new PortfolioResolver())->customerIdsSubqueryForAdminId($adminId);

        if (null !== $subquery) {
            $query->addAnd(OrderApprovalRequestTableMap::COL_CUSTOMER_ID, \sprintf('%s IN (%s)', OrderApprovalRequestTableMap::COL_CUSTOMER_ID, $subquery), Criteria::CUSTOM);
        }

        return $query;
    }

    private function filtered(OrderApprovalListFilter $filter): OrderApprovalRequestQuery
    {
        $query = OrderApprovalRequestQuery::create();
        $now = $this->clock->now();

        if (null !== $filter->companyId) {
            $query->filterByCompanyId($filter->companyId);
        }

        if (null !== $filter->requesterId) {
            $query->filterByCustomerId($filter->requesterId);
        }

        match ($filter->status) {
            null => null,
            OrderApprovalStatus::Pending => $query
                ->filterByStatus(OrderApprovalStatus::Pending->value)
                ->filterByExpiresAt($now, Criteria::GREATER_THAN),
            OrderApprovalStatus::Expired => $query
                ->condition('expired', 'OrderApprovalRequest.Status = ?', OrderApprovalStatus::Expired->value)
                ->condition('pending', 'OrderApprovalRequest.Status = ?', OrderApprovalStatus::Pending->value)
                ->condition('due', 'OrderApprovalRequest.ExpiresAt <= ?', $now->format('Y-m-d H:i:s'))
                ->combine(['pending', 'due'], Criteria::LOGICAL_AND, 'pendingAndDue')
                ->where(['expired', 'pendingAndDue'], Criteria::LOGICAL_OR),
            default => $query->filterByStatus($filter->status->value),
        };

        return $query;
    }

    private function page(OrderApprovalRequestQuery $query, OrderApprovalListFilter $filter): OrderApprovalPage
    {
        $total = (clone $query)->count();

        $rows = $query
            ->joinWithCompany()
            ->leftJoinWithRequester()
            ->joinWithCurrency()
            ->orderByCreatedAt(Criteria::DESC)
            ->orderById(Criteria::DESC)
            ->offset(($filter->page() - 1) * $filter->perPage())
            ->limit($filter->perPage())
            ->find();

        $items = [];

        foreach ($rows as $request) {
            $requester = $request->getRequester();

            $items[] = new OrderApprovalSummary(
                (int) $request->getId(),
                (int) $request->getCompanyId(),
                (string) $request->getCompany()?->getName(),
                null === $request->getCustomerId() ? null : (int) $request->getCustomerId(),
                null === $requester ? null : trim($requester->getFirstname().' '.$requester->getLastname()),
                $this->expiry->statusOf($request),
                OrderApprovalAmount::normalize($request->getTotalAmount()),
                (int) $request->getCurrencyId(),
                (string) $request->getCurrency()?->getCode(),
                self::immutable($request->getCreatedAt()) ?? $this->clock->now(),
                self::immutable($request->getExpiresAt()) ?? $this->clock->now(),
                self::immutable($request->getDecidedAt()),
                null === $request->getOrderId() ? null : (int) $request->getOrderId(),
            );
        }

        return new OrderApprovalPage($items, $total, $filter->page(), $filter->perPage());
    }

    /**
     * @return list<OrderApprovalEventView>
     */
    private function eventsOf(int $requestId): array
    {
        $events = [];

        foreach (OrderApprovalRequestEventQuery::create()->filterByOrderApprovalRequestId($requestId)->orderById()->find() as $event) {
            $events[] = new OrderApprovalEventView(
                (string) $event->getAction(),
                (string) $event->getActorType(),
                null === $event->getCustomerId() ? null : (int) $event->getCustomerId(),
                null === $event->getAdminId() ? null : (int) $event->getAdminId(),
                $event->getActorName(),
                $event->getComment(),
                self::immutable($event->getCreatedAt()) ?? $this->clock->now(),
            );
        }

        return $events;
    }

    /**
     * @return array<string, scalar|null>|null
     */
    private static function decode(?string $json): ?array
    {
        if (null === $json || '' === $json) {
            return null;
        }

        $decoded = json_decode($json, true);

        return \is_array($decoded) ? $decoded : null;
    }

    private static function immutable(mixed $date): ?\DateTimeImmutable
    {
        return $date instanceof \DateTimeInterface ? \DateTimeImmutable::createFromInterface($date) : null;
    }
}
