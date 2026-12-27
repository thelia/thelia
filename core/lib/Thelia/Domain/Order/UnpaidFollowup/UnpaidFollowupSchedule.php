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

namespace Thelia\Domain\Order\UnpaidFollowup;

/**
 * The steps an unpaid order goes through, counted in hours from its creation: reminders,
 * then, if the merchant wants one, a cancellation.
 *
 * Stored as JSON in the settings of the shop, a list of steps such as
 * `[{"delay_hours": 24, "type": "reminder", "message": "order_unpaid_reminder"},
 * {"delay_hours": 168, "type": "cancel"}]`. An empty value is an empty schedule: nothing
 * is ever sent nor cancelled. The steps are kept sorted by delay, whatever the order they
 * were written in, and each delay is the key that tells a step already applied to an order.
 */
final readonly class UnpaidFollowupSchedule
{
    /**
     * @param list<UnpaidFollowupStep> $steps sorted by delay, no two with the same delay
     */
    private function __construct(
        private array $steps,
    ) {
    }

    public static function none(): self
    {
        return new self([]);
    }

    /**
     * @param callable(string): bool $messageExists whether the shop has a message of this code
     *
     * @throws InvalidUnpaidFollowupScheduleException
     */
    public static function fromJson(string $json, callable $messageExists): self
    {
        if ('' === trim($json)) {
            return self::none();
        }

        try {
            $decoded = json_decode($json, true, 4, \JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new InvalidUnpaidFollowupScheduleException('The unpaid order follow-up is not valid JSON.', previous: $e);
        }

        if (!\is_array($decoded) || !array_is_list($decoded)) {
            throw new InvalidUnpaidFollowupScheduleException('The unpaid order follow-up must be a list of steps.');
        }

        $steps = [];

        foreach ($decoded as $position => $rawStep) {
            $step = self::stepFrom($rawStep, $position + 1, $messageExists);

            if (isset($steps[$step->delayHours])) {
                throw new InvalidUnpaidFollowupScheduleException(\sprintf('Two steps of the unpaid order follow-up share the delay of %d hours.', $step->delayHours));
            }

            $steps[$step->delayHours] = $step;
        }

        ksort($steps);
        $steps = array_values($steps);

        foreach ($steps as $index => $step) {
            if ($step->isCancellation() && $index !== \count($steps) - 1) {
                throw new InvalidUnpaidFollowupScheduleException('The cancellation must be the last step of the unpaid order follow-up: nothing can follow it.');
            }
        }

        return new self($steps);
    }

    /**
     * @return list<UnpaidFollowupStep>
     */
    public function steps(): array
    {
        return $this->steps;
    }

    public function isEmpty(): bool
    {
        return [] === $this->steps;
    }

    public function firstDelayHours(): ?int
    {
        return ($this->steps[0] ?? null)?->delayHours;
    }

    /**
     * The step to apply now to an order this many hours old, null when there is none.
     *
     * The latest step whose delay has passed and that comes after the last one applied: an
     * order a run missed for a while gets the step it is due, not every step it went past in
     * the meantime, so a customer never receives two reminders in a row.
     */
    public function stepDue(int $ageHours, ?int $lastAppliedDelayHours): ?UnpaidFollowupStep
    {
        $due = null;

        foreach ($this->steps as $step) {
            if ($step->delayHours > $ageHours) {
                break;
            }

            if (null === $lastAppliedDelayHours || $step->delayHours > $lastAppliedDelayHours) {
                $due = $step;
            }
        }

        return $due;
    }

    /**
     * @param callable(string): bool $messageExists
     */
    private static function stepFrom(mixed $rawStep, int $position, callable $messageExists): UnpaidFollowupStep
    {
        if (!\is_array($rawStep)) {
            throw new InvalidUnpaidFollowupScheduleException(\sprintf('Step %d of the unpaid order follow-up is not a step.', $position));
        }

        $delay = $rawStep['delay_hours'] ?? null;

        if (!\is_int($delay) || $delay <= 0) {
            throw new InvalidUnpaidFollowupScheduleException(\sprintf('Step %d of the unpaid order follow-up needs a delay of at least one hour.', $position));
        }

        $kind = \is_string($rawStep['type'] ?? null) ? UnpaidFollowupStepKind::tryFrom($rawStep['type']) : null;

        if (null === $kind) {
            throw new InvalidUnpaidFollowupScheduleException(\sprintf('Step %d of the unpaid order follow-up is neither a reminder nor a cancellation.', $position));
        }

        if (UnpaidFollowupStepKind::CANCEL === $kind) {
            return new UnpaidFollowupStep($delay, $kind);
        }

        $messageCode = $rawStep['message'] ?? null;

        if (!\is_string($messageCode) || '' === $messageCode || !$messageExists($messageCode)) {
            throw new InvalidUnpaidFollowupScheduleException(\sprintf('Step %d of the unpaid order follow-up names no e-mail message of the shop.', $position));
        }

        return new UnpaidFollowupStep($delay, $kind, $messageCode);
    }
}
