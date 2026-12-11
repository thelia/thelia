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

namespace Thelia\Tests\Unit\Domain\Purchasing;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Thelia\Domain\Purchasing\Enum\SupplierOrderState;

final class SupplierOrderStateTest extends TestCase
{
    /**
     * @return iterable<string, array{0: SupplierOrderState, 1: list<SupplierOrderState>}>
     */
    public static function moves(): iterable
    {
        yield 'a draft is sent or cancelled' => [SupplierOrderState::Draft, [SupplierOrderState::Sent, SupplierOrderState::Cancelled]];
        yield 'a sent order is cancelled or received' => [SupplierOrderState::Sent, [SupplierOrderState::Cancelled, SupplierOrderState::PartiallyReceived, SupplierOrderState::Received]];
        yield 'a partial one is received, closed, or sent again when its reception is cancelled' => [SupplierOrderState::PartiallyReceived, [SupplierOrderState::Received, SupplierOrderState::Closed, SupplierOrderState::Sent]];
        yield 'a received one goes back when its last reception is cancelled' => [SupplierOrderState::Received, [SupplierOrderState::PartiallyReceived, SupplierOrderState::Sent]];
        yield 'a closed one is final' => [SupplierOrderState::Closed, []];
        yield 'a cancelled one is final' => [SupplierOrderState::Cancelled, []];
    }

    /**
     * @param list<SupplierOrderState> $allowed
     */
    #[DataProvider('moves')]
    public function testOnlyTheMovesOfTheDiagramAreAllowed(SupplierOrderState $from, array $allowed): void
    {
        foreach (SupplierOrderState::cases() as $to) {
            self::assertSame(\in_array($to, $allowed, true), $from->canMoveTo($to), $from->value.' to '.$to->value);
        }
    }

    public function testOpenAndAwaitingGoods(): void
    {
        self::assertSame(
            [SupplierOrderState::Draft, SupplierOrderState::Sent, SupplierOrderState::PartiallyReceived],
            array_values(array_filter(SupplierOrderState::cases(), static fn (SupplierOrderState $state): bool => $state->isOpen())),
        );
        self::assertSame(
            [SupplierOrderState::Sent, SupplierOrderState::PartiallyReceived],
            array_values(array_filter(SupplierOrderState::cases(), static fn (SupplierOrderState $state): bool => $state->isAwaitingGoods())),
        );
    }
}
