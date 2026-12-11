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

use Thelia\Domain\Purchasing\Enum\SupplierOrderState;
use Thelia\Model\SupplierOrderLine;

/**
 * The state the receptions put a sent order in: nothing received, part of it, or all of it.
 */
final class ReceptionProgress
{
    /**
     * @param iterable<SupplierOrderLine> $lines
     */
    public static function stateOf(iterable $lines): SupplierOrderState
    {
        $anythingReceived = false;
        $everythingReceived = true;

        foreach ($lines as $line) {
            $received = (float) $line->getReceivedQuantity();

            if ($received > ExpectedQuantityReader::NOTHING) {
                $anythingReceived = true;
            }

            if (self::stillExpected($line) > ExpectedQuantityReader::NOTHING) {
                $everythingReceived = false;
            }
        }

        return match (true) {
            !$anythingReceived => SupplierOrderState::Sent,
            $everythingReceived => SupplierOrderState::Received,
            default => SupplierOrderState::PartiallyReceived,
        };
    }

    /** What the line still expects: confirmed, or ordered, less received, never below zero. */
    public static function stillExpected(SupplierOrderLine $line): float
    {
        $awaited = null !== $line->getConfirmedQuantity() ? (float) $line->getConfirmedQuantity() : (float) $line->getQuantity();

        return max(0.0, $awaited - (float) $line->getReceivedQuantity());
    }

    /** What was received beyond what the line awaited, for the warning of a surplus. */
    public static function surplus(SupplierOrderLine $line): float
    {
        $awaited = null !== $line->getConfirmedQuantity() ? (float) $line->getConfirmedQuantity() : (float) $line->getQuantity();
        $surplus = (float) $line->getReceivedQuantity() - $awaited;

        return $surplus > ExpectedQuantityReader::NOTHING ? $surplus : 0.0;
    }
}
