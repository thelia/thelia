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

namespace Thelia\Domain\Purchasing\Replenishment;

use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The replenishment of all the suppliers, kept a few minutes for what only needs a glance at it:
 * the count of the dashboard, one line read through the API. Computing it reads the whole
 * catalogue, which takes about a second on a large one.
 *
 * A plan is kept for the day, the two durations, the forecast mode, the default lead time and the safety margin it was computed with; creating a draft, a
 * reception and a change of the supplier links forget it (ReplenishmentPlanCacheInvalidator), and
 * the screen stores the plan it computes. Anything else (a sale, a stock moved by hand) shows
 * within LIFETIME seconds.
 */
final readonly class ReplenishmentPlanCache
{
    public const int LIFETIME = 300;

    private const string KEY = 'thelia_purchasing_replenishment_plan';

    public function __construct(
        private ReplenishmentCalculator $calculator,
        private ReplenishmentSettings $settings,
        #[Autowire(service: 'cache.app')]
        private CacheItemPoolInterface $pool,
    ) {
    }

    /** The plan kept, or computed now when none is kept for this day and these settings. */
    public function plan(\DateTimeImmutable $today): ReplenishmentPlan
    {
        $today = $today->setTime(0, 0);
        $kept = $this->pool->getItem(self::KEY)->get();

        if ($kept instanceof ReplenishmentPlan
            && $kept->today == $today
            && $kept->forecastDays === $this->settings->forecastDays()
            && $kept->coverageDays === $this->settings->coverageDays()
            && $kept->forecastMode === $this->settings->forecastMode()
            && $kept->defaultLeadTimeDays === $this->settings->defaultLeadTimeDays()
            // A plan serialized before the update has no such property.
            && ($kept->safetyDays ?? null) === $this->settings->safetyDays()) {
            return $kept;
        }

        return $this->refresh($today);
    }

    /** The plan computed now, and kept. */
    public function refresh(\DateTimeImmutable $today): ReplenishmentPlan
    {
        $plan = $this->calculator->compute($today);
        $item = $this->pool->getItem(self::KEY);
        $this->pool->save($item->set($plan)->expiresAfter(self::LIFETIME));

        return $plan;
    }

    public function clear(): void
    {
        $this->pool->deleteItem(self::KEY);
    }
}
