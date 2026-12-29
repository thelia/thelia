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

use Propel\Runtime\Connection\ConnectionInterface;
use Thelia\Domain\TradeTerms\TradeTermsModuleAccess;
use Thelia\Model\Base\TradeTermsModule as BaseTradeTermsModule;

class TradeTermsModule extends BaseTradeTermsModule
{
    /**
     * A module allowed again: the list speaks for itself, an empty one included.
     */
    public function postSave(?ConnectionInterface $con = null): void
    {
        parent::postSave($con);

        if (TradeTermsModuleAccess::Allow->value !== $this->getAccess()) {
            return;
        }

        $terms = $this->getTradeTerms($con);
        $moduleType = (int) $this->getModule($con)?->getType();

        if (null !== $terms && $terms->restrictsModulesOfType($moduleType)) {
            $terms->restrictModulesOfType($moduleType, false)->save($con);
        }
    }
}
