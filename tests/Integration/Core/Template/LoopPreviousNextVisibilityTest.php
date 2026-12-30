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

use PHPUnit\Framework\Attributes\DataProvider;
use Thelia\Core\Template\Loop\LoopExecutor;
use Thelia\Model\Category;
use Thelia\Test\IntegrationTestCase;

/**
 * On the shop, the previous and the next row of a loop are the nearest online ones. The back
 * office is given the neighbours whatever their state.
 */
final class LoopPreviousNextVisibilityTest extends IntegrationTestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function loops(): iterable
    {
        yield 'product' => ['product'];
        yield 'content' => ['content'];
        yield 'category' => ['category'];
        yield 'folder' => ['folder'];
        yield 'brand' => ['brand'];
    }

    #[DataProvider('loops')]
    public function testARowTakenOfflineIsNeitherThePreviousNorTheNextOne(string $loop): void
    {
        [$first, $offlineBefore, $current, $offlineAfter, $last] = $this->rowsOf($loop);

        self::assertSame([$first, $last], $this->neighboursOf($loop, $current, false));
        self::assertSame([$offlineBefore, $offlineAfter], $this->neighboursOf($loop, $current, true));
    }

    #[DataProvider('loops')]
    public function testThereIsNoNextRowWhenOnlyOfflineOnesFollow(string $loop): void
    {
        $last = $this->rowsOf($loop, [1, 0])[0];

        self::assertSame(-1, $this->neighboursOf($loop, $last, false)[1]);
    }

    /**
     * @param list<int> $visibilities
     *
     * @return list<int> the ids of rows that follow one another, the `visible` of each as given
     */
    private function rowsOf(string $loop, array $visibilities = [1, 0, 1, 0, 1]): array
    {
        $factory = $this->createFixtureFactory();
        $category = $factory->category();
        $folder = $factory->folder();

        // A loop leaves out, on the shop, a row that has no title in any language.
        $titled = static function (Category $row): Category {
            $row->setLocale('en_US')->setTitle('Titled')->save();

            return $row;
        };

        return array_map(static fn (int $visible): int => (int) (match ($loop) {
            'product' => $factory->product($category, $factory->taxRule(), $factory->currency(), ['visible' => $visible, 'title' => 'Titled']),
            'content' => $factory->content($folder, ['visible' => $visible]),
            'category' => $titled($factory->category(['parent' => $category->getId(), 'visible' => $visible])),
            'folder' => $factory->folder((int) $folder->getId(), ['visible' => $visible]),
            'brand' => $factory->brand(['visible' => $visible]),
        })->getId(), $visibilities);
    }

    /**
     * @return array{int, int}
     */
    private function neighboursOf(string $loop, int $id, bool $backendContext): array
    {
        $rows = $this->getService(LoopExecutor::class)->execute($loop, ['id' => $id, 'with_prev_next_info' => true, 'backend_context' => $backendContext]);

        foreach ($rows as $row) {
            return [(int) $row->get('PREVIOUS'), (int) $row->get('NEXT')];
        }

        self::fail('The row itself was not read.');
    }
}
