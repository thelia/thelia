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

namespace Thelia\Domain\Invoice;

use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Propel;
use Thelia\Domain\Sequence\GaplessSequenceGenerator;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Map\OrderTableMap;
use Thelia\Model\Order;

/**
 * Assigns the legal invoice number (order.invoice_ref) from a gapless yearly
 * sequence, as required for French invoices (CGI, ann. II, art. 242 nonies A:
 * chronological, continuous numbering — distinct yearly series are allowed).
 * A format without the year has one series that never restarts: a yearly one
 * would give the numbers of the year before again.
 *
 * The order ref identifies the order; the invoice ref numbers the invoice.
 * Keeping them separate lets the order series absorb business hazards while
 * the invoice series stays strictly continuous.
 */
readonly class InvoiceRefAllocator
{
    public const CONFIG_ENABLED = 'invoice_ref_auto';

    public const CONFIG_FORMAT = 'invoice_ref_format';

    public const DEFAULT_FORMAT = '%year%-%number%';

    public const SEQUENCE_PREFIX = 'invoice_ref_';

    /** The series of a format that does not print the year. */
    public const CONTINUOUS_SEQUENCE = 'invoice_ref';

    public function __construct(
        private GaplessSequenceGenerator $sequenceGenerator,
    ) {
    }

    public function isEnabled(): bool
    {
        return '1' === ConfigQuery::read(self::CONFIG_ENABLED, '0');
    }

    /**
     * Allocates the next invoice number of the current series and
     * persists it on the order. Runs in its own (possibly nested) transaction
     * so the counter increment commits or rolls back with the invoice ref.
     */
    public function allocate(Order $order): void
    {
        $connection = Propel::getConnection(OrderTableMap::DATABASE_NAME);
        $connection->beginTransaction();

        try {
            // Concurrent allocations for the same order happen: payment
            // gateways retry their notifications, sometimes in parallel. Lock
            // the order row and re-check the ref under the lock, otherwise two
            // processes would each consume a number and the overwritten one
            // would leave a hole in the legal series.
            if (null !== $this->readInvoiceRefLocked($order->getId(), $connection)) {
                $connection->commit();

                return;
            }

            $year = ($order->getInvoiceDate() ?? new \DateTime())->format('Y');
            $number = $this->nextNumber($year, $connection);

            $order
                ->setInvoiceRef($this->format($year, $number))
                ->setDisableVersioning(true)
                ->save($connection);

            $connection->commit();
        } catch (\Throwable $throwable) {
            $connection->rollBack();
            throw $throwable;
        }
    }

    /**
     * Reads order.invoice_ref under an exclusive row lock, normalizing the
     * empty string to null. The lock is held until the surrounding
     * transaction ends, serializing allocations for a given order.
     */
    private function readInvoiceRefLocked(int $orderId, ConnectionInterface $connection): ?string
    {
        $statement = $connection->prepare(
            'SELECT `invoice_ref` FROM `order` WHERE `id` = :id FOR UPDATE'
        );
        $statement->bindValue(':id', $orderId, \PDO::PARAM_INT);
        $statement->execute();

        $invoiceRef = $statement->fetchColumn();

        return \is_string($invoiceRef) && '' !== $invoiceRef ? $invoiceRef : null;
    }

    private function nextNumber(string $year, ConnectionInterface $connection): int
    {
        $format = $this->configuredFormat();

        if (str_contains($format, '%year%')) {
            return $this->sequenceGenerator->next(self::SEQUENCE_PREFIX.$year, $connection);
        }

        if (null !== $this->sequenceGenerator->current(self::CONTINUOUS_SEQUENCE, $connection)) {
            return $this->sequenceGenerator->next(self::CONTINUOUS_SEQUENCE, $connection);
        }

        // The first number of the series follows what the yearly ones already gave.
        return $this->sequenceGenerator->next(self::CONTINUOUS_SEQUENCE, $connection, max(
            $this->highestNumberUsed($format, $connection),
            (int) $this->sequenceGenerator->current(self::SEQUENCE_PREFIX.$year, $connection),
        ));
    }

    private function highestNumberUsed(string $format, ConnectionInterface $connection): int
    {
        $around = explode('%number%', $format);

        if (2 !== \count($around)) {
            return 0;
        }

        [$prefix, $suffix] = $around;
        $number = 'SUBSTRING(`invoice_ref`, :prefix_length + 1, CHAR_LENGTH(`invoice_ref`) - :affixes_length)';
        $statement = $connection->prepare(
            'SELECT MAX(CAST('.$number.' AS UNSIGNED)) FROM `order`
             WHERE `invoice_ref` LIKE :pattern AND '.$number." REGEXP '^[0-9]{1,9}$'"
        );
        $statement->bindValue(':prefix_length', mb_strlen($prefix), \PDO::PARAM_INT);
        $statement->bindValue(':affixes_length', mb_strlen($prefix.$suffix), \PDO::PARAM_INT);
        $statement->bindValue(':pattern', addcslashes($prefix, '%_\\').'%'.addcslashes($suffix, '%_\\'), \PDO::PARAM_STR);
        $statement->execute();

        return (int) $statement->fetchColumn();
    }

    private function configuredFormat(): string
    {
        return ConfigQuery::read(self::CONFIG_FORMAT, self::DEFAULT_FORMAT) ?: self::DEFAULT_FORMAT;
    }

    private function format(string $year, int $number): string
    {
        return str_replace(
            ['%year%', '%number%'],
            [$year, str_pad((string) $number, 6, '0', \STR_PAD_LEFT)],
            $this->configuredFormat(),
        );
    }
}
