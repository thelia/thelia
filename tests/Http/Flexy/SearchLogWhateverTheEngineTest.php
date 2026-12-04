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

namespace Thelia\Tests\Http\Flexy;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Thelia\Domain\Search\Contract\SearchScope;
use Thelia\Domain\Search\Document\SearchDocument;
use Thelia\Domain\Search\Log\SearchLogQueue;
use Thelia\Domain\Search\Log\SearchLogSettings;
use Thelia\Domain\Search\Provider\ProductDocumentProvider;
use Thelia\Domain\Search\SearchEngineRegistry;
use Thelia\Model\ConfigQuery;
use Thelia\Model\SearchLog;
use Thelia\Model\SearchLogQuery;
use Thelia\Test\WebIntegrationTestCase;
use Thelia\Tests\Support\Search\InMemorySearchEngine;

/**
 * The search log is filled by the search the shopper submits, not by the engine that answers it:
 * an indexing engine registered behind the core search service and the database it falls back
 * on both leave their row.
 */
final class SearchLogWhateverTheEngineTest extends WebIntegrationTestCase
{
    private const string WORD = 'quixotrelvane';

    private InMemorySearchEngine $engine;

    protected function setUp(): void
    {
        parent::setUp();

        $this->engine = new InMemorySearchEngine();
        static::getContainer()->set(SearchEngineRegistry::class, new SearchEngineRegistry([$this->engine]));

        SearchLogQuery::create()->deleteAll();
        ConfigQuery::write(SearchLogSettings::ENABLED, '1');
        ConfigQuery::write(SearchLogSettings::SAMPLE_RATE, '100');
        $queue = $this->getService(SearchLogQueue::class);
        \assert($queue instanceof SearchLogQueue);
        $this->limiter('limiter.search_log_per_client')->create($queue->limiterKey('127.0.0.1'))->reset();
        $this->limiter('limiter.flexy_product_search')->create('127.0.0.1')->reset();
    }

    protected function tearDown(): void
    {
        ConfigQuery::resetCache();
        parent::tearDown();
    }

    public function testASearchAnsweredByTheIndexingEngineIsLogged(): void
    {
        $product = $this->product('Brass reading lamp');
        $this->engine->index([new SearchDocument(ProductDocumentProvider::FAMILY, $product, null, SearchScope::Shop, true, ['keywords' => self::WORD])]);

        $this->search(self::WORD);

        self::assertNotNull($this->engine->lastQuery, 'The indexing engine must have answered the search.');
        $entry = $this->onlyEntry();
        self::assertSame(self::WORD, $entry->getTerm());
        self::assertSame(1, $entry->getResultCount(), 'Only the engine knows the word: the database alone finds nothing.');
    }

    public function testASearchAnsweredByTheDatabaseFallbackIsLogged(): void
    {
        $this->engine->available = false;
        $this->product('Quixotrelvane desk');

        $this->search(self::WORD);

        self::assertNull($this->engine->lastQuery, 'An unavailable engine is never asked: the database answers.');
        $entry = $this->onlyEntry();
        self::assertSame(self::WORD, $entry->getTerm());
        self::assertSame(1, $entry->getResultCount());
    }

    private function product(string $title): int
    {
        $fixtures = $this->createFixtureFactory();

        return $fixtures->product($fixtures->category(), $fixtures->taxRule(), $fixtures->currency(), ['title' => $title])->getId();
    }

    private function onlyEntry(): SearchLog
    {
        $entries = SearchLogQuery::create()->find();

        self::assertCount(1, $entries);
        $entry = $entries[0];
        self::assertInstanceOf(SearchLog::class, $entry);

        return $entry;
    }

    private function search(string $term): void
    {
        $requestStack = $this->getService(RequestStack::class);
        \assert($requestStack instanceof RequestStack);

        while (($request = $requestStack->getCurrentRequest()) instanceof Request && !$request->hasSession()) {
            $requestStack->pop();
        }

        $this->assertPageRenders('/search?query='.rawurlencode($term));
    }

    private function limiter(string $id): RateLimiterFactoryInterface
    {
        $limiter = $this->getService($id);
        \assert($limiter instanceof RateLimiterFactoryInterface);

        return $limiter;
    }
}
