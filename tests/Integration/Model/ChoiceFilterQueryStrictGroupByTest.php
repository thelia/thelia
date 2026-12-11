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

namespace Thelia\Tests\Integration\Model;

use Propel\Runtime\ActiveRecord\ActiveRecordInterface;
use Thelia\Model\AttributeTemplate;
use Thelia\Model\AttributeTemplateQuery;
use Thelia\Model\ChoiceFilterOther;
use Thelia\Model\ChoiceFilterOtherQuery;
use Thelia\Model\ChoiceFilterQuery;
use Thelia\Model\FeatureTemplate;
use Thelia\Model\FeatureTemplateQuery;
use Thelia\Test\FixtureFactory;
use Thelia\Test\IntegrationTestCase;

/**
 * The attributes, features and other filters of a template are read on a session that
 * may keep ONLY_FULL_GROUP_BY (the kernel only removes it when the server lets it):
 * each one comes once, titled in the first of the asked locales it is translated in,
 * without a GROUP BY over columns the query does not aggregate.
 */
final class ChoiceFilterQueryStrictGroupByTest extends IntegrationTestCase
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

    public function testEachAttributeOfTheTemplateComesOnceWithItsTitleAndPosition(): void
    {
        $template = $this->factory->template();
        $translated = $this->factory->attribute(['title' => 'Colour']);
        $translated->setLocale('fr_FR')->setTitle('Couleur')->save($this->getPropelConnection());
        $englishOnly = $this->factory->attribute(['title' => 'Size']);

        foreach ([$translated, $englishOnly] as $index => $attribute) {
            // The insert takes the next free position: the one under test is set afterwards.
            (new AttributeTemplate())
                ->setAttributeId($attribute->getId())
                ->setTemplateId($template->getId())
                ->save($this->getPropelConnection());
            AttributeTemplateQuery::create()
                ->filterByAttributeId($attribute->getId())
                ->filterByTemplateId($template->getId())
                ->update(['Position' => $index + 5], $this->getPropelConnection());
        }

        $rows = $this->rows(ChoiceFilterQuery::findAttributesByTemplateId($template->getId(), ['fr_FR', 'en_US']));

        self::assertSame(
            [(int) $translated->getId() => ['Couleur', 5], (int) $englishOnly->getId() => ['Size', 6]],
            $rows,
        );
        self::assertSame(
            [(int) $translated->getId() => ['Colour', 5], (int) $englishOnly->getId() => ['Size', 6]],
            $this->rows(ChoiceFilterQuery::findAttributesByTemplateId($template->getId(), ['en_US', 'fr_FR'])),
        );
    }

    public function testEachFeatureOfTheTemplateComesOnceWithItsTitleAndPosition(): void
    {
        $template = $this->factory->template();
        $translated = $this->factory->feature(['title' => 'Material']);
        $translated->setLocale('fr_FR')->setTitle('Matière')->save($this->getPropelConnection());
        $englishOnly = $this->factory->feature(['title' => 'Weight']);

        foreach ([$translated, $englishOnly] as $index => $feature) {
            // The insert takes the next free position: the one under test is set afterwards.
            (new FeatureTemplate())
                ->setFeatureId($feature->getId())
                ->setTemplateId($template->getId())
                ->save($this->getPropelConnection());
            FeatureTemplateQuery::create()
                ->filterByFeatureId($feature->getId())
                ->filterByTemplateId($template->getId())
                ->update(['Position' => $index + 5], $this->getPropelConnection());
        }

        self::assertSame(
            [(int) $translated->getId() => ['Matière', 5], (int) $englishOnly->getId() => ['Weight', 6]],
            $this->rows(ChoiceFilterQuery::findFeaturesByTemplateId($template->getId(), ['fr_FR', 'en_US'])),
        );
    }

    public function testEachOtherFilterComesOnceWithItsTitle(): void
    {
        $other = new ChoiceFilterOther();
        $other->setType('strict_group_by');
        $other->setVisible(true);
        $other->setLocale('en_US')->setTitle('Strict');
        $other->setLocale('fr_FR')->setTitle('Strict FR');
        $other->save($this->getPropelConnection());

        $titlesById = [];

        foreach (ChoiceFilterOtherQuery::findOther(['fr_FR', 'en_US']) as $row) {
            self::assertArrayNotHasKey($row->getId(), $titlesById, 'each filter comes once');
            $titlesById[$row->getId()] = $row->getVirtualColumn('Title');
        }

        self::assertSame('Strict FR', $titlesById[$other->getId()] ?? null);
    }

    /**
     * @param iterable<ActiveRecordInterface> $result
     *
     * @return array<int, array{string|null, int}> title and position, by id
     */
    private function rows(iterable $result): array
    {
        $rows = [];

        foreach ($result as $row) {
            self::assertArrayNotHasKey((int) $row->getId(), $rows, 'each one comes once');
            $rows[(int) $row->getId()] = [$row->getVirtualColumn('Title'), (int) $row->getVirtualColumn('Position')];
        }

        ksort($rows);

        return $rows;
    }
}
