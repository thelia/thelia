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

namespace Thelia\Tests\Integration\Install;

use Propel\Runtime\Propel;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Model\Map\ResourceTableMap;
use Thelia\Model\ResourceQuery;
use Thelia\Test\IntegrationTestCase;

/**
 * A screen that asks for a resource missing from the `resource` table answers 403 to every
 * profile: no administrator can grant a right that does not exist.
 */
final class AdminResourceCatalogTest extends IntegrationTestCase
{
    /** Declared for modules, asked for by no screen of the core. */
    private const NEVER_ASKED = ['SUPERADMINISTRATOR', 'API', 'UPDATE'];

    public function testEveryResourceTheCoreNamesCanBeGranted(): void
    {
        $codes = array_values(array_diff_key(
            (new \ReflectionClass(AdminResources::class))->getConstants(\ReflectionClassConstant::IS_PUBLIC),
            array_flip(self::NEVER_ASKED),
        ));

        // The newsletter screen of the back office names its resource itself.
        $codes[] = 'admin.newsletter';

        self::assertSame([], array_values(array_diff($codes, ResourceQuery::create()->select('Code')->find()->getData())));
    }

    public function testTheUpdateAddsTheNewsletterAndStateResources(): void
    {
        $connection = Propel::getWriteConnection(ResourceTableMap::DATABASE_NAME);
        $connection->exec("DELETE FROM `resource` WHERE `code` IN ('admin.newsletter', 'admin.configuration.state')");

        $script = (string) file_get_contents(THELIA_SETUP_DIRECTORY.'update'.\DIRECTORY_SEPARATOR.'sql'.\DIRECTORY_SEPARATOR.'3.5.0.sql');
        $start = strpos($script, '-- Rights on the newsletter and states screens');
        self::assertIsInt($start);
        $end = strpos($script, 'SET FOREIGN_KEY_CHECKS = 1', $start);
        self::assertIsInt($end);

        foreach ([1, 2] as $run) {
            foreach (explode(";\n", substr($script, $start, $end - $start)) as $chunk) {
                $sql = trim(preg_replace('/^\s*--.*$/m', '', $chunk) ?? '');

                if ('' !== $sql) {
                    $connection->exec($sql);
                }
            }
        }

        self::assertSame(
            '16',
            (string) $connection->query("SELECT COUNT(*) FROM `resource_i18n` INNER JOIN `resource` ON `resource`.`id` = `resource_i18n`.`id` WHERE `resource`.`code` IN ('admin.newsletter', 'admin.configuration.state')")->fetchColumn(),
        );
    }
}
