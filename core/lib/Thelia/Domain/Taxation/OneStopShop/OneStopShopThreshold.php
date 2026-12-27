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

namespace Thelia\Domain\Taxation\OneStopShop;

use Thelia\Model\ConfigQuery;

/**
 * The sales of a calendar year to consumers of other member states against the threshold
 * above which they are taxed in the consumer's country. The threshold is a declaration the
 * merchant makes: crossing it changes no VAT by itself.
 */
final readonly class OneStopShopThreshold
{
    public const string CONFIG_KEY = 'oss_threshold';

    public const int DEFAULT_THRESHOLD = 10000;

    /** From this share of the threshold, the sales are said to approach it. */
    public const float APPROACHING_SHARE = 0.8;

    public function __construct(
        public int $year,
        public int $salesCents,
        public int $thresholdCents,
        public int $reconstitutedCount,
    ) {
    }

    /**
     * The threshold the shop configured, in cents, DEFAULT_THRESHOLD when unset or invalid.
     */
    public static function configuredCents(): int
    {
        $value = trim((string) ConfigQuery::read(self::CONFIG_KEY, (string) self::DEFAULT_THRESHOLD));

        if (!is_numeric($value) || (float) $value <= 0) {
            return self::DEFAULT_THRESHOLD * 100;
        }

        return (int) round((float) $value * 100);
    }

    public function state(): ThresholdState
    {
        if ($this->salesCents > $this->thresholdCents) {
            return ThresholdState::CROSSED;
        }

        if ($this->salesCents >= (int) round($this->thresholdCents * self::APPROACHING_SHARE)) {
            return ThresholdState::APPROACHING;
        }

        return ThresholdState::BELOW;
    }

    /**
     * What is left before the threshold, 0 once it is crossed.
     */
    public function remainingCents(): int
    {
        return max(0, $this->thresholdCents - $this->salesCents);
    }
}
