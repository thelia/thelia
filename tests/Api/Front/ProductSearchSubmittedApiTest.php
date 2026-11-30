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

namespace Thelia\Tests\Api\Front;

use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Thelia\Domain\Search\Log\SearchLogQueue;
use Thelia\Domain\Search\Log\SearchLogSettings;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Lang;
use Thelia\Model\LangQuery;
use Thelia\Model\SearchLogQuery;
use Thelia\Test\ApiTestCase;

final class ProductSearchSubmittedApiTest extends ApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        SearchLogQuery::create()->deleteAll();
        ConfigQuery::write(SearchLogSettings::ENABLED, '1');
        ConfigQuery::write(SearchLogSettings::SAMPLE_RATE, '100');
        $limiter = static::getContainer()->get('limiter.search_log_per_client');
        \assert($limiter instanceof RateLimiterFactoryInterface);
        $queue = static::getContainer()->get(SearchLogQueue::class);
        \assert($queue instanceof SearchLogQueue);
        $limiter->create($queue->limiterKey('127.0.0.1'))->reset();

        $factory = $this->createFixtureFactory();
        $category = $factory->category();
        $taxRule = $factory->taxRule();
        $currency = $factory->currency();
        $factory->product($category, $taxRule, $currency, ['title' => 'Zephyrlamp Bureau', 'locale' => 'fr_FR']);
        $factory->product($category, $taxRule, $currency, ['title' => 'Zephyrlamp Sol', 'locale' => 'fr_FR']);
    }

    protected function tearDown(): void
    {
        ConfigQuery::resetCache();
        parent::tearDown();
    }

    public function testASubmittedSearchIsLoggedOnceWithTheProductsFound(): void
    {
        $this->read('/api/front/products?title=ZEPHYRLAMP&locale=fr_FR&searchSubmitted=1&itemsPerPage=1');

        $entries = SearchLogQuery::create()->find();

        self::assertCount(1, $entries);
        self::assertSame('zephyrlamp', $entries[0]?->getTerm());
        self::assertSame(2, $entries[0]?->getResultCount());
        self::assertSame(LangQuery::create()->findOneByLocale('fr_FR')?->getId(), $entries[0]?->getLangId());
    }

    public function testASearchWithoutResultsIsLoggedWithNone(): void
    {
        $this->read('/api/front/products?title=unfindablexyz&locale=fr_FR&searchSubmitted=1');

        $entries = SearchLogQuery::create()->find();

        self::assertCount(1, $entries);
        self::assertSame(0, $entries[0]?->getResultCount());
    }

    public function testASearchWithoutLocaleIsLoggedInTheShopLanguage(): void
    {
        $this->read('/api/front/products?title=zephyrlamp&searchSubmitted=1');

        self::assertSame(
            Lang::getDefaultLanguage()->getId(),
            SearchLogQuery::create()->findOne()?->getLangId(),
        );
    }

    public function testAFilteredListingThatIsNotASubmittedSearchIsNotLogged(): void
    {
        $this->read('/api/front/products?title=zephyrlamp&locale=fr_FR');
        $this->read('/api/front/products?title=zephyrlamp&locale=fr_FR&searchSubmitted=0');
        $this->read('/api/front/products?title=zephyrlamp&locale=fr_FR&searchSubmitted[]=1');
        $this->read('/api/front/products?title[]=zephyrlamp&locale=fr_FR&searchSubmitted=1');

        self::assertSame(0, SearchLogQuery::create()->count());
    }

    public function testOnlyAReadOfTheProductsIsLogged(): void
    {
        $this->read('/api/front/categories?searchSubmitted=1&title=zephyrlamp');
        self::assertTrue($this->jsonRequest('HEAD', '/api/front/products?title=zephyrlamp&locale=fr_FR&searchSubmitted=1')->isSuccessful());

        self::assertSame(0, SearchLogQuery::create()->count());
    }

    public function testARefusedReadIsNotLogged(): void
    {
        self::assertFalse($this->jsonRequest('GET', '/api/front/products?title=zephyrlamp&locale=fr_FR&searchSubmitted=1&page=0')->isSuccessful());

        self::assertSame(0, SearchLogQuery::create()->count());
    }

    public function testTheFollowingPagesOfASearchAreNotLogged(): void
    {
        $this->read('/api/front/products?title=zephyrlamp&locale=fr_FR&searchSubmitted=1&page=2&itemsPerPage=1');

        self::assertSame(0, SearchLogQuery::create()->count());
    }

    public function testOnlyAnAbsentPageOrThePageOneIsLogged(): void
    {
        foreach (['-1', 'abc', '1.5', '01'] as $page) {
            $this->jsonRequest('GET', '/api/front/products?title=zephyrlamp&locale=fr_FR&searchSubmitted=1&page='.$page);
        }

        self::assertSame(0, SearchLogQuery::create()->count());

        $this->read('/api/front/products?title=zephyrlamp&locale=fr_FR&searchSubmitted=1&page=1');

        self::assertSame(1, SearchLogQuery::create()->count());
    }

    public function testASubmittedSearchWithoutTermIsNotLogged(): void
    {
        $this->read('/api/front/products?searchSubmitted=1');
        $this->read('/api/front/products?title=%20%20&searchSubmitted=1');

        self::assertSame(0, SearchLogQuery::create()->count());
    }

    public function testNothingIsLoggedWhenTheLogIsDisabled(): void
    {
        ConfigQuery::write(SearchLogSettings::ENABLED, '0');

        $this->read('/api/front/products?title=zephyrlamp&locale=fr_FR&searchSubmitted=1');

        self::assertSame(0, SearchLogQuery::create()->count());
    }

    public function testTheParameterIsDocumented(): void
    {
        $this->client->request('GET', '/api/docs.jsonopenapi', server: ['HTTP_ACCEPT' => 'application/vnd.openapi+json']);
        $document = json_decode((string) $this->client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        $names = array_column($document['paths']['/api/front/products']['get']['parameters'] ?? [], 'name');

        self::assertContains('searchSubmitted', $names);
        self::assertContains('title', $names);
    }

    private function read(string $uri): void
    {
        self::assertJsonResponseSuccessful($this->jsonRequest('GET', $uri));
    }
}
