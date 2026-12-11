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

namespace Thelia\Domain\Purchasing\SupplierOrder;

use Propel\Runtime\Connection\ConnectionInterface;
use Thelia\Domain\Sequence\GaplessSequenceGenerator;
use Thelia\Model\ConfigQuery;
use Thelia\Model\SupplierOrderQuery;

/**
 * Numbers the supplier orders from a gapless sequence, in the format the shop set
 * (`supplier_order_ref_format`, PO00000012 by default).
 */
final readonly class SupplierOrderRefAllocator
{
    public const string SEQUENCE_NAME = 'supplier_order_ref';

    public const string CONFIG_FORMAT = 'supplier_order_ref_format';

    public const string DEFAULT_FORMAT = 'PO%08d';

    private const int MAXIMUM_ATTEMPTS = 5;

    public function __construct(private GaplessSequenceGenerator $sequenceGenerator)
    {
    }

    /**
     * Must run inside the transaction that writes the supplier order.
     */
    public function allocate(ConnectionInterface $connection): string
    {
        for ($attempt = 0; $attempt < self::MAXIMUM_ATTEMPTS; ++$attempt) {
            $ref = $this->format($this->sequenceGenerator->next(self::SEQUENCE_NAME, $connection));

            // A format changed back to an earlier one can land on a reference that exists: the
            // number is lost, the reference is not given twice.
            if (!SupplierOrderQuery::create()->filterByRef($ref)->exists($connection)) {
                return $ref;
            }
        }

        throw new \LogicException('The format of the supplier order references keeps giving references that are already taken.');
    }

    public function format(int $number): string
    {
        $format = (string) ConfigQuery::read(self::CONFIG_FORMAT, self::DEFAULT_FORMAT);

        // One number placeholder and no other: anything else is a typo, not a wish.
        if (1 !== preg_match('/^[^%]*%0?\d{0,2}d[^%]*$/D', $format)) {
            $format = self::DEFAULT_FORMAT;
        }

        return mb_substr(\sprintf($format, $number), 0, 45);
    }
}
