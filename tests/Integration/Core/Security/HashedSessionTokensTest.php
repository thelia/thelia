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

namespace Thelia\Tests\Integration\Core\Security;

use Thelia\Action\Administrator;
use Thelia\Core\Event\Administrator\AdministratorEvent;
use Thelia\Core\Security\Authentication\AdminTokenAuthenticator;
use Thelia\Core\Security\Authentication\CustomerTokenAuthenticator;
use Thelia\Core\Security\Token\TokenProvider;
use Thelia\Mailer\MailerFactory;
use Thelia\Model\Admin;
use Thelia\Model\AdminQuery;
use Thelia\Model\Customer;
use Thelia\Model\CustomerQuery;
use Thelia\Model\Map\AdminTableMap;
use Thelia\Model\Map\CustomerTableMap;
use Thelia\Test\IntegrationTestCase;
use Thelia\Tools\TokenProvider as RandomTokenProvider;

/**
 * A read of the `customer` and `admin` tables (a leaked backup, an SQL injection) must not
 * give a value that opens a session: the database keeps the fingerprint of the remember-me
 * token and of the password renewal token, the browser and the e-mail get the token itself.
 */
final class HashedSessionTokensTest extends IntegrationTestCase
{
    public function testTheRememberMeCookieOfACustomerOpensTheAccountAndTheDatabaseHoldsOnlyItsFingerprint(): void
    {
        $customer = $this->customer();
        $cookie = (new TokenProvider())->encodeKey($customer);
        $presented = (new TokenProvider())->decodeKey($cookie)['token'];

        $stored = $this->storedCustomerToken($customer);

        self::assertNotSame('', $presented);
        self::assertNotSame($presented, $stored);
        self::assertSame(hash('sha256', $presented), $stored);
        self::assertSame($customer->getId(), (new CustomerTokenAuthenticator($cookie))->getAuthentifiedUser()?->getId());
    }

    public function testACookieForgedFromTheCustomerRowOpensNothing(): void
    {
        $customer = $this->customer();
        (new TokenProvider())->encodeKey($customer);

        $forged = base64_encode(\sprintf("%s\0%s\0%s", $customer->getEmail(), $this->storedCustomerToken($customer), $customer->getSerial()));

        $this->expectException(\InvalidArgumentException::class);
        (new CustomerTokenAuthenticator($forged))->getAuthentifiedUser();
    }

    public function testTheRememberMeTokenIsLongAndRandomNotATimestamp(): void
    {
        $customer = $this->customer();

        $first = (new TokenProvider())->decodeKey((new TokenProvider())->encodeKey($customer))['token'];
        $second = (new TokenProvider())->decodeKey((new TokenProvider())->encodeKey($customer))['token'];

        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $first);
        self::assertNotSame($first, $second);
    }

    public function testTheRememberMeCookieOfAnAdministratorOpensTheAccountAndTheDatabaseHoldsOnlyItsFingerprint(): void
    {
        $admin = $this->createFixtureFactory()->admin();
        $cookie = (new TokenProvider())->encodeKey($admin);
        $presented = (new TokenProvider())->decodeKey($cookie)['token'];

        AdminTableMap::clearInstancePool();
        $stored = (string) AdminQuery::create()->findPk($admin->getId())?->getRememberMeToken();

        self::assertNotSame($presented, $stored);
        self::assertSame(hash('sha256', $presented), $stored);
        self::assertSame($admin->getId(), (new AdminTokenAuthenticator($cookie))->getAuthentifiedUser()?->getId());

        $forged = base64_encode(\sprintf("%s\0%s\0%s", $admin->getLogin(), $stored, $admin->getSerial()));
        $this->expectException(\InvalidArgumentException::class);
        (new AdminTokenAuthenticator($forged))->getAuthentifiedUser();
    }

    public function testTheRenewalLinkSentToAnAdministratorWorksAndTheDatabaseCannotRebuildIt(): void
    {
        $admin = $this->createFixtureFactory()->admin();
        $sentToken = $this->sendPasswordRenewal($admin);

        AdminTableMap::clearInstancePool();
        $stored = (string) AdminQuery::create()->findPk($admin->getId())?->getPasswordRenewToken();

        self::assertNotSame('', $sentToken);
        self::assertNotSame($sentToken, $stored);
        self::assertSame(hash('sha256', $sentToken), $stored);
        self::assertSame($admin->getId(), AdminQuery::create()->findOneByPasswordRenewToken($sentToken)?->getId());
        self::assertNull(AdminQuery::create()->findOneByPasswordRenewToken($stored), 'The value read in the database must not open the renewal form.');
        self::assertNull(AdminQuery::create()->findOneByPasswordRenewToken(''));
    }

    private function customer(): Customer
    {
        $factory = $this->createFixtureFactory();

        return $factory->customer($factory->customerTitle());
    }

    private function storedCustomerToken(Customer $customer): string
    {
        CustomerTableMap::clearInstancePool();

        return (string) CustomerQuery::create()->findPk($customer->getId())?->getRememberMeToken();
    }

    private function sendPasswordRenewal(Admin $admin): string
    {
        $sentToken = null;
        $mailer = $this->createMock(MailerFactory::class);
        $mailer->expects(self::once())
            ->method('sendEmailMessage')
            ->with('new_admin_password', self::anything(), self::anything(), self::callback(static function (array $parameters) use (&$sentToken): bool {
                $sentToken = $parameters['token'] ?? null;

                return \is_string($sentToken);
            }));

        $tokens = $this->createMock(RandomTokenProvider::class);
        $tokens->method('getToken')->willReturn(RandomTokenProvider::generateToken());

        (new Administrator($mailer, $tokens))->createPassword(new AdministratorEvent($admin));

        return (string) $sentToken;
    }
}
