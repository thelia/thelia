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

namespace Thelia\Tests\Unit\Domain\Order\UnpaidFollowup;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Thelia\Domain\Order\UnpaidFollowup\InvalidUnpaidFollowupScheduleException;
use Thelia\Domain\Order\UnpaidFollowup\UnpaidFollowupSchedule;
use Thelia\Domain\Order\UnpaidFollowup\UnpaidFollowupStepKind;

final class UnpaidFollowupScheduleTest extends TestCase
{
    public function testNoScheduleIsAnEmptyOne(): void
    {
        $schedule = $this->parse('');

        self::assertTrue($schedule->isEmpty());
        self::assertNull($schedule->firstDelayHours());
        self::assertNull($schedule->stepDue(10_000, null));
    }

    public function testStepsWrittenInAnyOrderAreSortedByDelay(): void
    {
        $schedule = $this->parse('[{"delay_hours": 168, "type": "cancel"}, {"delay_hours": 72, "type": "reminder", "message": "second"}, {"delay_hours": 24, "type": "reminder", "message": "first"}]');

        self::assertSame([24, 72, 168], array_map(static fn ($step): int => $step->delayHours, $schedule->steps()));
        self::assertSame(24, $schedule->firstDelayHours());
        self::assertSame('first', $schedule->steps()[0]->messageCode);
        self::assertSame(UnpaidFollowupStepKind::CANCEL, $schedule->steps()[2]->kind);
    }

    public function testTheStepDueIsTheLatestPassedAfterTheLastApplied(): void
    {
        $schedule = $this->parse('[{"delay_hours": 24, "type": "reminder", "message": "first"}, {"delay_hours": 72, "type": "reminder", "message": "second"}, {"delay_hours": 168, "type": "cancel"}]');

        self::assertNull($schedule->stepDue(23, null), 'Too young for the first step.');
        self::assertSame(24, $schedule->stepDue(30, null)?->delayHours);
        self::assertNull($schedule->stepDue(30, 24), 'The first step is applied, the second is not due yet.');
        self::assertSame(72, $schedule->stepDue(80, 24)?->delayHours);
        self::assertSame(72, $schedule->stepDue(100, null)?->delayHours, 'A missed run sends the step due, not the one before it.');
        self::assertSame(168, $schedule->stepDue(200, 72)?->delayHours);
        self::assertNull($schedule->stepDue(500, 168), 'Nothing comes after the last step.');
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function invalidSchedules(): iterable
    {
        yield 'not JSON' => ['{oops', 'not valid JSON'];
        yield 'not a list' => ['{"delay_hours": 24}', 'list of steps'];
        yield 'a step that is no object' => ['[24]', 'Step 1'];
        yield 'a negative delay' => ['[{"delay_hours": -3, "type": "reminder", "message": "first"}]', 'at least one hour'];
        yield 'a delay of zero' => ['[{"delay_hours": 0, "type": "cancel"}]', 'at least one hour'];
        yield 'a delay written as text' => ['[{"delay_hours": "24", "type": "cancel"}]', 'at least one hour'];
        yield 'an unknown type' => ['[{"delay_hours": 24, "type": "sms"}]', 'neither a reminder nor a cancellation'];
        yield 'a reminder without message' => ['[{"delay_hours": 24, "type": "reminder"}]', 'names no e-mail message'];
        yield 'a message the shop does not have' => ['[{"delay_hours": 24, "type": "reminder", "message": "missing"}]', 'names no e-mail message'];
        yield 'two steps with one delay' => ['[{"delay_hours": 24, "type": "reminder", "message": "first"}, {"delay_hours": 24, "type": "cancel"}]', 'share the delay of 24 hours'];
        yield 'a step after the cancellation' => ['[{"delay_hours": 24, "type": "cancel"}, {"delay_hours": 48, "type": "reminder", "message": "first"}]', 'must be the last step'];
    }

    #[DataProvider('invalidSchedules')]
    public function testAnInvalidScheduleIsRefusedWithItsReason(string $json, string $reason): void
    {
        $this->expectException(InvalidUnpaidFollowupScheduleException::class);
        $this->expectExceptionMessage($reason);

        $this->parse($json);
    }

    private function parse(string $json): UnpaidFollowupSchedule
    {
        return UnpaidFollowupSchedule::fromJson($json, static fn (string $code): bool => \in_array($code, ['first', 'second'], true));
    }
}
