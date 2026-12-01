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

namespace Thelia\Core\DependencyInjection\Compiler;

use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\Compiler\PriorityTaggedServiceTrait;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Thelia\Domain\OrderApproval\Service\OrderApprovalRuleEvaluator;

/**
 * Hands every rule that may send an order to an approver to the evaluator: the four of the core
 * and the ones a module declares by implementing
 * {@see \Thelia\Domain\OrderApproval\Rule\OrderApprovalRuleInterface}, which autoconfiguration
 * tags. A higher `priority` on the tag asks the rule earlier, and puts its reason first.
 */
class RegisterOrderApprovalRulePass implements CompilerPassInterface
{
    use PriorityTaggedServiceTrait;

    public const string TAG = 'thelia.order_approval.rule';

    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasDefinition(OrderApprovalRuleEvaluator::class)) {
            return;
        }

        $container->getDefinition(OrderApprovalRuleEvaluator::class)
            ->setArgument('$rules', $this->findAndSortTaggedServices(self::TAG, $container));
    }
}
