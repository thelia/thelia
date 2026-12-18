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

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Thelia\Core\Template\ParserContext;
use Thelia\Model\AdminLogQuery;
use Thelia\Test\WebIntegrationTestCase;

/**
 * A failed sign-in hands the back-office theme the same message whether the name is
 * unknown or the password is wrong: a theme that prints it must not tell which names
 * belong to an administrator. The cause is written to the log only.
 */
final class AdminLoginFailureMessageTest extends WebIntegrationTestCase
{
    private const PASSWORD = 'correct horse battery';

    private const GENERIC_MESSAGE = 'Login failed. Please check your username and password.';

    public function testAnUnknownNameGetsTheMessageOfAWrongPassword(): void
    {
        $admin = $this->createFixtureFactory()->admin(['password' => self::PASSWORD]);

        $wrongPassword = $this->failToSignIn((string) $admin->getLogin(), 'not the password');
        $unknownName = $this->failToSignIn('nobody-'.bin2hex(random_bytes(4)), self::PASSWORD);

        self::assertSame(self::GENERIC_MESSAGE, $wrongPassword);
        self::assertSame($wrongPassword, $unknownName);
    }

    public function testAnUnknownNameIsWrittenToTheLogAsAFailedSignIn(): void
    {
        $name = 'nobody-'.bin2hex(random_bytes(4));

        $this->failToSignIn($name, self::PASSWORD);

        self::assertSame(1, AdminLogQuery::create()
            ->filterByAction('LOGIN')
            ->filterByMessage(\sprintf("Authentication failure for username '%s'", $name))
            ->count());
    }

    /**
     * @return string the message the controller handed to the template
     */
    private function failToSignIn(string $username, string $password): string
    {
        $crawler = $this->request('GET', '/admin/login');
        $token = $crawler->filter('input[name="thelia_admin_login[_token]"]');

        if (0 === $token->count()) {
            self::markTestSkipped('The installed back-office theme has no login form of the core.');
        }

        $this->request('POST', '/admin/checklogin', [
            'thelia_admin_login' => [
                'username' => $username,
                'password' => $password,
                'success_url' => '/admin/configuration',
                '_token' => (string) $token->attr('value'),
            ],
        ]);

        self::assertSame(200, $this->client->getResponse()->getStatusCode(), 'The login form is shown again.');

        return (string) $this->getService(ParserContext::class)->get('general_error');
    }

    private function request(string $method, string $uri, array $parameters = []): \Symfony\Component\DomCrawler\Crawler
    {
        $requestStack = $this->getService(RequestStack::class);

        while (($request = $requestStack->getCurrentRequest()) instanceof Request && !$request->hasSession()) {
            $requestStack->pop();
        }

        return $this->client->request($method, $uri, $parameters);
    }
}
