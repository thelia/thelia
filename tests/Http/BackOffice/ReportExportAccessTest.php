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

use BackOfficeDefaultTwigBundle\Controller\Configuration\AccountingController;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Model\ExportJobQuery;
use Thelia\Model\ExportQuery;
use Thelia\Model\Lang;
use Thelia\Test\FixtureFactory;
use Thelia\Test\WebIntegrationTestCase;
use Thelia\Tests\Support\BackOffice\AdminSessionInjector;

/**
 * In the back office, a report drawn from orders or customers is listed, opened and launched only
 * by an administrator who may also see them.
 */
final class ReportExportAccessTest extends WebIntegrationTestCase
{
    private AdminSessionInjector $injector;

    private FixtureFactory $factory;

    protected function setUp(): void
    {
        if (!class_exists(AccountingController::class)) {
            self::markTestSkipped('The installed back-office theme is not the Twig one: its export screen is not there.');
        }

        parent::setUp();

        $this->injector = new AdminSessionInjector();
        $this->getService(EventDispatcherInterface::class)->addSubscriber($this->injector);
        $this->factory = new FixtureFactory($this->getPropelConnection());
    }

    protected function tearDown(): void
    {
        if (isset($this->injector)) {
            $this->injector->clear();
        }

        parent::tearDown();
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function theReports(): iterable
    {
        yield 'orders' => ['thelia.export.orders', AdminResources::ORDER];
        yield 'order lines' => ['thelia.export.order_lines', AdminResources::ORDER];
        yield 'order returns' => ['thelia.export.order_returns', AdminResources::ORDER_RETURN];
        yield 'sales by product' => ['thelia.export.sales_by_product', AdminResources::ORDER];
        yield 'sales journal' => ['thelia.export.sales_journal', AdminResources::ORDER];
        yield 'customers' => ['thelia.export.complete', AdminResources::CUSTOMER];
        yield 'newsletter subscribers' => ['thelia.export.mailing', AdminResources::CUSTOMER];
        yield 'sales by customer' => ['thelia.export.sales_by_customer', AdminResources::CUSTOMER];
    }

    #[DataProvider('theReports')]
    public function testTheRightOnTheExportsAloneIsRefused(string $ref, string $resource): void
    {
        $url = '/admin/export/'.$this->exportId($ref);
        $jobs = ExportJobQuery::create()->count();
        $this->loginWith([AdminResources::EXPORT => [AccessManager::VIEW]]);

        self::assertCount(0, $this->client->request('GET', '/admin/export')->filter('a[href$="'.$url.'"]'));
        self::assertResponseIsSuccessful();

        $this->client->request('GET', $url);
        self::assertResponseStatusCodeSame(403);

        $this->client->request('POST', $url, ['_token' => 'x', 'serializer' => 'thelia.csv', 'language' => (string) Lang::getDefaultLanguage()->getId()]);
        self::assertResponseStatusCodeSame(403);
        self::assertSame($jobs, ExportJobQuery::create()->count(), 'A refused export must leave no job.');
    }

    #[DataProvider('theReports')]
    public function testBothRightsOpenTheExport(string $ref, string $resource): void
    {
        $url = '/admin/export/'.$this->exportId($ref);
        $this->loginWith([AdminResources::EXPORT => [AccessManager::VIEW], $resource => [AccessManager::VIEW]]);

        self::assertGreaterThan(0, $this->client->request('GET', '/admin/export')->filter('a[href$="'.$url.'"]')->count());

        $this->client->request('GET', $url);
        self::assertResponseIsSuccessful();
    }

    private function exportId(string $ref): int
    {
        return (int) (ExportQuery::create()->findOneByRef($ref) ?? self::fail("The export $ref is not in the catalogue."))->getId();
    }

    /**
     * @param array<string, list<string>> $grants
     */
    private function loginWith(array $grants): void
    {
        $admin = $this->factory->restrictedAdmin($grants);
        $admin->eraseCredentials();
        $this->injector->setAdmin($admin);
    }
}
