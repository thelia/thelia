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

use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Domain\Reporting\Mailing\ImmediateReportSender;
use Thelia\Domain\Reporting\Mailing\ReportMailingRefusedException;
use Thelia\Domain\SaleUnit\Access\AdminSaleUnitScope;
use Thelia\Model\ConfigQuery;
use Thelia\Model\ReportMailingQuery;
use Thelia\Test\WebIntegrationTestCase;
use Thelia\Tests\Support\BackOffice\AdminSessionInjector;

/**
 * The author of a scheduled report is read from what the back office logs when it saves one:
 * a report saved on the screen by an administrator since restricted to a sale unit is not sent.
 */
final class ScheduledReportOfRestrictedAdministratorTest extends WebIntegrationTestCase
{
    private ?AdminSessionInjector $injector = null;

    protected function tearDown(): void
    {
        $this->injector?->clear();
        $this->getService(AdminSaleUnitScope::class)->reset();

        parent::tearDown();
    }

    public function testAReportSavedOnTheScreenByAnAdministratorSinceRestrictedIsNotSent(): void
    {
        if ('default-twig' !== ConfigQuery::read('active-admin-template')) {
            self::markTestSkipped('The Twig back-office is not the active admin template of the test shop.');
        }

        $factory = $this->createFixtureFactory();
        // The sales journal is offered to whoever may read the orders it lists.
        $administrator = $factory->restrictedAdmin([
            AdminResources::EXPORT => [AccessManager::VIEW, AccessManager::CREATE],
            AdminResources::ORDER => [AccessManager::VIEW],
        ]);
        $administrator->eraseCredentials();
        $this->injector = new AdminSessionInjector();
        $this->injector->setAdmin($administrator);
        $this->getService(EventDispatcherInterface::class)->addSubscriber($this->injector);

        // The request the test case pushes has no session: the screen would read no administrator from it.
        $requestStack = $this->getService(RequestStack::class);

        while (null !== ($pushed = $requestStack->getCurrentRequest()) && !$pushed->hasSession()) {
            $requestStack->pop();
        }

        $form = $this->client->request('GET', '/admin/scheduled-reports/new');
        $this->client->request('POST', '/admin/scheduled-reports/create', ['thelia_scheduled_report' => [
            'title' => 'Mine',
            'export_ref' => 'thelia.export.sales_journal',
            'period' => 'yesterday',
            'frequency' => 'daily',
            'day_of_week' => '1',
            'day_of_month' => '1',
            'send_hour' => '7',
            'locale' => 'en_US',
            'other_recipients' => 'elsewhere@example.com',
            'confirm_external' => '1',
            'enabled' => '1',
            '_token' => (string) $form->filter('input[name="thelia_scheduled_report[_token]"]')->attr('value'),
        ]]);

        $mailing = ReportMailingQuery::create()->findOneByTitle('Mine');
        self::assertNotNull($mailing, 'The report is saved while its author is not restricted.');

        $factory->adminSaleUnit($administrator, $factory->saleUnit());
        $this->getService(AdminSaleUnitScope::class)->reset();

        $this->expectException(ReportMailingRefusedException::class);

        $this->getService(ImmediateReportSender::class)->send($mailing);
    }
}
