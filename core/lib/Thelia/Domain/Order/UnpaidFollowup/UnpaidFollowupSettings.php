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

use Thelia\Log\Tlog;
use Thelia\Model\ConfigQuery;
use Thelia\Model\MessageQuery;
use Thelia\Model\ModuleQuery;
use Thelia\Module\BaseModule;

/**
 * Reads the follow-up of unpaid orders from the settings of the shop.
 *
 * Both settings are empty on a fresh install and after an update, so no shop starts sending
 * reminders or cancelling orders by being updated.
 */
final readonly class UnpaidFollowupSettings
{
    public const string SCHEDULE_CONFIG_KEY = 'unpaid_order_followup_schedule';
    public const string EXCLUDED_PAYMENT_MODULES_CONFIG_KEY = 'unpaid_order_followup_excluded_payment_modules';

    /**
     * The schedule; an empty one when none is set or when the stored one cannot be read,
     * which is logged: a broken setting stops the follow-up rather than guessing at it.
     */
    public function schedule(): UnpaidFollowupSchedule
    {
        try {
            return $this->parse((string) ConfigQuery::read(self::SCHEDULE_CONFIG_KEY, ''));
        } catch (InvalidUnpaidFollowupScheduleException $exception) {
            Tlog::getInstance()->error(\sprintf('The unpaid order follow-up is turned off until its setting is fixed: %s', $exception->getMessage()));

            return UnpaidFollowupSchedule::none();
        }
    }

    /**
     * Reads a schedule the way the stored one is read, for a screen that validates it before
     * saving it.
     *
     * @throws InvalidUnpaidFollowupScheduleException
     */
    public function parse(string $json): UnpaidFollowupSchedule
    {
        return UnpaidFollowupSchedule::fromJson(
            $json,
            static fn (string $code): bool => MessageQuery::create()->filterByName($code)->exists(),
        );
    }

    /**
     * The payment modules whose orders are never followed up, such as a bank transfer or a
     * cheque, which are paid days later as a matter of course. Codes the shop has no payment
     * module of are left out.
     *
     * @return list<int>
     */
    public function excludedPaymentModuleIds(): array
    {
        $codes = array_values(array_filter(array_map(
            trim(...),
            explode(',', (string) ConfigQuery::read(self::EXCLUDED_PAYMENT_MODULES_CONFIG_KEY, '')),
        )));

        if ([] === $codes) {
            return [];
        }

        /** @var list<int|string> $ids */
        $ids = ModuleQuery::create()
            ->filterByType(BaseModule::PAYMENT_MODULE_TYPE)
            ->filterByCode($codes)
            ->select(['Id'])
            ->find()
            ->getData();

        return array_map(intval(...), $ids);
    }
}
