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

namespace Thelia\Tests\Http\BackOffice;

use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Thelia\Core\Security\Token\TokenFingerprint;
use Thelia\Model\Admin;
use Thelia\Model\AdminQuery;
use Thelia\Model\ConfigQuery;
use Thelia\Test\FixtureFactory;
use Thelia\Test\RowsKeptInMemory;
use Thelia\Test\WebIntegrationTestCase;
use Thelia\Tests\Support\Http\SeveralBrowsers;

/**
 * A new password for an administrator locks out whoever signed in with the old one: the
 * sessions open in other browsers end at their next request. The browser that makes the
 * change stays signed in.
 */
final class PasswordChangeEndsSessionsTest extends WebIntegrationTestCase
{
    use SeveralBrowsers;

    private const OLD_PASSWORD = 'the old password';
    private const NEW_PASSWORD = 'the new password';
    private const ADMINISTRATORS = '/admin/configuration/administrators';

    private Admin $admin;

    protected function setUp(): void
    {
        parent::setUp();

        if (ConfigQuery::read('active-admin-template') !== 'default-twig') {
            self::markTestSkipped('The Twig back-office is not the active admin template of the test shop.');
        }

        $this->admin = (new FixtureFactory($this->getPropelConnection()))->admin(['password' => self::OLD_PASSWORD]);
    }

    public function testTheOtherBrowserIsSignedOutAndTheOneThatChangesThePasswordIsNot(): void
    {
        $owner = $this->signedInBrowser();
        $other = $this->signedInBrowser();

        $this->changePasswordOnTheAdministratorsPage($owner, $this->admin);

        self::assertFalse($this->isSignedIn($other), 'The session opened with the former password ends.');
        self::assertTrue($this->isSignedIn($owner));
        self::assertTrue($this->isSignedIn($owner), 'And still is on the page after.');
    }

    public function testAnAdministratorWhosePasswordAColleagueChangesIsSignedOut(): void
    {
        $colleague = $this->signedInBrowser();
        $target = (new FixtureFactory($this->getPropelConnection()))->admin(['password' => self::OLD_PASSWORD]);
        $other = $this->signedInBrowser($target);

        $this->changePasswordOnTheAdministratorsPage($colleague, $target);

        self::assertFalse($this->isSignedIn($other));
        self::assertTrue($this->isSignedIn($colleague));
    }

    public function testTheResetLinkMailedBeforeTheChangeOpensNothing(): void
    {
        $colleague = $this->signedInBrowser();
        $target = (new FixtureFactory($this->getPropelConnection()))->admin(['password' => self::OLD_PASSWORD]);
        $token = bin2hex(random_bytes(16));
        $target->setPasswordRenewToken(TokenFingerprint::of($token))->save();
        self::assertTrue($this->theLinkOpensTheForm($token), 'Control: the link works while the password is the same.');

        $this->changePasswordOnTheAdministratorsPage($colleague, $target);

        self::assertFalse($this->theLinkOpensTheForm($token));
    }

    public function testAChangeWithoutPasswordKeepsTheSessions(): void
    {
        $browser = $this->signedInBrowser();
        $this->reload($this->admin)->setFirstname('Renamed')->save();

        self::assertTrue($this->isSignedIn($browser));
    }

    private function signedInBrowser(?Admin $admin = null): KernelBrowser
    {
        $browser = $this->newBrowser();
        $this->sendForm($browser, '/admin/login', 'thelia_admin_login', [
            'username' => (string) ($admin ?? $this->admin)->getLogin(),
            'password' => self::OLD_PASSWORD,
        ]);
        self::assertTrue($this->isSignedIn($browser), 'The administrator signs in.');

        return $browser;
    }

    private function theLinkOpensTheForm(string $token): bool
    {
        return $this->ask($this->newBrowser(), 'GET', '/admin/password-create/'.$token)->filter('input[type="password"]')->count() > 0;
    }

    private function changePasswordOnTheAdministratorsPage(KernelBrowser $browser, Admin $target): void
    {
        $this->sendForm($browser, self::ADMINISTRATORS, 'thelia_administrator_update_'.$target->getId(), ['password' => self::NEW_PASSWORD]);

        self::assertTrue($this->reload($target)->checkPassword(self::NEW_PASSWORD), 'The password is changed.');
    }

    private function isSignedIn(KernelBrowser $browser): bool
    {
        $this->ask($browser, 'GET', self::ADMINISTRATORS);

        return 200 === $browser->getResponse()->getStatusCode();
    }

    private function reload(Admin $admin): Admin
    {
        RowsKeptInMemory::forget();

        return AdminQuery::create()->findPk($admin->getId());
    }
}
