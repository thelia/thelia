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
use Thelia\Core\Security\Authentication\AdminTokenAuthenticator;
use Thelia\Core\Security\Authentication\CustomerTokenAuthenticator;
use Thelia\Model\AdminQuery;
use Thelia\Model\CustomerQuery;
use Thelia\Model\Map\AdminTableMap;
use Thelia\Model\Map\CustomerTableMap;
use Thelia\Test\IntegrationTestCase;

/**
 * Before 3.5.0 the remember-me tokens and the password renewal token of an administrator
 * were stored as sent. 3.5.0.sql replaces them by their fingerprint: the cookies of the
 * customers and the renewal links already sent keep working, and nothing in the database
 * opens a session any more. The remember-me tokens of the administrators, a uniqid() short
 * enough to be found again from a fingerprint, are dropped: they sign in once more. The
 * script can be replayed without hashing a fingerprint a second time.
 */
final class SessionTokenFingerprintMigrationTest extends IntegrationTestCase
{
    private const LEGACY_REMEMBER_ME_TOKEN = '674ef0a1c2b3d4.56789012';

    private const LEGACY_RENEW_TOKEN = '0f1e2d3c4b5a69788796a5b4c3d2e1f0';

    public function testACustomerCookieSentBeforeTheUpdateStillOpensTheAccountAnAdministratorOneNoLonger(): void
    {
        $factory = $this->createFixtureFactory();
        $customer = $factory->customer($factory->customerTitle());
        $customer->setRememberMeToken(self::LEGACY_REMEMBER_ME_TOKEN)->save($this->getPropelConnection());
        $admin = $factory->admin();
        $admin->setRememberMeToken(self::LEGACY_REMEMBER_ME_TOKEN)->setPasswordRenewToken(self::LEGACY_RENEW_TOKEN)->save($this->getPropelConnection());

        $this->runTokenStatementsOf350();
        $this->runTokenStatementsOf350();

        CustomerTableMap::clearInstancePool();
        AdminTableMap::clearInstancePool();
        $fingerprint = hash('sha256', self::LEGACY_REMEMBER_ME_TOKEN);

        self::assertSame($fingerprint, CustomerQuery::create()->findPk($customer->getId())?->getRememberMeToken());
        self::assertNull(AdminQuery::create()->findPk($admin->getId())?->getRememberMeToken());
        self::assertSame(hash('sha256', self::LEGACY_RENEW_TOKEN), AdminQuery::create()->findPk($admin->getId())?->getPasswordRenewToken());

        $customerCookie = base64_encode(\sprintf("%s\0%s\0%s", $customer->getEmail(), self::LEGACY_REMEMBER_ME_TOKEN, $customer->getSerial()));
        $adminCookie = base64_encode(\sprintf("%s\0%s\0%s", $admin->getLogin(), self::LEGACY_REMEMBER_ME_TOKEN, $admin->getSerial()));

        self::assertSame($customer->getId(), (new CustomerTokenAuthenticator($customerCookie))->getAuthentifiedUser()?->getId());
        self::assertSame($admin->getId(), AdminQuery::create()->findOneByPasswordRenewToken(self::LEGACY_RENEW_TOKEN)?->getId());

        $this->expectException(\InvalidArgumentException::class);
        (new AdminTokenAuthenticator($adminCookie))->getAuthentifiedUser();
    }

    public function testTheHistoryOfTheCustomerAccountsNoLongerHoldsATokenInClear(): void
    {
        $factory = $this->createFixtureFactory();
        $customer = $factory->customer($factory->customerTitle());
        $connection = $this->getPropelConnection();
        $connection->exec(\sprintf(
            "UPDATE `customer_version` SET `remember_me_token` = '%s' WHERE `id` = %d",
            self::LEGACY_REMEMBER_ME_TOKEN,
            $customer->getId(),
        ));

        $this->runTokenStatementsOf350();

        $stored = $connection->query(\sprintf('SELECT DISTINCT `remember_me_token` FROM `customer_version` WHERE `id` = %d', $customer->getId()))->fetchAll(\PDO::FETCH_COLUMN);

        self::assertNotContains(self::LEGACY_REMEMBER_ME_TOKEN, $stored);
        self::assertContains(hash('sha256', self::LEGACY_REMEMBER_ME_TOKEN), $stored);
    }

    private function runTokenStatementsOf350(): void
    {
        $sql = (string) file_get_contents(THELIA_SETUP_DIRECTORY.'update'.\DIRECTORY_SEPARATOR.'sql'.\DIRECTORY_SEPARATOR.'3.5.0.sql');
        $start = strpos($sql, '-- Session tokens stored as their fingerprint');
        self::assertNotFalse($start, '3.5.0.sql does not hold the session token block.');

        $firstStatement = strpos($sql, "\nUPDATE", $start);
        self::assertNotFalse($firstStatement);
        $nextSection = strpos($sql, "\n-- ---", $firstStatement);
        $end = false === $nextSection ? strpos($sql, 'SET FOREIGN_KEY_CHECKS = 1;', $firstStatement) : $nextSection;
        self::assertNotFalse($end);

        $connection = Propel::getWriteConnection(CustomerTableMap::DATABASE_NAME);
        $run = 0;

        foreach (explode(';', substr($sql, $start, $end - $start)) as $chunk) {
            $statement = trim(preg_replace('/^\s*--.*$/m', '', $chunk) ?? '');

            if ('' !== $statement) {
                $connection->exec($statement);
                ++$run;
            }
        }

        self::assertSame(4, $run);
    }
}
