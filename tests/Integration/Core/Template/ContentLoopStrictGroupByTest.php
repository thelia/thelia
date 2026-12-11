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

use Thelia\Core\Template\Loop\LoopExecutor;
use Thelia\Model\Content;
use Thelia\Model\ContentFolder;
use Thelia\Model\Folder;
use Thelia\Test\FixtureFactory;
use Thelia\Test\IntegrationTestCase;

/**
 * The content loop runs on a session that may keep ONLY_FULL_GROUP_BY (the kernel
 * only removes it when the server lets it): a content held by several folders is
 * listed once, with the position and folder of one of them, without a GROUP BY
 * over columns the query does not aggregate.
 */
final class ContentLoopStrictGroupByTest extends IntegrationTestCase
{
    private string $originalSqlMode = '';

    private FixtureFactory $factory;

    protected function setUp(): void
    {
        parent::setUp();

        $connection = $this->getPropelConnection();
        $this->originalSqlMode = (string) $connection->query('SELECT @@SESSION.sql_mode')->fetchColumn();
        $connection->exec("SET SESSION sql_mode = 'ONLY_FULL_GROUP_BY,STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION'");

        $this->factory = $this->createFixtureFactory();
    }

    protected function tearDown(): void
    {
        $this->getPropelConnection()->exec(\sprintf("SET SESSION sql_mode = '%s'", addslashes($this->originalSqlMode)));

        parent::tearDown();
    }

    public function testAContentInSeveralAskedFoldersIsListedOnceWithItsFirstFolder(): void
    {
        $first = $this->factory->folder();
        $second = $this->factory->folder();
        $content = $this->factory->content($second);
        $this->addToFolder($content, $first, 7);

        $rows = $this->rows(['id' => $content->getId(), 'folder' => $first->getId().','.$second->getId()]);

        self::assertCount(1, $rows);
        self::assertSame((int) $content->getId(), (int) $rows[0]['ID']);
        // The row of the folder with the lowest id is the one read.
        self::assertSame(7, (int) $rows[0]['POSITION']);
        self::assertSame((int) $second->getId(), (int) $rows[0]['DEFAULT_FOLDER']);
    }

    public function testAContentIsListedOnceWithItsDefaultFolderWhenNoFolderIsAsked(): void
    {
        $default = $this->factory->folder();
        $other = $this->factory->folder();
        $content = $this->factory->content($default);
        $this->addToFolder($content, $other, 3);

        $rows = $this->rows(['id' => $content->getId()]);

        self::assertCount(1, $rows);
        self::assertSame((int) $default->getId(), (int) $rows[0]['DEFAULT_FOLDER']);
    }

    public function testExcludingOneFolderListsOnceAContentHeldByTwoOthers(): void
    {
        $default = $this->factory->folder();
        $second = $this->factory->folder();
        $excluded = $this->factory->folder();
        $content = $this->factory->content($default);
        $this->addToFolder($content, $second, 2);
        $this->addToFolder($content, $excluded, 3);
        $onlyExcluded = $this->factory->content($excluded);

        $rows = $this->rows([
            'id' => $content->getId().','.$onlyExcluded->getId(),
            'exclude_folder' => $excluded->getId(),
        ]);

        self::assertSame([(int) $content->getId()], array_map(static fn (array $row): int => (int) $row['ID'], $rows));
    }

    public function testThePageAndTheOrderAreTheOnesOfOneRowPerContent(): void
    {
        $first = $this->factory->folder();
        $second = $this->factory->folder();
        $ids = [];

        foreach (['C', 'A', 'B'] as $title) {
            $content = $this->factory->content($first, ['title' => 'Strict group by '.$title]);
            $this->addToFolder($content, $second, 1);
            $ids[$title] = (int) $content->getId();
        }

        $arguments = [
            'id' => implode(',', $ids),
            'folder' => $first->getId().','.$second->getId(),
            'order' => 'alpha',
        ];

        self::assertSame([$ids['A'], $ids['B'], $ids['C']], array_map(static fn (array $row): int => (int) $row['ID'], $this->rows($arguments)));
        self::assertSame([$ids['B']], array_map(static fn (array $row): int => (int) $row['ID'], $this->rows($arguments + ['offset' => 1, 'limit' => 1])));
    }

    private function addToFolder(Content $content, Folder $folder, int $position): void
    {
        (new ContentFolder())
            ->setContentId($content->getId())
            ->setFolderId($folder->getId())
            ->setDefaultFolder(0)
            ->setPosition($position)
            ->save($this->getPropelConnection());
    }

    /**
     * @param array<string, mixed> $arguments
     *
     * @return list<array<string, mixed>>
     */
    private function rows(array $arguments): array
    {
        $rows = [];

        foreach ($this->getService(LoopExecutor::class)->execute('content', $arguments) as $row) {
            $rows[] = $row->getVarVal();
        }

        return $rows;
    }
}
