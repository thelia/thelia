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
use Thelia\Core\Translation\Translator;

/**
 * Every order of the buyer waits for an approver, as the company set for this buyer.
 */
#[AsTaggedItem(priority: 10)]
final readonly class AlwaysApproveRule implements OrderApprovalRuleInterface
{
    public const string CODE = 'company.approval_always';

    public function code(): string
    {
        return self::CODE;
    }

    public function evaluate(OrderApprovalContext $context): ?OrderApprovalTrigger
    {
        if (!$context->membership->approvalAlways) {
            return null;
        }

        return new OrderApprovalTrigger(
            self::CODE,
            Translator::getInstance()->trans('Your company approves every order you place.'),
        );
    }
}
