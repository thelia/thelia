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

use Thelia\Model\Admin;
use Thelia\Model\AdminQuery;
use Thelia\Model\Map\AdminTableMap;
use Thelia\Test\FixtureFactory;
use Thelia\Test\IntegrationTestCase;
use Thelia\Tools\TokenProvider;

/**
 * The 3.4.3 update turns an empty password renewal token into no token and leaves the
 * tokens mailed alone.
 */
final class AdminEmptyPasswordRenewTokenUpdateTest extends IntegrationTestCase
{
    public function testAnEmptyTokenBecomesNoTokenAndAMailedOneStays(): void
    {
        $factory = new FixtureFactory($this->getPropelConnection());
        $upgraded = $this->administratorWithToken($factory, '');
        $mailedToken = TokenProvider::generateToken();
        $mailed = $this->administratorWithToken($factory, $mailedToken);

        $statement = $this->updateStatement();
        $this->getPropelConnection()->exec($statement);
        $this->getPropelConnection()->exec($statement);
        AdminTableMap::clearInstancePool();

        self::assertNull(AdminQuery::create()->findPk($upgraded->getId())?->getPasswordRenewToken());
        self::assertSame($mailedToken, AdminQuery::create()->findPk($mailed->getId())?->getPasswordRenewToken());
    }

    private function administratorWithToken(FixtureFactory $factory, string $token): Admin
    {
        $admin = $factory->admin();
        $admin->setPasswordRenewToken($token)->save($this->getPropelConnection());

        return $admin;
    }

    private function updateStatement(): string
    {
        $script = (string) file_get_contents(THELIA_SETUP_DIRECTORY.'update'.\DIRECTORY_SEPARATOR.'sql'.\DIRECTORY_SEPARATOR.'3.4.3.sql');

        $statements = [];

        foreach (explode(";\n", $script) as $chunk) {
            $sql = trim(preg_replace('/^\s*--.*$/m', '', $chunk) ?? '');

            if (preg_match('/^UPDATE\s+`admin`\s+SET\s+`password_renew_token`/i', $sql)) {
                $statements[] = $sql;
            }
        }

        self::assertCount(1, $statements, 'The 3.4.3 script does not clear the empty password renewal tokens.');

        return $statements[0];
    }
}
