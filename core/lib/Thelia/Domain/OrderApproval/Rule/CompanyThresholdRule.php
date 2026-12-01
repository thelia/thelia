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

namespace Thelia\Domain\OrderApproval\Rule;

use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;
use Thelia\Core\Template\Helper\FormatService;
use Thelia\Core\Translation\Translator;
use Thelia\Domain\Company\Checkout\Service\SpendingAmount;
use Thelia\Domain\Company\Service\CompanyAmount;
use Thelia\Model\Currency;

/**
 * The order goes over the approval threshold of the company, whoever the buyer is.
 */
#[AsTaggedItem(priority: 20)]
final readonly class CompanyThresholdRule implements OrderApprovalRuleInterface
{
    public const string CODE = 'company.approval_threshold';

    public function __construct(private ?FormatService $format = null)
    {
    }

    public function code(): string
    {
        return self::CODE;
    }

    public function evaluate(OrderApprovalContext $context): ?OrderApprovalTrigger
    {
        $threshold = $context->membership->approvalThreshold;
        $total = $context->total;

        if (null === $threshold || null === $total || CompanyAmount::compare($total, $threshold) <= 0) {
            return null;
        }

        return new OrderApprovalTrigger(
            self::CODE,
            Translator::getInstance()->trans(
                'This order of %total exceeds the %threshold above which your company approves every order.',
                ['%total' => $this->shown($total), '%threshold' => $this->shown($threshold)],
            ),
            ['threshold' => SpendingAmount::display($threshold), 'total' => SpendingAmount::display($total)],
        );
    }

    private function shown(string $amount): string
    {
        return $this->format?->price($amount, Currency::getDefaultCurrency()->getId(), Translator::getInstance()->getLocale()) ?? SpendingAmount::display($amount);
    }
}
