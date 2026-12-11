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

use Propel\Runtime\Collection\ObjectCollection;
use Thelia\Model\Base\ChoiceFilterOtherQuery as BaseChoiceFilterOtherQuery;
use Thelia\Model\Map\ChoiceFilterOtherI18nTableMap;
use Thelia\Model\Map\ChoiceFilterOtherTableMap;

/**
 * Skeleton subclass for performing query and update operations on the 'choice_filter_other' table.
 *
 * You should add additional methods to this class to meet the
 * application requirements.  This class will only be generated as
 * long as it does not already exist in the output directory.
 */
class ChoiceFilterOtherQuery extends BaseChoiceFilterOtherQuery
{
    public static function findOther($locales = ['en_US']): array|ObjectCollection
    {
        $otherQuery = self::create();

        // The title in the first of the locales the filter is translated in, picked in a
        // subquery: joined, the filter came once per locale, and a GROUP BY would select
        // columns it does not aggregate (invalid under ONLY_FULL_GROUP_BY).
        $locales = implode(',', array_map(static fn ($value): string => "'".str_replace("'", "''", (string) $value)."'", $locales));

        $otherQuery->withColumn(
            \sprintf(
                '(SELECT `title_pick`.TITLE FROM %s `title_pick` WHERE `title_pick`.ID = %s AND `title_pick`.LOCALE IN (%s) ORDER BY FIELD(`title_pick`.LOCALE, %s) LIMIT 1)',
                ChoiceFilterOtherI18nTableMap::TABLE_NAME,
                ChoiceFilterOtherTableMap::COL_ID,
                $locales,
                $locales,
            ),
            'Title',
        );

        // The GROUP BY this replaces returned the rows in id order.
        $otherQuery->orderById();

        return $otherQuery->find();
    }
}
