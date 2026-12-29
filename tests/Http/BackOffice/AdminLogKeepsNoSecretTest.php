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
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Thelia\Model\AdminLogQuery;
use Thelia\Model\AdminQuery;
use Thelia\Model\ConfigQuery;
use Thelia\Test\WebIntegrationTestCase;
use Thelia\Tests\Support\BackOffice\AdminSessionInjector;

/**
 * What the back office writes in the administration log never holds the password typed in the form.
 */
final class AdminLogKeepsNoSecretTest extends WebIntegrationTestCase
{
    private const string PASSWORD = 'Zz9-never-in-the-log';

    private ?AdminSessionInjector $injector = null;

    protected function tearDown(): void
    {
        $this->injector?->clear();

        parent::tearDown();
    }

    public function testThePasswordOfANewAdministratorIsNotLogged(): void
    {
        if ('default-twig' !== ConfigQuery::read('active-admin-template')) {
            self::markTestSkipped('The Twig back-office is not the active admin template of the test shop.');
        }

        $administrator = $this->createFixtureFactory()->admin();
        $administrator->eraseCredentials();
        $this->injector = new AdminSessionInjector();
        $this->injector->setAdmin($administrator);
        $this->getService(EventDispatcherInterface::class)->addSubscriber($this->injector);

        $list = $this->request('GET', '/admin/configuration/administrators');
        $login = uniqid('log');
        $fields = ['thelia_administrator_create' => [
            'login' => $login,
            'firstname' => 'Jane',
            'lastname' => 'Doe',
            'email' => $login.'@example.com',
            'password' => self::PASSWORD,
            'profile' => '',
            'locale' => 'en_US',
            '_token' => (string) $list->filter('input[name="thelia_administrator_create[_token]"]')->attr('value'),
        ]];

        $this->request('POST', '/admin/configuration/administrators/add', $fields);

        self::assertNotNull(AdminQuery::create()->findOneByLogin($login), 'The administrator is created.');
        $logged = (string) AdminLogQuery::create()->orderById('desc')->findOne()?->getRequest();
        self::assertStringContainsString($login, $logged, 'The rest of the form is logged.');
        self::assertStringNotContainsString(self::PASSWORD, $logged);
    }

    /**
     * @param array<string, mixed> $fields
     */
    private function request(string $method, string $uri, array $fields = []): Crawler
    {
        $requestStack = $this->getService(RequestStack::class);

        while (null !== ($request = $requestStack->getCurrentRequest()) && !$request->hasSession()) {
            $requestStack->pop();
        }

        // The body as a browser sends it: the log reads it from there, not from the fields.
        return $this->client->request($method, $uri, $fields, [], ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'], http_build_query($fields));
    }
}
