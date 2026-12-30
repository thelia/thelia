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

namespace Thelia\Tests\Integration\Domain\DataTransfer;

use Propel\Runtime\ActiveQuery\ModelCriteria;
use Thelia\Domain\DataTransfer\Export\AbstractExport;
use Thelia\Model\CategoryQuery;
use Thelia\Test\IntegrationTestCase;

/**
 * An export of a module that gives a query is read page by page: rows its sort leaves equal are
 * ranked by primary key, or a page could repeat a row and another one never be written.
 */
final class PaginatedExportOrderTest extends IntegrationTestCase
{
    public function testRowsTheSortLeavesEqualAreRankedByPrimaryKey(): void
    {
        $factory = $this->createFixtureFactory();
        $expected = [];

        foreach (range(1, 3) as $ignored) {
            $expected[] = (int) $factory->category(['visible' => 1])->getId();
        }

        $query = CategoryQuery::create()->filterById($expected)->orderByVisible('desc');
        $export = new class($query) extends AbstractExport {
            public function __construct(private readonly ModelCriteria $query)
            {
            }

            protected function getData(): ModelCriteria
            {
                return $this->query;
            }
        };

        self::assertSame(array_reverse($expected), array_map(static fn (array $row): int => (int) $row['category.id'], iterator_to_array($export, false)));
    }
}
