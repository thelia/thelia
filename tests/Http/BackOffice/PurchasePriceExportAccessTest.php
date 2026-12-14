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
use Symfony\Component\HttpFoundation\BinaryFileResponse;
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
 * The two price exports carry the purchase price of the combinations, a commercial figure: the
 * administrator who may export and see the purchase prices gets it, the one who may export only
 * gets the file without it, the one who may not export, and a visitor, get neither the file nor a job. The figure (7777.77) is one no other field can hold, and the administrator
 * who may export is checked to receive it, so that a search which finds nothing is not blind.
 */
final class PurchasePriceExportAccessTest extends WebIntegrationTestCase
{
    private AdminSessionInjector $injector;

    private FixtureFactory $factory;

    private int $costedCombinationId = 0;

    protected function setUp(): void
    {
        if (!class_exists(AccountingController::class)) {
            self::markTestSkipped('The installed back-office theme is not the Twig one: its export screen is not there.');
        }

        parent::setUp();

        $this->injector = new AdminSessionInjector();
        $this->getService(EventDispatcherInterface::class)->addSubscriber($this->injector);
        $this->factory = new FixtureFactory($this->getPropelConnection());

        $product = $this->factory->product($this->factory->category(), $this->factory->taxRule(), $this->factory->currency());
        $product->getDefaultSaleElements()->setPurchasePrice('7777.77')->save($this->getPropelConnection());
        $this->costedCombinationId = (int) $product->getDefaultSaleElements()->getId();
    }

    protected function tearDown(): void
    {
        if (isset($this->injector)) {
            $this->injector->clear();
        }

        parent::tearDown();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function thePriceExports(): iterable
    {
        yield 'prices excl. tax' => ['thelia.export.prices'];
        yield 'prices incl. tax' => ['thelia.export.taxed_prices'];
    }

    #[DataProvider('thePriceExports')]
    public function testTheAdministratorWhoMayExportReceivesThePurchasePrice(string $ref): void
    {
        $body = $this->exportAs($this->administrator(), $ref);

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertStringContainsString('7777.77', $body);
    }

    #[DataProvider('thePriceExports')]
    public function testAnAdministratorWhoMayExportButNotSeeThePurchasePricesReceivesTheFileWithoutThem(string $ref): void
    {
        $restricted = $this->factory->restrictedAdmin([AdminResources::EXPORT => [AccessManager::VIEW, AccessManager::CREATE, AccessManager::UPDATE, AccessManager::DELETE]]);

        $body = $this->exportAs($restricted, $ref);

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertStringContainsString("\n".$this->costedCombinationId.',', $body, 'the file holds the combination');
        self::assertStringNotContainsString('7777.77', $body);
        self::assertStringNotContainsString('purchase_price', $body);
    }

    #[DataProvider('thePriceExports')]
    public function testAnAdministratorWithoutTheExportRightReceivesNoFileAndLeavesNoJob(string $ref): void
    {
        $exportId = (int) ExportQuery::create()->findOneByRef($ref)->getId();
        $jobs = ExportJobQuery::create()->count();
        $restricted = $this->factory->restrictedAdmin([AdminResources::PRODUCT => [AccessManager::VIEW, AccessManager::UPDATE]]);

        $body = $this->exportAs($restricted, $ref);

        self::assertNotSame(200, $this->client->getResponse()->getStatusCode());
        self::assertStringNotContainsString('7777.77', $body);
        self::assertSame($jobs, ExportJobQuery::create()->count(), 'A refused export must leave no job.');

        $this->injector->setAdmin($restricted);
        $this->client->request('GET', '/admin/export/'.$exportId);
        self::assertNotSame(200, $this->client->getResponse()->getStatusCode());
        self::assertStringNotContainsString('7777.77', (string) $this->client->getResponse()->getContent());
    }

    #[DataProvider('thePriceExports')]
    public function testAVisitorReceivesNoFileAndLeavesNoJob(string $ref): void
    {
        $exportId = (int) ExportQuery::create()->findOneByRef($ref)->getId();
        $jobs = ExportJobQuery::create()->count();
        $this->injector->clear();

        $this->client->request('POST', '/admin/export/'.$exportId, ['_token' => 'forged', 'language' => (string) Lang::getDefaultLanguage()->getId(), 'serializer' => 'thelia.csv']);

        self::assertNotSame(200, $this->client->getResponse()->getStatusCode());
        self::assertStringNotContainsString('7777.77', (string) $this->client->getResponse()->getContent());
        self::assertSame($jobs, ExportJobQuery::create()->count());
    }

    private function administrator(): \Thelia\Model\Admin
    {
        $admin = $this->factory->admin();
        $admin->eraseCredentials();

        return $admin;
    }

    /**
     * The export as the given administrator asks for it, with the token a full administrator was given.
     */
    private function exportAs(\Thelia\Model\Admin $admin, string $ref): string
    {
        $exportId = (int) ExportQuery::create()->findOneByRef($ref)->getId();
        $full = $this->administrator();
        $this->injector->setAdmin($full);
        $crawler = $this->client->request('GET', '/admin/export/'.$exportId);
        $token = (string) $crawler->filter('input[name="_token"]')->attr('value');

        $admin->eraseCredentials();
        $this->injector->setAdmin($admin);
        $this->client->request('POST', '/admin/export/'.$exportId, [
            '_token' => $token,
            'language' => (string) Lang::getDefaultLanguage()->getId(),
            'serializer' => 'thelia.csv',
        ]);

        $response = $this->client->getResponse();

        // A granted export is a file download: the file is what is searched.
        return $response instanceof BinaryFileResponse ? (string) file_get_contents($response->getFile()->getPathname()) : (string) $response->getContent();
    }
}
