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

namespace Thelia\Tests\Integration\Core\Template;

use PHPUnit\Framework\Attributes\TestWith;
use Thelia\Core\Template\Loop\LoopExecutor;
use Thelia\Test\IntegrationTestCase;

/**
 * A loop built on an array gives its pages as a loop built on a query does: from the first
 * row on, `limit` rows a page, each row on one page only.
 */
final class ArrayLoopPagesTest extends IntegrationTestCase
{
    /**
     * @param list<int> $expectedRanks
     */
    #[TestWith([['limit' => 2, 'page' => 1], [0, 1]])]
    #[TestWith([['limit' => 2, 'page' => 2], [2, 3]])]
    #[TestWith([['limit' => 2, 'page' => 3], [4]])]
    #[TestWith([['limit' => 2, 'page' => 4], []])]
    #[TestWith([['page' => 1], [0, 1, 2, 3, 4]])]
    #[TestWith([['limit' => 2], [0, 1]])]
    #[TestWith([['limit' => 2, 'offset' => 1], [1, 2]])]
    public function testAPageStartsAtItsFirstRowAndHoldsLimitRows(array $arguments, array $expectedRanks): void
    {
        $factory = $this->createFixtureFactory();
        $parent = $factory->category();
        $children = [];

        for ($i = 1; $i <= 5; ++$i) {
            $child = $factory->category(['parent' => $parent->getId(), 'position' => $i]);
            $child->setLocale('en_US')->setTitle('Child '.$i)->save($this->getPropelConnection());
            $children[] = (int) $child->getId();
        }

        $found = [];

        foreach ($this->getService(LoopExecutor::class)->execute('category-tree', ['category' => $parent->getId()] + $arguments) as $row) {
            $found[] = (int) $row->get('ID');
        }

        self::assertSame(array_map(static fn (int $rank): int => $children[$rank], $expectedRanks), $found);
    }

    /**
     * `limit` reads the same in the two families of loops when it is not a number of rows.
     */
    #[TestWith([['limit' => 0]])]
    #[TestWith([['limit' => 0, 'page' => 1]])]
    #[TestWith([['limit' => -1]])]
    #[TestWith([['limit' => -1, 'offset' => 1]])]
    #[TestWith([['limit' => -1, 'page' => 1]])]
    #[TestWith([['limit' => -1, 'page' => 2]])]
    public function testALimitOfZeroOrLessGivesTheRowsALoopBuiltOnAQueryGives(array $arguments): void
    {
        $factory = $this->createFixtureFactory();
        $parent = $factory->category();

        for ($i = 1; $i <= 3; ++$i) {
            $factory->category(['parent' => $parent->getId(), 'position' => $i])->setLocale('en_US')->setTitle('Child '.$i)->save($this->getPropelConnection());
        }

        $executor = $this->getService(LoopExecutor::class);
        $found = [];

        foreach (['category' => 'parent', 'category-tree' => 'category'] as $loop => $parentArgument) {
            $found[$loop] = [];

            foreach ($executor->execute($loop, [$parentArgument => $parent->getId()] + $arguments) as $row) {
                $found[$loop][] = (int) $row->get('ID');
            }
        }

        self::assertSame($found['category'], $found['category-tree']);
    }
}
