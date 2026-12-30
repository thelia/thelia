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

namespace Thelia\Tests\Api\Admin;

use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Newsletter;
use Thelia\Model\NewsletterQuery;
use Thelia\Test\ApiTestCase;

/**
 * The newsletter switch only controls what visitors are offered: the back office keeps
 * recording subscribers through the admin API.
 */
final class NewsLetterApiTest extends ApiTestCase
{
    private const array ALL_ACCESSES = [AccessManager::VIEW, AccessManager::CREATE, AccessManager::UPDATE, AccessManager::DELETE];

    protected function tearDown(): void
    {
        ConfigQuery::resetCache();

        parent::tearDown();
    }

    public function testAnAdministratorStillCreatesASubscriberWhenTheNewsletterIsOff(): void
    {
        $token = $this->authenticateAsAdmin();
        ConfigQuery::write('newsletter_enabled', '0');

        $response = $this->jsonRequest('POST', '/api/admin/news_letters', [
            'email' => 'api-off+nltest@example.com',
            'firstname' => 'Api',
            'lastname' => 'Off',
            'locale' => 'en_US',
            'unsubscribed' => false,
        ], $token);

        self::assertJsonResponseSuccessful($response);
        $subscriber = NewsletterQuery::create()->findOneByEmail('api-off+nltest@example.com');
        self::assertNotNull($subscriber);
        self::assertSame(0, (int) $subscriber->getUnsubscribed());
    }

    /**
     * The right of the screen, not the one on the customers: a sales representative who reads the
     * customers of their portfolio does not reach every subscriber of the shop through the API.
     */
    public function testTheRightOnTheCustomersOpensNoSubscriber(): void
    {
        $subscriber = $this->subscriber();
        $token = $this->authenticateAsAdmin($this->createFixtureFactory()->restrictedAdmin([AdminResources::CUSTOMER => self::ALL_ACCESSES]));

        self::assertSame(200, $this->jsonRequest('GET', '/api/admin/customers', token: $token)->getStatusCode());

        foreach ($this->requestsOn($subscriber) as [$method, $url, $payload, $format]) {
            self::assertSame(403, $this->jsonRequest($method, $url, $payload, $token, $format)->getStatusCode(), $method.' '.$url);
        }

        self::assertSame(1, NewsletterQuery::create()->filterById($subscriber->getId())->filterByFirstname('Subscriber')->count());
    }

    public function testTheRightOnTheNewsletterOpensTheSubscribers(): void
    {
        $subscriber = $this->subscriber();
        $token = $this->authenticateAsAdmin($this->createFixtureFactory()->restrictedAdmin(['admin.newsletter' => self::ALL_ACCESSES]));

        foreach ($this->requestsOn($subscriber) as [$method, $url, $payload, $format]) {
            self::assertTrue($this->jsonRequest($method, $url, $payload, $token, $format)->isSuccessful(), $method.' '.$url);
        }
    }

    private function subscriber(): Newsletter
    {
        $subscriber = (new Newsletter())->setEmail('subscriber+nltest@example.com')->setFirstname('Subscriber')->setLocale('en_US');
        $subscriber->save($this->getPropelConnection());

        return $subscriber;
    }

    /**
     * @return list<array{string, string, array<string, mixed>, string}>
     */
    private function requestsOn(Newsletter $subscriber): array
    {
        $item = '/api/admin/news_letters/'.$subscriber->getId();

        return [
            ['GET', '/api/admin/news_letters', [], 'jsonld'],
            ['GET', $item, [], 'jsonld'],
            ['POST', '/api/admin/news_letters', ['email' => 'other+nltest@example.com', 'locale' => 'en_US', 'unsubscribed' => false], 'jsonld'],
            ['PATCH', $item, ['firstname' => 'Changed'], 'merge-patch+json'],
            ['DELETE', $item, [], 'jsonld'],
        ];
    }
}
