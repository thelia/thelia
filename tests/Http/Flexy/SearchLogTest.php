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

use FlexyBundle\Service\ProductSearch;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Thelia\Domain\Search\Log\SearchLogQueue;
use Thelia\Domain\Search\Log\SearchLogSettings;
use Thelia\Model\ConfigQuery;
use Thelia\Model\SearchLogQuery;
use Thelia\Test\WebIntegrationTestCase;

final class SearchLogTest extends WebIntegrationTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (!method_exists(ProductSearch::class, 'countSubmitted')) {
            self::markTestSkipped('The installed front-office theme does not announce the searches of the shoppers.');
        }

        SearchLogQuery::create()->deleteAll();
        ConfigQuery::write(SearchLogSettings::ENABLED, '1');
        ConfigQuery::write(SearchLogSettings::SAMPLE_RATE, '100');
        $limiter = $this->getService('limiter.search_log_per_client');
        \assert($limiter instanceof RateLimiterFactoryInterface);
        $queue = $this->getService(SearchLogQueue::class);
        \assert($queue instanceof SearchLogQueue);
        $limiter->create($queue->limiterKey('127.0.0.1'))->reset();
    }

    protected function tearDown(): void
    {
        ConfigQuery::resetCache();
        parent::tearDown();
    }

    public function testASubmittedSearchIsLoggedOnceAndItsReloadIsNot(): void
    {
        $this->search('Unfindable  ZEPHYRLAMP');
        $this->search('Unfindable  ZEPHYRLAMP');

        $entries = SearchLogQuery::create()->find();

        self::assertCount(1, $entries);
        self::assertSame('unfindable zephyrlamp', $entries[0]?->getTerm());
        self::assertSame(0, $entries[0]?->getResultCount());
    }

    public function testNoSearchIsLoggedWhenTheLogIsDisabled(): void
    {
        ConfigQuery::write(SearchLogSettings::ENABLED, '0');

        $this->search('zephyrlamp');

        self::assertSame(0, SearchLogQuery::create()->count());
    }

    private function search(string $term): void
    {
        $requestStack = $this->getService(RequestStack::class);

        while (($request = $requestStack->getCurrentRequest()) instanceof Request && !$request->hasSession()) {
            $requestStack->pop();
        }

        $this->assertPageRenders('/search?query='.rawurlencode($term));
    }
}
