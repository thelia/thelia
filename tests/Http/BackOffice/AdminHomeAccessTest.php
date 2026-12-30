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

use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Core\Template\TemplateHelperInterface;
use Thelia\Test\WebIntegrationTestCase;

/**
 * The page a sign-in lands on is not one every profile may see: the others are sent to a
 * screen of their own instead of a refusal that offers neither menu nor sign-out.
 */
final class AdminHomeAccessTest extends WebIntegrationTestCase
{
    private const PASSWORD = 'correct horse battery';

    protected function setUp(): void
    {
        parent::setUp();

        $theme = $this->getService(TemplateHelperInterface::class)->getActiveAdminTemplate();

        if (!file_exists($theme->getAbsolutePath().\DIRECTORY_SEPARATOR.'access-denied.html.twig')) {
            self::markTestSkipped('The installed back-office theme has no page of refusal.');
        }
    }

    public function testAProfileWithoutTheHomeRightIsSentToItsFirstScreen(): void
    {
        $this->signInAs([AdminResources::ORDER => [AccessManager::VIEW]]);

        foreach (['/admin', '/admin/home'] as $path) {
            $this->request('GET', $path);

            self::assertResponseRedirects('/admin/orders');
        }
    }

    public function testAProfileWithoutAnyScreenKeepsTheMenuAndTheSignOut(): void
    {
        $this->signInAs([]);

        $crawler = $this->request('GET', '/admin');

        self::assertResponseStatusCodeSame(403);
        self::assertGreaterThan(0, $crawler->filter('a[href$="/admin/logout"]')->count());
    }

    public function testAProfileWithTheHomeRightSeesTheDashboard(): void
    {
        $this->signInAs([AdminResources::HOME => [AccessManager::VIEW]]);

        $this->request('GET', '/admin');

        self::assertResponseIsSuccessful();
    }

    /**
     * @param array<string, list<string>> $grants
     */
    private function signInAs(array $grants): void
    {
        $admin = $this->createFixtureFactory()->restrictedAdmin($grants, ['password' => self::PASSWORD]);
        $login = $this->request('GET', '/admin/login');
        $this->request('POST', '/admin/checklogin', [
            'thelia_admin_login' => [
                'username' => $admin->getLogin(),
                'password' => self::PASSWORD,
                'success_url' => '/admin',
                '_token' => (string) $login->filter('input[name="thelia_admin_login[_token]"]')->attr('value'),
            ],
        ]);
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private function request(string $method, string $uri, array $parameters = []): Crawler
    {
        $requestStack = $this->getService(RequestStack::class);

        while (($request = $requestStack->getCurrentRequest()) instanceof Request && !$request->hasSession()) {
            $requestStack->pop();
        }

        return $this->client->request($method, $uri, $parameters);
    }
}
