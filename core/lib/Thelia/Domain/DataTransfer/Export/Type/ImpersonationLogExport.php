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

namespace Thelia\Domain\DataTransfer\Export\Type;

use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\ActiveQuery\ModelCriteria;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Domain\DataTransfer\Export\AbstractExport;
use Thelia\Domain\DataTransfer\Export\CustomerPortfolioScopedExportInterface;
use Thelia\Domain\DataTransfer\Export\FilterableExportInterface;
use Thelia\Domain\DataTransfer\Export\ResourceRestrictedExportInterface;
use Thelia\Domain\DataTransfer\Export\SpreadsheetFormulaGuard;
use Thelia\Domain\Sales\Service\PortfolioResolver;
use Thelia\Model\CustomerQuery;
use Thelia\Model\ImpersonationLog;
use Thelia\Model\ImpersonationLogQuery;

/**
 * One row per impersonation of a customer by an administrator, in the order they were started.
 * The customer reference and name are read when the file is written (an erased customer leaves
 * them empty); the login of the administrator is the one kept in the log. The log is read by
 * batches, a page of customers resolved per batch, so a long history is never loaded at once.
 * Only an administrator who may view the impersonation log runs it, and the launch is entered in
 * the administration log with its author. Launched from the log screen it carries the filters of
 * the screen (administrator, customer, first and last day of the start); the period of the export
 * form bounds the start as well.
 */
class ImpersonationLogExport extends AbstractExport implements ResourceRestrictedExportInterface, FilterableExportInterface, CustomerPortfolioScopedExportInterface
{
    public const FILE_NAME = 'impersonation_log';

    public const USE_RANGE_DATE = true;

    public const FILTER_ADMIN = 'admin_id';

    public const FILTER_CUSTOMER = 'customer_id';

    public const FILTER_FROM = 'started_from';

    public const FILTER_TO = 'started_to';

    private const int BATCH_SIZE = 500;

    private ?int $adminId = null;

    private ?int $launchedByAdminId = null;

    private ?int $customerId = null;

    private ?\DateTimeImmutable $startedFrom = null;

    private ?\DateTimeImmutable $startedTo = null;

    /** @var list<array<string, string|int|null>> */
    private array $batch = [];

    private int $position = 0;

    private int $rowIndex = 0;

    private int $lastId = 0;

    private bool $exhausted = false;

    /** @var array<string, string> */
    protected array $orderAndAliases = [
        'started_at' => 'Started at',
        'ended_at' => 'Ended at',
        'end_reason' => 'End reason',
        'admin_login' => 'Administrator login',
        'admin_id' => 'Administrator id',
        'customer_ref' => 'Customer reference',
        'customer_name' => 'Customer name',
        'customer_id' => 'Customer id',
        'ip_address' => 'IP address',
        'orders_count' => 'Orders placed',
    ];

    /**
     * The administrator who launched the export: a sales representative gets their own
     * impersonations only, as on the screen ({@see PortfolioResolver::restrictImpersonationLog()}).
     */
    public function restrictToPortfolioOf(?int $adminId): void
    {
        $this->launchedByAdminId = $adminId;
    }

    public function requiredResource(): string
    {
        return AdminResources::CUSTOMER_IMPERSONATION_LOG;
    }

    /**
     * The filters of the log screen. A value that is not one of them, or cannot be read, is left out.
     */
    public function filterWith(array $filters): void
    {
        $adminId = (int) ($filters[self::FILTER_ADMIN] ?? 0);
        $customerId = (int) ($filters[self::FILTER_CUSTOMER] ?? 0);

        $this->adminId = $adminId > 0 ? $adminId : null;
        $this->customerId = $customerId > 0 ? $customerId : null;
        $this->startedFrom = self::day($filters[self::FILTER_FROM] ?? null);
        $this->startedTo = self::day($filters[self::FILTER_TO] ?? null)?->modify('+1 day');
    }

    public function beforeSerialize(array $data): array
    {
        // A login and a name typed by people: a value that starts like a formula is not run by a spreadsheet.
        return SpreadsheetFormulaGuard::neutralizeColumns(parent::beforeSerialize($data), ['admin_login', 'customer_name']);
    }

    public function current(): mixed
    {
        return $this->batch[$this->position] ?? false;
    }

    public function key(): int
    {
        return $this->rowIndex;
    }

    public function next(): void
    {
        ++$this->position;
        ++$this->rowIndex;

        if (!isset($this->batch[$this->position]) && !$this->exhausted) {
            $this->loadBatch();
        }
    }

    public function rewind(): void
    {
        if (0 !== $this->rowIndex || 0 !== $this->lastId || $this->exhausted) {
            throw new \LogicException("Export data can't be rewinded");
        }

        $this->loadBatch();
    }

    public function valid(): bool
    {
        return isset($this->batch[$this->position]);
    }

    protected function getData(): array|string|ModelCriteria
    {
        return [];
    }

    private function loadBatch(): void
    {
        $logs = $this->query()
            ->filterById($this->lastId, Criteria::GREATER_THAN)
            ->orderById(Criteria::ASC)
            ->limit(self::BATCH_SIZE)
            ->find();

        $this->batch = [];
        $this->position = 0;

        if (0 === $logs->count()) {
            $this->exhausted = true;

            return;
        }

        $customers = [];
        $customerIds = [];
        foreach ($logs as $log) {
            $customerIds[] = (int) $log->getCustomerId();
        }

        foreach (CustomerQuery::create()->filterById(array_values(array_unique($customerIds)), Criteria::IN)->find() as $customer) {
            $customers[(int) $customer->getId()] = [(string) $customer->getRef(), trim($customer->getFirstname().' '.$customer->getLastname())];
        }

        foreach ($logs as $log) {
            $this->batch[] = self::row($log, $customers[(int) $log->getCustomerId()] ?? ['', '']);
            $this->lastId = (int) $log->getId();
        }

        $this->exhausted = $logs->count() < self::BATCH_SIZE;
    }

    private function query(): ImpersonationLogQuery
    {
        $query = ImpersonationLogQuery::create();

        if (null !== $this->launchedByAdminId) {
            (new PortfolioResolver())->restrictImpersonationLogForAdminId($query, $this->launchedByAdminId);
        }

        if (null !== $this->adminId) {
            $query->filterByAdminId($this->adminId);
        }

        if (null !== $this->customerId) {
            $query->filterByCustomerId($this->customerId);
        }

        $from = $this->startedFrom;
        $to = $this->startedTo;

        $periodStart = $this->rangeDate['start'] ?? null;
        $periodEnd = $this->rangeDate['end'] ?? null;

        if ($periodStart instanceof \DateTimeInterface) {
            $start = \DateTimeImmutable::createFromInterface($periodStart);
            $from = null === $from || $start > $from ? $start : $from;
        }

        if ($periodEnd instanceof \DateTimeInterface) {
            // The end bound is the last moment of the period, included.
            $end = \DateTimeImmutable::createFromInterface($periodEnd)->modify('+1 second');
            $to = null === $to || $end < $to ? $end : $to;
        }

        if (null !== $from) {
            $query->filterByStartedAt($from, Criteria::GREATER_EQUAL);
        }

        if (null !== $to) {
            $query->filterByStartedAt($to, Criteria::LESS_THAN);
        }

        return $query;
    }

    /**
     * @param array{0: string, 1: string} $customer the reference and the name of the customer, empty when erased
     *
     * @return array<string, string|int|null>
     */
    private static function row(ImpersonationLog $log, array $customer): array
    {
        return [
            'started_at' => $log->getStartedAt()?->format('Y-m-d H:i:s'),
            'ended_at' => $log->getEndedAt()?->format('Y-m-d H:i:s'),
            'end_reason' => $log->getEndReason(),
            'admin_login' => $log->getAdminLogin(),
            'admin_id' => $log->getAdminId(),
            'customer_ref' => $customer[0],
            'customer_name' => $customer[1],
            'customer_id' => $log->getCustomerId(),
            'ip_address' => $log->getIpAddress(),
            'orders_count' => $log->getOrdersCount(),
        ];
    }

    private static function day(mixed $value): ?\DateTimeImmutable
    {
        if (!\is_string($value) || '' === $value) {
            return null;
        }

        $day = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return false !== $day && $day->format('Y-m-d') === $value ? $day : null;
    }
}
