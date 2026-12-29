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

namespace Thelia\Model;

use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\Connection\ConnectionInterface;
use Thelia\Domain\TradeTerms\TradeTermsModuleAccess;
use Thelia\Model\Base\TradeTermsQuery as BaseTradeTermsQuery;

class TradeTermsQuery extends BaseTradeTermsQuery
{
    /**
     * To call before a module is deleted. An empty list of allowed modules opens every one of them: the
     * terms that allowed this one alone, of its kind, keep the others closed until one is allowed again.
     */
    public static function keepTheOtherModulesClosed(Module $module, ?ConnectionInterface $connection = null): void
    {
        $rules = TradeTermsModuleQuery::create()
            ->filterByModuleId($module->getId())
            ->filterByAccess(TradeTermsModuleAccess::Allow->value)
            ->find($connection);

        foreach ($rules as $rule) {
            $allowsAnother = TradeTermsModuleQuery::create()
                ->filterByTradeTermsId($rule->getTradeTermsId())
                ->filterByAccess(TradeTermsModuleAccess::Allow->value)
                ->filterByModuleId($module->getId(), Criteria::NOT_EQUAL)
                ->useModuleQuery()
                    ->filterByType($module->getType())
                ->endUse()
                ->exists($connection);

            if (!$allowsAnother) {
                self::create()->findPk($rule->getTradeTermsId(), $connection)
                    ?->restrictModulesOfType((int) $module->getType(), true)
                    ->save($connection);
            }
        }
    }
}
