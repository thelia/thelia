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

use FlexyBundle\EventListener\SearchRedirectSubscriber;
use FlexyBundle\Service\ProductSearch;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Domain\Search\Dictionary\SearchRedirectTargetType;
use Thelia\Domain\Search\Event\SearchSynonymWriteEvent;
use Thelia\Domain\Search\Event\SearchTermRedirectWriteEvent;
use Thelia\Domain\Search\Log\SearchLogListener;
use Thelia\Domain\Search\Log\SearchLogQueue;
use Thelia\Domain\Search\Log\SearchLogSettings;
use Thelia\Domain\Search\SearchIndexingQueue;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Lang;
use Thelia\Model\LangQuery;
use Thelia\Model\SearchTermRedirect;
use Thelia\Test\WebIntegrationTestCase;

final class SearchDictionaryTest extends WebIntegrationTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (!class_exists(SearchRedirectSubscriber::class) || !method_exists(ProductSearch::class, 'titleFilter')) {
            self::markTestSkipped('The installed front-office theme does not apply the search dictionary of the core.');
        }
    }

    public function testARedirectedTermLandsOnItsCategory(): void
    {
        $category = $this->createFixtureFactory()->category();
        $event = (new SearchTermRedirectWriteEvent())
            ->setLangId($this->english()->getId())
            ->setTerm('garden sale')
            ->setTargetType(SearchRedirectTargetType::CATEGORY)
            ->setTargetId($category->getId());
        $this->getService('event_dispatcher')->dispatch($event, TheliaEvents::SEARCH_TERM_REDIRECT_CREATE);

        $this->dropRequestsWithoutSession();
        $this->client->request('GET', '/search?query='.rawurlencode('Garden  Sale'));

        $response = $this->client->getResponse();
        self::assertTrue($response->isRedirection(), (string) $response->getStatusCode());
        self::assertSame(
            parse_url((string) $category->getUrl('en_US'), \PHP_URL_PATH),
            parse_url((string) $response->headers->get('Location'), \PHP_URL_PATH),
        );
    }

    public function testASynonymFindsTheProductsTitledWithItsEquivalent(): void
    {
        $factory = $this->createFixtureFactory();
        $category = $factory->category();
        $taxRule = $factory->taxRule();
        $currency = $factory->currency();
        $factory->product($category, $taxRule, $currency, ['title' => 'Dictionary smartphone']);
        $factory->product($category, $taxRule, $currency, ['title' => 'Mobilephone dictionary case']);
        $event = (new SearchSynonymWriteEvent())
            ->setLangId($this->english()->getId())
            ->setTerm('mobilephone')
            ->setSynonyms(['smartphone']);
        $this->getService('event_dispatcher')->dispatch($event, TheliaEvents::SEARCH_SYNONYM_CREATE);
        $this->indexTheFixtures();

        $this->dropRequestsWithoutSession();
        $this->assertPageRenders('/search?query=mobilephone');

        $content = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Dictionary smartphone', $content);
        self::assertStringContainsString('Mobilephone dictionary case', $content);
    }

    public function testARedirectionBackToTheSearchIsNotFollowed(): void
    {
        (new SearchTermRedirect())
            ->setLangId($this->english()->getId())
            ->setTerm('round trip')
            ->setTargetType(SearchRedirectTargetType::URL)
            ->setUrl('/search?query=round+trip')
            ->setActive(1)
            ->save();

        $this->dropRequestsWithoutSession();
        $this->assertPageRenders('/search?query='.rawurlencode('round trip'));
    }

    public function testAWildcardOfTheVisitorIsSearchedLiterally(): void
    {
        $factory = $this->createFixtureFactory();
        $factory->product($factory->category(), $factory->taxRule(), $factory->currency(), ['title' => 'Wildcard dictionary lamp']);
        $this->indexTheFixtures();

        $this->dropRequestsWithoutSession();
        $this->assertPageRenders('/search?query='.rawurlencode('_ildcard dictionary'));

        self::assertStringNotContainsString('Wildcard dictionary lamp', (string) $this->client->getResponse()->getContent());
    }

    public function testARedirectedSearchEndsTheSearchThatWasTheLastOfTheVisit(): void
    {
        (new SearchTermRedirect())
            ->setLangId($this->english()->getId())
            ->setTerm('moved away')
            ->setTargetType(SearchRedirectTargetType::URL)
            ->setUrl('/somewhere-else')
            ->setActive(1)
            ->save();
        ConfigQuery::write(SearchLogSettings::ENABLED, '1');
        ConfigQuery::write(SearchLogSettings::SAMPLE_RATE, '100');
        $lastSearch = null;
        $this->getService('event_dispatcher')->addListener(KernelEvents::RESPONSE, static function (ResponseEvent $event) use (&$lastSearch): void {
            if ($event->isMainRequest() && $event->getRequest()->hasSession()) {
                $lastSearch = $event->getRequest()->getSession()->get(SearchLogListener::LAST_SEARCH_SESSION_KEY);
            }
        }, -500);
        $queue = $this->getService(SearchLogQueue::class);
        $this->getService('limiter.search_log_per_client')->create($queue->limiterKey('127.0.0.1'))->reset();

        $this->dropRequestsWithoutSession();
        $this->assertPageRenders('/search?query=nothingfound');
        self::assertNotNull($lastSearch);

        $this->dropRequestsWithoutSession();
        $this->client->request('GET', '/search?query='.rawurlencode('moved away'));

        self::assertTrue($this->client->getResponse()->isRedirection());
        self::assertNull($lastSearch);
    }

    private function indexTheFixtures(): void
    {
        $this->getService(SearchIndexingQueue::class)->flush();
    }

    private function dropRequestsWithoutSession(): void
    {
        $requestStack = $this->getService(RequestStack::class);

        while (($request = $requestStack->getCurrentRequest()) instanceof Request && !$request->hasSession()) {
            $requestStack->pop();
        }
    }

    private function english(): Lang
    {
        return LangQuery::create()->findOneByLocale('en_US') ?? throw new \LogicException('en_US is missing.');
    }
}
