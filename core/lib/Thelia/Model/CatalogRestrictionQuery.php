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
use Thelia\Domain\Catalog\Restriction\CatalogRestrictionMode;
use Thelia\Model\Base\CatalogRestrictionQuery as BaseCatalogRestrictionQuery;

class CatalogRestrictionQuery extends BaseCatalogRestrictionQuery
{
    /**
     * To call before a category, a brand or a product is deleted: its rules go with it, except the last
     * allow rule of a group or a customer. That one stays without a target, and opens nothing: without
     * it, the whole catalog would open to somebody who was shown a part of it.
     *
     * @param 'CategoryId'|'BrandId'|'ProductId' $target
     */
    public static function forgetTheTarget(string $target, int $targetId, ?ConnectionInterface $connection = null): void
    {
        foreach (self::create()->filterBy($target, $targetId)->find($connection) as $rule) {
            if (CatalogRestrictionMode::Allow->value === $rule->getMode() && !self::hasAnotherAllowRule($rule, $connection)) {
                $rule->setByName($target, null);
                $rule->save($connection);

                continue;
            }

            $rule->delete($connection);
        }
    }

    private static function hasAnotherAllowRule(CatalogRestriction $rule, ?ConnectionInterface $connection): bool
    {
        return self::create()
            ->filterByCustomerGroupId($rule->getCustomerGroupId())
            ->filterByCustomerId($rule->getCustomerId())
            ->filterByMode(CatalogRestrictionMode::Allow->value)
            ->filterById($rule->getId(), Criteria::NOT_EQUAL)
            ->exists($connection);
    }
}
