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

namespace Thelia\Domain\OrderApproval\Service;

use Thelia\Core\Template\Helper\FormatService;
use Thelia\Core\Translation\Translator;
use Thelia\Domain\Company\Checkout\Exception\CompanyOrderLimitExceededException;
use Thelia\Domain\Company\Checkout\Exception\CompanyPeriodLimitExceededException;
use Thelia\Domain\OrderApproval\Rule\AlwaysApproveRule;
use Thelia\Domain\OrderApproval\Rule\CompanyThresholdRule;
use Thelia\Domain\OrderApproval\Rule\OrderApprovalTrigger;
use Thelia\Model\Currency;
use Thelia\Model\OrderApprovalRequest;

/**
 * Why a request waits, in the language of its reader. The sentence kept on the request was written
 * in the language the buyer paid in: a rule of the core is told again from its code and its figures,
 * the rule of a module, whose sentence only the module knows, as it was written.
 */
final readonly class OrderApprovalReasons
{
    /** The figures of each sentence are the details of the trigger, amounts of the default currency. */
    private const array MESSAGES = [
        CompanyOrderLimitExceededException::VIOLATION_CODE => ['This order of %total exceeds the %limit your company allows for a single order.', ['total', 'limit']],
        CompanyPeriodLimitExceededException::VIOLATION_CODE => ['This order of %total, added to the %spent already ordered over the period, exceeds the %limit your company allows.', ['total', 'spent', 'limit']],
        CompanyThresholdRule::CODE => ['This order of %total exceeds the %threshold above which your company approves every order.', ['total', 'threshold']],
        AlwaysApproveRule::CODE => ['Your company approves every order you place.', []],
    ];

    public function __construct(private FormatService $format)
    {
    }

    /**
     * @return list<OrderApprovalTrigger>
     */
    public function of(OrderApprovalRequest $request, string $locale): array
    {
        return array_map(
            fn (OrderApprovalTrigger $trigger): OrderApprovalTrigger => new OrderApprovalTrigger($trigger->code, $this->messageOf($trigger, $locale), $trigger->details),
            OrderApprovalReader::triggersOf($request),
        );
    }

    private function messageOf(OrderApprovalTrigger $trigger, string $locale): string
    {
        [$message, $figures] = self::MESSAGES[$trigger->code] ?? [null, []];

        if (null === $message) {
            return $trigger->message;
        }

        $parameters = [];

        foreach ($figures as $figure) {
            $amount = $trigger->details[$figure] ?? null;

            if (!is_numeric($amount)) {
                return $trigger->message;
            }

            $parameters['%'.$figure] = $this->format->price((string) $amount, (int) Currency::getDefaultCurrency()->getId(), $locale);
        }

        return Translator::getInstance()->trans($message, $parameters, null, $locale);
    }
}
