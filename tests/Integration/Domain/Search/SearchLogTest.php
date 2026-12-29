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

namespace Thelia\Tests\Integration\Domain\Search;

use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Thelia\Core\Event\Cart\CartEvent;
use Thelia\Core\Event\Product\ProductSearchedEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Domain\Search\Dictionary\SearchRedirectTargetType;
use Thelia\Domain\Search\Log\Message\MarkSearchConverted;
use Thelia\Domain\Search\Log\Message\MarkSearchConvertedHandler;
use Thelia\Domain\Search\Log\Message\RecordSearch;
use Thelia\Domain\Search\Log\Message\RecordSearchHandler;
use Thelia\Domain\Search\Log\SearchLogListener;
use Thelia\Domain\Search\Log\SearchLogPurger;
use Thelia\Domain\Search\Log\SearchLogQueue;
use Thelia\Domain\Search\Log\SearchLogSettings;
use Thelia\Domain\Search\Log\Statistics\SearchLogFilter;
use Thelia\Domain\Search\Log\Statistics\SearchLogStatistics;
use Thelia\Domain\Search\Log\Statistics\SearchLogTermOrder;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Lang;
use Thelia\Model\LangQuery;
use Thelia\Model\ProductSaleElementsQuery;
use Thelia\Model\SearchLog;
use Thelia\Model\SearchLogQuery;
use Thelia\Model\SearchTermRedirect;
use Thelia\Test\FixtureFactory;
use Thelia\Test\IntegrationTestCase;

final class SearchLogTest extends IntegrationTestCase
{
    private const string CLIENT_IP = '203.0.113.42';

    private FixtureFactory $fixtures;

    private Lang $english;

    private Lang $french;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fixtures = $this->createFixtureFactory();
        $this->english = $this->lang('en_US');
        $this->french = $this->lang('fr_FR');
        SearchLogQuery::create()->deleteAll();
        $this->setting(SearchLogSettings::ENABLED, '1');
        $this->setting(SearchLogSettings::SAMPLE_RATE, '100');
        $queue = static::getContainer()->get(SearchLogQueue::class);
        \assert($queue instanceof SearchLogQueue);
        $this->limiter()->create($queue->limiterKey(self::CLIENT_IP))->reset();
    }

    protected function tearDown(): void
    {
        ConfigQuery::resetCache();
        $this->requestStack()->getMainRequest()?->getSession()->clear();

        while (null !== $this->requestStack()->pop()) {
        }

        parent::tearDown();
    }

    public function testASubmittedSearchIsWrittenOnlyOnceTheRequestEnds(): void
    {
        $this->visit();

        $this->searched('  iPhone   Pro ', 'en_US', 3);

        self::assertSame(0, SearchLogQuery::create()->count());

        $this->endRequest();
        $entry = SearchLogQuery::create()->findOne();

        self::assertInstanceOf(SearchLog::class, $entry);
        self::assertSame('iphone pro', $entry->getTerm());
        self::assertSame($this->english->getId(), $entry->getLangId());
        self::assertSame(3, $entry->getResultCount());
        self::assertSame(0, $entry->getConverted());
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $entry->getSearchKey());
    }

    public function testTheLogHoldsNeitherTheAddressNorTheSessionOfTheVisitor(): void
    {
        $session = $this->visit();

        $this->searched('Desk lamp', 'en_US', 0);
        $this->endRequest();

        $columns = $this->getPropelConnection()->query('SELECT * FROM `search_log`')->fetch(\PDO::FETCH_ASSOC);

        self::assertIsArray($columns);
        self::assertSame(['id', 'term', 'lang_id', 'result_count', 'search_key', 'converted', 'created_at'], array_keys($columns));
        self::assertNotContains(self::CLIENT_IP, $columns);
        self::assertNotContains($session->getId(), $columns);
        self::assertNotContains(hash('sha256', $session->getId()), $columns);
    }

    public function testCaseAccentsAndSpacesCountAsOneTerm(): void
    {
        $this->visit();

        foreach (['iPhone', 'iphone', 'IPHONE', 'Téléphone', 'telephone', ' TÉLÉPHONE  '] as $term) {
            $this->searched($term, 'en_US', 2);
        }

        $this->endRequest();
        $terms = $this->statistics()->terms($this->lastDay(), SearchLogTermOrder::Term, false);

        self::assertSame(2, $terms->total);
        self::assertSame(['iphone', 'telephone'], array_map(static fn ($row): string => $row->term, $terms->items));
        self::assertSame([3, 3], array_map(static fn ($row): int => $row->searches, $terms->items));
    }

    public function testNothingIsWrittenWhenTheLogIsDisabled(): void
    {
        $this->setting(SearchLogSettings::ENABLED, '0');
        $session = $this->visit();

        $this->searched('lamp', 'en_US', 4);
        $this->endRequest();

        self::assertSame(0, SearchLogQuery::create()->count());
        self::assertFalse($session->has(SearchLogListener::LAST_SEARCH_SESSION_KEY));
    }

    public function testACartAdditionAfterTheLogIsDisabledConvertsNothing(): void
    {
        $session = $this->visit();
        $this->searched('lamp', 'en_US', 1);
        $this->endRequest();
        $this->setting(SearchLogSettings::ENABLED, '0');

        $this->addToCart();
        $this->endRequest();

        self::assertSame(0, SearchLogQuery::create()->findOneByTerm('lamp')?->getConverted());
        self::assertFalse($session->has(SearchLogListener::LAST_SEARCH_SESSION_KEY));
    }

    public function testTheAddressesOfOneIpv6NetworkShareTheirLimit(): void
    {
        $queue = static::getContainer()->get(SearchLogQueue::class);

        self::assertSame($queue->limiterKey('2001:db8:1:2::1'), $queue->limiterKey('2001:db8:1:2:ffff:abcd:1234:5678'));
        self::assertNotSame($queue->limiterKey('2001:db8:1:2::1'), $queue->limiterKey('2001:db8:1:3::1'));
        self::assertNotSame($queue->limiterKey('203.0.113.42'), $queue->limiterKey('203.0.113.43'));
        self::assertSame($queue->limiterKey('203.0.113.42'), $queue->limiterKey('::ffff:203.0.113.42'), 'An IPv4 address written as IPv6 keeps its own limit.');
        self::assertNotSame($queue->limiterKey('::ffff:203.0.113.42'), $queue->limiterKey('::ffff:198.51.100.9'));
    }

    public function testASampleRateOfZeroWritesNothingAndOfAHundredWritesEverySearch(): void
    {
        $this->visit();
        $this->setting(SearchLogSettings::SAMPLE_RATE, '0');

        $this->searched('lamp', 'en_US', 4);
        $this->searched('chair', 'en_US', 4);
        $this->endRequest();

        self::assertSame(0, SearchLogQuery::create()->count());

        $this->setting(SearchLogSettings::SAMPLE_RATE, '100');

        $this->searched('lamp', 'en_US', 4);
        $this->searched('chair', 'en_US', 4);
        $this->endRequest();

        self::assertSame(2, SearchLogQuery::create()->count());
    }

    public function testAnEmptyTermAnInvalidTermAnOverlongTermAndAnUnknownLocaleAreNotWritten(): void
    {
        $this->visit();

        $this->searched("  \u{200B} ", 'en_US', 0);
        $this->searched("lamp\xFF\xFE", 'en_US', 0);
        $this->searched('lamp', 'xx_XX', 0);
        $this->searched(str_repeat('lamp ', 201), 'en_US', 0);
        $this->endRequest();

        self::assertSame(0, SearchLogQuery::create()->count());
    }

    public function testOneVisitorCannotFillTheLog(): void
    {
        $this->visit();

        for ($search = 0; $search < 35; ++$search) {
            $this->searched('lamp '.$search, 'en_US', 1);
        }

        $this->endRequest();

        self::assertSame(30, SearchLogQuery::create()->count());
    }

    public function testASearchTurnedAwayByTheLimitIsNotTheLastSearchOfTheVisit(): void
    {
        $session = $this->visit();

        for ($search = 0; $search < 30; ++$search) {
            $this->searched('lamp '.$search, 'en_US', 1);
        }

        $this->searched('turned away', 'en_US', 1);
        $this->endRequest();

        self::assertFalse($session->has(SearchLogListener::LAST_SEARCH_SESSION_KEY));

        $this->addToCart();
        $this->endRequest();

        self::assertSame(30, SearchLogQuery::create()->count());
        self::assertSame(0, SearchLogQuery::create()->filterByConverted(1)->count());
    }

    public function testAQueueThatCannotBeReachedStillWritesTheSearchAndItsConversion(): void
    {
        $failingBus = new class implements MessageBusInterface {
            public function dispatch(object $message, array $stamps = []): Envelope
            {
                throw new \RuntimeException('The queue is down.');
            }
        };
        $queue = new SearchLogQueue($failingBus, $this->limiter(), new NullLogger(), 'secret');
        $searchKey = str_repeat('a', 32);

        $queue->record(new RecordSearch('lamp', 'en_US', 1, $searchKey, time()), null);
        $queue->flush();
        $queue->convert(new MarkSearchConverted($searchKey));
        $queue->flush();

        self::assertSame(1, SearchLogQuery::create()->count());
        self::assertSame(1, SearchLogQuery::create()->findOneByTerm('lamp')?->getConverted());
    }

    public function testAConversionHandledBeforeItsSearchIsKept(): void
    {
        $searchKey = bin2hex(random_bytes(16));

        (new MarkSearchConvertedHandler())(new MarkSearchConverted($searchKey));

        self::assertSame(0, $this->statistics()->terms($this->lastDay())->total, 'A conversion waiting for its search is not a term.');
        self::assertSame(0, $this->statistics()->termsWithoutResults($this->lastDay())->total);

        (new RecordSearchHandler())(new RecordSearch('lamp', 'fr_FR', 0, $searchKey, time()));

        $entry = SearchLogQuery::create()->findOneBySearchKey($searchKey);
        self::assertInstanceOf(SearchLog::class, $entry);
        self::assertSame('lamp', $entry->getTerm());
        self::assertSame($this->french->getId(), $entry->getLangId());
        self::assertSame(0, $entry->getResultCount());
        self::assertSame(1, $entry->getConverted());
        self::assertSame(1, SearchLogQuery::create()->count());
        self::assertSame(1, $this->statistics()->terms($this->lastDay())->items[0]->conversions);
    }

    public function testASearchWrittenAgainAfterItsConversionKeepsTheConversion(): void
    {
        $searchKey = bin2hex(random_bytes(16));
        $search = new RecordSearch('lamp', 'en_US', 2, $searchKey, time());

        (new RecordSearchHandler())($search);
        (new MarkSearchConvertedHandler())(new MarkSearchConverted($searchKey));
        (new RecordSearchHandler())($search);

        self::assertSame(1, SearchLogQuery::create()->count());
        self::assertSame(1, SearchLogQuery::create()->findOneBySearchKey($searchKey)?->getConverted());
    }

    public function testACartAdditionConvertsTheLastSearchOfTheVisit(): void
    {
        $this->visit();
        $this->searched('lamp', 'en_US', 1);
        $this->endRequest();
        $this->searched('chair', 'en_US', 1);
        $this->endRequest();

        $this->addToCart();
        $this->endRequest();
        $this->addToCart();
        $this->endRequest();

        self::assertSame(0, SearchLogQuery::create()->findOneByTerm('lamp')?->getConverted());
        self::assertSame(1, SearchLogQuery::create()->findOneByTerm('chair')?->getConverted());
    }

    public function testAProductOfferedByAPromotionIsNotAConversion(): void
    {
        $session = $this->visit();
        $this->searched('lamp', 'en_US', 1);
        $this->endRequest();

        $this->addToCart(offeredByAPromotion: true);
        $this->endRequest();

        self::assertSame(0, SearchLogQuery::create()->findOneByTerm('lamp')?->getConverted());
        self::assertTrue($session->has(SearchLogListener::LAST_SEARCH_SESSION_KEY));
    }

    public function testASearchLeftOutOfTheLogIsStillTheLastSearchOfTheVisit(): void
    {
        $session = $this->visit();
        $this->searched('lamp', 'en_US', 1);
        $this->endRequest();
        $this->setting(SearchLogSettings::SAMPLE_RATE, '0');
        $this->searched('chair', 'en_US', 1);
        $this->endRequest();

        $this->addToCart();
        $this->endRequest();

        self::assertFalse($session->has(SearchLogListener::LAST_SEARCH_SESSION_KEY));
        self::assertSame(0, SearchLogQuery::create()->findOneByTerm('lamp')?->getConverted());
    }

    public function testATermHoldingAnAddressOrAPhoneNumberIsNotLoggedAndEndsTheLastSearch(): void
    {
        $session = $this->visit();
        $this->searched('lamp', 'en_US', 1);
        $this->endRequest();

        foreach (['Jean.Dupont@example.com', 'rappelez moi au 06 12 34 56 78', '+33 6 12 34 56 78', "06\u{200B}12\u{200B}34\u{200B}56\u{200B}78"] as $term) {
            $this->searched($term, 'en_US', 0);
            $this->endRequest();
        }

        $this->addToCart();
        $this->endRequest();

        self::assertSame(['lamp'], SearchLogQuery::create()->find()->getColumnValues('term'));
        self::assertFalse($session->has(SearchLogListener::LAST_SEARCH_SESSION_KEY));
        self::assertSame(0, SearchLogQuery::create()->findOneByTerm('lamp')?->getConverted());
    }

    public function testACartAdditionThatAddsNoLineConvertsNothing(): void
    {
        $this->visit();
        $this->searched('lamp', 'en_US', 1);
        $this->endRequest();

        $event = (new CartEvent($this->fixtures->cart()))
            ->setProductSaleElementsId(\PHP_INT_MAX)
            ->setQuantity(1)
            ->setNewness(true)
            ->setAppend(true);
        $this->dispatcher()->dispatch($event, TheliaEvents::CART_ADDITEM);
        $this->endRequest();

        self::assertNull($event->getCartItem());
        self::assertSame(0, SearchLogQuery::create()->findOneByTerm('lamp')?->getConverted());

        $this->addToCart();
        $this->endRequest();

        self::assertSame(1, SearchLogQuery::create()->findOneByTerm('lamp')?->getConverted(), 'The search stays the last one of the visit.');
    }

    public function testACartAdditionWithoutASearchConvertsNothing(): void
    {
        $this->visit();
        $this->searched('lamp', 'en_US', 1);
        $this->endRequest();
        $this->requestStack()->getMainRequest()?->getSession()->remove(SearchLogListener::LAST_SEARCH_SESSION_KEY);

        $this->addToCart();
        $this->endRequest();

        self::assertSame(0, SearchLogQuery::create()->findOneByTerm('lamp')?->getConverted());
    }

    public function testTheFirstSearchOfAVisitStartsTheSessionThatTiesItToTheCart(): void
    {
        $session = $this->visit(started: false);

        $this->searched('lamp', 'en_US', 1);
        $this->endRequest();

        self::assertTrue($session->isStarted());
        self::assertSame(1, SearchLogQuery::create()->count());

        $this->addToCart();
        $this->endRequest();

        self::assertSame(1, SearchLogQuery::create()->findOneByTerm('lamp')?->getConverted());
    }

    /**
     * @return iterable<string, array{string, mixed}>
     */
    public static function requestsThatKeepNoSession(): iterable
    {
        yield 'a stateless route' => ['_stateless', true];
        yield 'an API operation' => ['_api_resource_class', 'Thelia\\Api\\Resource\\Product'];
    }

    #[DataProvider('requestsThatKeepNoSession')]
    public function testASearchOfARequestThatKeepsNoSessionStartsNone(string $attribute, mixed $value): void
    {
        $session = $this->visit(started: false);
        $this->requestStack()->getMainRequest()?->attributes->set($attribute, $value);

        $this->searched('lamp', 'en_US', 1);
        $this->endRequest();

        self::assertFalse($session->isStarted());
        self::assertSame(1, SearchLogQuery::create()->count());
    }

    public function testAnApiSearchUsesTheSessionTheClientHoldsWithoutStartingIt(): void
    {
        $session = $this->visit(started: false);
        $request = $this->requestStack()->getMainRequest();
        self::assertNotNull($request);
        $request->attributes->set('_api_resource_class', 'Thelia\\Api\\Resource\\Product');
        $request->cookies->set($session->getName(), 'held-session');

        $this->searched('lamp', 'en_US', 1);
        $this->endRequest();
        $this->addToCart();
        $this->endRequest();

        self::assertSame(1, SearchLogQuery::create()->findOneByTerm('lamp')?->getConverted());
    }

    public function testASearchOfAStatelessRouteLeavesTheSessionUntouched(): void
    {
        $session = $this->visit();
        $session->set(SearchLogListener::LAST_SEARCH_SESSION_KEY, 'earlier');
        $usage = $session->getUsageIndex();
        $this->requestStack()->getMainRequest()?->attributes->set('_stateless', true);

        $this->searched('lamp', 'en_US', 1);
        $this->endRequest();

        self::assertSame($usage, $session->getUsageIndex());
        self::assertSame(1, SearchLogQuery::create()->count());
    }

    public function testASearchMadeWhileTheLogIsOffStillEndsTheLastSearch(): void
    {
        $session = $this->visit();
        $this->searched('lamp', 'en_US', 1);
        $this->endRequest();
        $this->setting(SearchLogSettings::ENABLED, '0');
        $this->searched('chair', 'en_US', 1);
        $this->endRequest();
        $this->setting(SearchLogSettings::ENABLED, '1');

        $this->addToCart();
        $this->endRequest();

        self::assertFalse($session->has(SearchLogListener::LAST_SEARCH_SESSION_KEY));
        self::assertSame(0, SearchLogQuery::create()->findOneByTerm('lamp')?->getConverted());
    }

    public function testASearchLeftOutOfTheLogStartsNoSession(): void
    {
        $session = $this->visit(started: false);
        $this->setting(SearchLogSettings::SAMPLE_RATE, '0');

        $this->searched('lamp', 'en_US', 1);
        $this->endRequest();

        self::assertFalse($session->isStarted());
    }

    public function testTheTermsAreCountedAveragedAndConvertedOverThePeriod(): void
    {
        $now = new \DateTimeImmutable('2026-11-20 12:00:00');
        $this->row('lamp', $this->english, 4, '2026-11-19 10:00:00', true);
        $this->row('lamp', $this->english, 2, '2026-11-19 11:00:00');
        $this->row('lamp', $this->english, 0, '2026-11-18 11:00:00');
        $this->row('lamp', $this->english, 6, '2026-11-12 11:00:00');
        $this->row('lamp', $this->french, 1, '2026-11-19 11:00:00', true);
        $this->row('chair', $this->english, 10, '2026-11-19 11:00:00', true);
        $this->row('sofa', $this->english, 10, '2026-11-01 11:00:00');
        $this->row('stool', $this->english, 10, '2026-11-08 11:00:00');

        $terms = $this->statistics()->terms(new SearchLogFilter($now->modify('-7 days'), $now, $this->english->getId()));

        self::assertSame(2, $terms->total);
        [$lamp, $chair] = $terms->items;
        self::assertSame('lamp', $lamp->term);
        self::assertSame(3, $lamp->searches);
        self::assertSame(2.0, $lamp->averageResults);
        self::assertSame(1, $lamp->conversions);
        self::assertSame(0.3333, $lamp->conversionRate);
        self::assertSame(1, $lamp->previousSearches);
        self::assertSame('chair', $chair->term);
        self::assertSame(1.0, $chair->conversionRate);

        $byRate = $this->statistics()->terms(new SearchLogFilter($now->modify('-7 days'), $now), SearchLogTermOrder::ConversionRate);

        self::assertSame(['chair', 'lamp', 'lamp'], array_map(static fn ($row): string => $row->term, $byRate->items));
        self::assertSame([$this->english->getId(), $this->french->getId(), $this->english->getId()], array_map(static fn ($row): int => $row->langId, $byRate->items));
    }

    public function testTheTermsAreSortedByTheChangeOfTheirSearchesOverThePreviousPeriod(): void
    {
        $now = new \DateTimeImmutable('2026-11-20 12:00:00');

        foreach (['2026-11-19 10:00:00', '2026-11-19 11:00:00', '2026-11-19 12:00:00', '2026-11-19 13:00:00', '2026-11-19 14:00:00'] as $createdAt) {
            $this->row('lamp', $this->english, 1, $createdAt);
        }

        foreach (['2026-11-10 10:00:00', '2026-11-10 11:00:00', '2026-11-10 12:00:00', '2026-11-10 13:00:00'] as $createdAt) {
            $this->row('lamp', $this->english, 1, $createdAt);
        }

        $this->row('chair', $this->english, 1, '2026-11-19 10:00:00');
        $this->row('chair', $this->english, 1, '2026-11-19 11:00:00');
        $this->row('sofa', $this->english, 1, '2026-11-19 10:00:00');
        $this->row('sofa', $this->english, 1, '2026-11-19 11:00:00');
        $this->row('sofa', $this->english, 1, '2026-11-19 12:00:00');
        $this->row('sofa', $this->english, 1, '2026-11-10 10:00:00');
        $this->row('sofa', $this->english, 1, '2026-11-10 11:00:00');
        $this->row('sofa', $this->english, 1, '2026-11-10 12:00:00');
        $this->row('sofa', $this->english, 1, '2026-11-10 13:00:00');
        $this->row('sofa', $this->english, 1, '2026-11-10 14:00:00');
        $this->row('sofa', $this->english, 1, '2026-11-10 15:00:00');

        $period = new SearchLogFilter($now->modify('-7 days'), $now);
        $terms = fn (bool $descending): array => array_map(
            static fn ($row): string => $row->term,
            $this->statistics()->terms($period, SearchLogTermOrder::Trend, $descending)->items,
        );

        self::assertSame(['chair', 'lamp', 'sofa'], $terms(true));
        self::assertSame(['sofa', 'lamp', 'chair'], $terms(false));
    }

    public function testTheTermsArePagedAndFilteredByALiteralTerm(): void
    {
        $now = new \DateTimeImmutable('2026-11-20 12:00:00');

        foreach (['lamp', 'lamp shade', 'lamp_post', 'lamppost', 'chair', '100% wool'] as $index => $term) {
            $this->row($term, $this->english, 1, '2026-11-19 1'.$index.':00:00');
        }

        $period = static fn (?string $term = null): SearchLogFilter => new SearchLogFilter($now->modify('-2 days'), $now, null, $term);

        $firstPage = $this->statistics()->terms($period('LAMP'), SearchLogTermOrder::Term, false, 1, 2);
        $secondPage = $this->statistics()->terms($period('LAMP'), SearchLogTermOrder::Term, false, 2, 2);

        self::assertSame(4, $firstPage->total);
        self::assertSame(2, $firstPage->pageCount());
        self::assertSame(['lamp', 'lamp shade'], array_map(static fn ($row): string => $row->term, $firstPage->items));
        self::assertEqualsCanonicalizing(['lamp_post', 'lamppost'], array_map(static fn ($row): string => $row->term, $secondPage->items));
        self::assertSame(['lamp_post'], array_map(static fn ($row): string => $row->term, $this->statistics()->terms($period('p_p'))->items));
        self::assertSame(['100% wool'], array_map(static fn ($row): string => $row->term, $this->statistics()->terms($period('0%'))->items));
    }

    public function testTheSearchesWithoutResultsAreListedFromTheMostFrequent(): void
    {
        $now = new \DateTimeImmutable('2026-11-20 12:00:00');
        $this->row('unicorn', $this->english, 0, '2026-11-19 10:00:00');
        $this->row('teleport', $this->english, 0, '2026-11-19 09:00:00');
        $this->row('teleport', $this->english, 0, '2026-11-19 11:00:00');
        $this->row('lamp', $this->english, 5, '2026-11-19 12:00:00');
        $this->row('dragon', $this->english, 0, '2026-11-01 12:00:00');
        $this->row('phaser', $this->english, 4, '2026-11-18 08:00:00');
        $this->row('phaser', $this->english, 0, '2026-11-19 09:30:00');
        $this->row('phaser', $this->english, 0, '2026-11-19 10:30:00');

        $terms = $this->statistics()->termsWithoutResults(new SearchLogFilter($now->modify('-7 days'), $now));

        self::assertSame(3, $terms->total);
        self::assertSame(['teleport', 'phaser', 'unicorn'], array_map(static fn ($row): string => $row->term, $terms->items));
        self::assertSame([2, 2, 1], array_map(static fn ($row): int => $row->searches, $terms->items));
        self::assertSame('2026-11-19 11:00:00', $terms->items[0]->lastSearchedAt->format('Y-m-d H:i:s'));
        self::assertSame('2026-11-19 10:30:00', $terms->items[1]->lastSearchedAt->format('Y-m-d H:i:s'));
        self::assertSame(5, $this->statistics()->searchesWithoutResults(new SearchLogFilter($now->modify('-7 days'), $now)));
    }

    public function testATermWhoseLastSearchFoundResultsLeavesTheSearchesWithoutResults(): void
    {
        $now = new \DateTimeImmutable('2026-11-20 12:00:00');
        $this->row('teleport', $this->english, 0, '2026-11-19 09:00:00');
        $this->row('teleport', $this->english, 0, '2026-11-19 11:00:00');
        $this->row('teleport', $this->english, 3, '2026-11-19 12:00:00');
        $this->row('unicorn', $this->english, 0, '2026-11-19 10:00:00');

        $terms = $this->statistics()->termsWithoutResults(new SearchLogFilter($now->modify('-7 days'), $now));

        self::assertSame(1, $terms->total);
        self::assertSame(['unicorn'], array_map(static fn ($row): string => $row->term, $terms->items));
    }

    public function testATermRedirectedSinceItsLastSearchLeavesTheSearchesWithoutResults(): void
    {
        $this->row('teleport', $this->english, 0, '-2 hours');
        $this->row('ete', $this->french, 0, '-2 hours');
        $this->row('unicorn', $this->english, 0, '-2 hours');
        $this->row('dragon', $this->english, 0, '-2 hours');
        $this->row('phaser', $this->english, 0, '-2 hours');
        $this->redirection('teleport', $this->english);
        $this->redirection('été', $this->french);
        $this->redirection('unicorn', $this->french);
        $this->redirection('dragon', $this->english, active: false);
        $this->redirection('phaser', $this->english);
        $this->row('phaser', $this->english, 0, '+20 seconds');

        $terms = $this->statistics()->termsWithoutResults($this->lastDay());

        self::assertSame(3, $terms->total);
        self::assertSame(['phaser', 'dragon', 'unicorn'], array_map(static fn ($row): string => $row->term, $terms->items));
        self::assertSame(4, $this->statistics()->searchesWithoutResults($this->lastDay()));
    }

    public function testThePurgeRemovesTheRowsPastTheRetentionByBoundedBatches(): void
    {
        for ($row = 0; $row < 5; ++$row) {
            $this->row('old '.$row, $this->english, 1, (new \DateTimeImmutable('-100 days'))->format('Y-m-d H:i:s'));
        }

        $this->row('recent', $this->english, 1, (new \DateTimeImmutable('-10 days'))->format('Y-m-d H:i:s'));
        $purger = new SearchLogPurger();

        self::assertSame(5, $purger->purge(90, true));
        self::assertSame(6, SearchLogQuery::create()->count());
        self::assertSame(5, $purger->purge(90, false, 2));
        self::assertSame(['recent'], SearchLogQuery::create()->select(['Term'])->find()->getData());
    }

    public function testOneBatchOfThePurgeRemovesNoMoreThanItsSize(): void
    {
        for ($row = 0; $row < 5; ++$row) {
            $this->row('old '.$row, $this->english, 1, (new \DateTimeImmutable('-100 days'))->format('Y-m-d H:i:s'));
        }

        self::assertSame(2, (new SearchLogPurger())->purgeBatch(new \DateTimeImmutable('-90 days'), 2));
        self::assertSame(['old 2', 'old 3', 'old 4'], SearchLogQuery::create()->orderById()->select(['Term'])->find()->getData());
    }

    public function testTheMaintenancePurgeRemovesTheSearchLogPastItsRetention(): void
    {
        $this->setting(SearchLogSettings::RETENTION_DAYS, '30');
        $this->row('old', $this->english, 1, (new \DateTimeImmutable('-31 days'))->format('Y-m-d H:i:s'));
        $this->row('recent', $this->english, 1, (new \DateTimeImmutable('-29 days'))->format('Y-m-d H:i:s'));

        $tester = new CommandTester((new Application(self::$kernel))->find('maintenance:purge'));
        $tester->execute([]);

        $tester->assertCommandIsSuccessful();
        self::assertStringContainsString('Search log (>30 days): 1 deleted', $tester->getDisplay());
        self::assertSame(['recent'], SearchLogQuery::create()->select(['Term'])->find()->getData());
    }

    private function visit(bool $started = true): Session
    {
        while (null !== $this->requestStack()->pop()) {
        }

        $session = new Session(new MockArraySessionStorage('THELIA_SID'));

        if ($started) {
            $session->start();
        }

        $request = Request::create('/search', server: ['REMOTE_ADDR' => self::CLIENT_IP]);
        $request->setSession($session);
        $this->requestStack()->push($request);

        return $session;
    }

    private function searched(string $term, string $locale, int $hits): void
    {
        $this->dispatcher()->dispatch(new ProductSearchedEvent($term, $locale, $hits), ProductSearchedEvent::class);
    }

    private function addToCart(bool $offeredByAPromotion = false): void
    {
        $product = $this->fixtures->product($this->fixtures->category(), $this->fixtures->taxRule(), $this->fixtures->currency(), ['baseQuantity' => 100]);
        $saleElements = ProductSaleElementsQuery::create()->filterByProductId($product->getId())->filterByIsDefault(true)->findOne();
        self::assertNotNull($saleElements);
        $event = (new CartEvent($this->fixtures->cart()))
            ->setProductId($product->getId())
            ->setProductSaleElementsId($saleElements->getId())
            ->setQuantity(1)
            ->setNewness(true)
            ->setAppend(true)
            ->setOfferedByAPromotion($offeredByAPromotion);

        $this->dispatcher()->dispatch($event, TheliaEvents::CART_ADDITEM);
    }

    private function endRequest(): void
    {
        $listener = static::getContainer()->get(SearchLogListener::class);
        \assert($listener instanceof SearchLogListener);
        $listener->flush();
    }

    private function row(string $term, Lang $lang, int $results, string $createdAt, bool $converted = false): void
    {
        (new SearchLog())
            ->setTerm($term)
            ->setLangId($lang->getId())
            ->setResultCount($results)
            ->setSearchKey(bin2hex(random_bytes(16)))
            ->setConverted($converted ? 1 : 0)
            ->setCreatedAt(new \DateTimeImmutable($createdAt))
            ->save();
    }

    private function redirection(string $term, Lang $lang, bool $active = true): void
    {
        (new SearchTermRedirect())
            ->setLangId($lang->getId())
            ->setTerm($term)
            ->setTargetType(SearchRedirectTargetType::URL)
            ->setUrl('/sale')
            ->setActive($active ? 1 : 0)
            ->save();
    }

    private function lastDay(): SearchLogFilter
    {
        return new SearchLogFilter(new \DateTimeImmutable('-1 day'), new \DateTimeImmutable('+1 minute'));
    }

    private function setting(string $name, string $value): void
    {
        ConfigQuery::write($name, $value);
    }

    private function lang(string $locale): Lang
    {
        $lang = LangQuery::create()->findOneByLocale($locale);
        self::assertInstanceOf(Lang::class, $lang);

        return $lang;
    }

    private function statistics(): SearchLogStatistics
    {
        return new SearchLogStatistics();
    }

    private function limiter(): RateLimiterFactoryInterface
    {
        $limiter = static::getContainer()->get('limiter.search_log_per_client');
        \assert($limiter instanceof RateLimiterFactoryInterface);

        return $limiter;
    }

    private function requestStack(): RequestStack
    {
        $requestStack = static::getContainer()->get('request_stack');
        \assert($requestStack instanceof RequestStack);

        return $requestStack;
    }

    private function dispatcher(): EventDispatcherInterface
    {
        $dispatcher = static::getContainer()->get('event_dispatcher');
        \assert($dispatcher instanceof EventDispatcherInterface);

        return $dispatcher;
    }
}
