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

use Symfony\Component\Filesystem\Filesystem;
use Thelia\Domain\DataTransfer\Export\JsonFileAbstractExport;
use Thelia\Domain\DataTransfer\Export\Type\ContentExport;
use Thelia\Domain\DataTransfer\Export\Type\CustomerExport;
use Thelia\Model\ContentFolder;
use Thelia\Model\Lang;
use Thelia\Test\IntegrationTestCase;
use Thelia\Tests\Support\Database\KeepsOnlyFullGroupBy;

/**
 * The exports on a session keeping ONLY_FULL_GROUP_BY: one line per content and per
 * customer, whatever is joined to them.
 */
final class ExportStrictGroupByTest extends IntegrationTestCase
{
    use KeepsOnlyFullGroupBy;

    protected function setUp(): void
    {
        parent::setUp();

        // getDataJsonCache() writes its row cache there without creating it.
        (new Filesystem())->mkdir(THELIA_CACHE_DIR.'export');
        $this->keepOnlyFullGroupBy();
    }

    public function testAContentOfSeveralFoldersIsExportedOnceWithTheOneOfTheLowestId(): void
    {
        $factory = $this->createFixtureFactory();
        $first = $factory->folder();
        $content = $factory->content($factory->folder());
        (new ContentFolder())
            ->setContentId($content->getId())
            ->setFolderId($first->getId())
            ->setDefaultFolder(0)
            ->setPosition(1)
            ->save($this->getPropelConnection());

        $rows = $this->rows(new ContentExport(), 'content_id', $content->getId());

        self::assertCount(1, $rows);
        self::assertSame((int) $first->getId(), (int) $rows[0]['content_folder_folder_id']);
        self::assertSame(0, (int) $rows[0]['content_folder_default_folder']);
    }

    public function testACustomerWithTwoDefaultAddressesIsExportedOnceWithTheFirst(): void
    {
        $factory = $this->createFixtureFactory();
        $customer = $factory->customer($factory->customerTitle());

        foreach (['Zurich', 'Amiens'] as $city) {
            $factory->address($customer, overrides: ['city' => $city])->setIsDefault(1)->save($this->getPropelConnection());
        }

        $rows = $this->rows(new CustomerExport(), 'customer_ref', $customer->getRef());

        self::assertSame(['Zurich'], array_column($rows, 'address_city'));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function rows(JsonFileAbstractExport $export, string $column, int|string|null $value): array
    {
        $export->setLang(Lang::getDefaultLanguage());
        $rows = [];

        foreach ($export as $row) {
            if ((string) ($row[$column] ?? '') === (string) $value) {
                $rows[] = $row;
            }
        }

        return $rows;
    }
}
