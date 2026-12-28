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

namespace Thelia\Tests\Support;

use Propel\Runtime\Map\TableMap;
use Thelia\Core\Hook\ModuleHookConfigurationStore;
use Thelia\Core\HttpFoundation\Request;
use Thelia\Core\HttpFoundation\Session\Session;
use Thelia\Domain\SaleUnit\Config\SaleUnitConfigScope;
use Thelia\Model\AreaZipCodeRuleQuery;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Country;
use Thelia\Model\Currency;
use Thelia\Model\Lang;
use Thelia\Model\ModuleConfigQuery;
use Thelia\Model\ModuleQuery;
use Thelia\Model\OrderReturnStatusQuery;
use Thelia\Model\OrderStatusQuery;
use Thelia\Model\TaxRuleQuery;

/**
 * The rows the core keeps in memory for the length of a request: the default country,
 * currency and language, the tax rules of a product, the order statuses, the
 * configuration, and every row Propel keeps in its pools of instances. A test is one
 * request, and its rows are rolled back with it: the next test would read rows that
 * no longer exist, or ids the database hands out again to other rows.
 *
 * They also hold each other: an order status kept for the next test holds every order
 * given that status, each order its customer, each customer its addresses and carts.
 * A page that turns one of them into an array walks all the rows of the tests before it.
 */
final class RowsKeptInMemory
{
    public static function forget(): void
    {
        SaleUnitConfigScope::reset();
        ConfigQuery::resetCache();
        Country::resetDefaultCountryCache();
        Lang::resetActiveLangsCache();
        ModuleQuery::resetActivated();
        ModuleConfigQuery::resetConfigCache();
        OrderReturnStatusQuery::resetCache();
        AreaZipCodeRuleQuery::forgetRuleSets();

        foreach ([
            [Currency::class, 'defaultCurrency', null],
            [Lang::class, 'defaultLanguage', null],
            [TaxRuleQuery::class, 'caches', []],
            [OrderStatusQuery::class, 'statusIdListsCache', []],
            [OrderStatusQuery::class, 'statusModelCache', []],
            [ModuleHookConfigurationStore::class, 'configuration', null],
            [Session::class, 'transientCart', null],
            [Request::class, 'isAdminEnv', false],
        ] as [$class, $property, $emptyValue]) {
            (new \ReflectionProperty($class, $property))->setValue(null, $emptyValue);
        }

        foreach (get_declared_classes() as $class) {
            if (is_subclass_of($class, TableMap::class) && method_exists($class, 'clearInstancePool')) {
                $class::clearInstancePool();
            }
        }
    }
}
