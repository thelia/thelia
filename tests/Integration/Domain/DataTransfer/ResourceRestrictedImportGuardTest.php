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

namespace Thelia\Tests\Integration\Domain\DataTransfer;

use Symfony\Component\HttpFoundation\File\File;
use Symfony\Component\HttpFoundation\RequestStack;
use Thelia\Core\HttpFoundation\Session\Session;
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Domain\DataTransfer\Exception\JobRefusedException;
use Thelia\Domain\DataTransfer\ImportHandler;
use Thelia\Model\Admin;
use Thelia\Model\Import;
use Thelia\Test\IntegrationTestCase;
use Thelia\Tests\Integration\Domain\DataTransfer\Fixture\SupplierOnlyImport;

/**
 * An import that names a resource is refused to an administrator who may not update it, whether
 * or not its rows depend on the rights of that administrator.
 */
final class ResourceRestrictedImportGuardTest extends IntegrationTestCase
{
    private string $file;

    protected function setUp(): void
    {
        parent::setUp();

        $this->file = sys_get_temp_dir().'/restricted_import_'.uniqid('', false).'.csv';
        file_put_contents($this->file, "ref\nA\nB\n");
        SupplierOnlyImport::$rows = [];
    }

    protected function tearDown(): void
    {
        @unlink($this->file);

        parent::tearDown();
    }

    public function testTheAdministratorNamedByTheCallerNeedsTheRight(): void
    {
        $this->assertRefused($this->withAccess(AccessManager::VIEW));
    }

    public function testTheSignedInAdministratorNeedsTheRightWhenTheCallerNamesNobody(): void
    {
        $this->session()->setAdminUser($this->withAccess(AccessManager::VIEW));

        try {
            $this->assertRefused(null);
        } finally {
            $this->session()->clearAdminUser();
        }
    }

    public function testAnAdministratorWithTheRightImports(): void
    {
        $this->import($this->withAccess(AccessManager::VIEW, AccessManager::UPDATE));

        self::assertSame(['A', 'B'], SupplierOnlyImport::$rows);
    }

    public function testTheConsoleWhereNobodyIsSignedInImports(): void
    {
        $this->import(null);

        self::assertSame(['A', 'B'], SupplierOnlyImport::$rows);
    }

    private function assertRefused(?Admin $admin): void
    {
        try {
            $this->import($admin);
            self::fail('The import should be refused.');
        } catch (JobRefusedException $refusal) {
            self::assertStringContainsString(AdminResources::SUPPLIER, $refusal->getMessage());
        }

        self::assertSame([], SupplierOnlyImport::$rows);
    }

    private function import(?Admin $admin): void
    {
        /** @var ImportHandler $handler */
        $handler = $this->getService('thelia.import.handler');
        $handler->import((new Import())->setRef('test.supplier_only')->setHandleClass(SupplierOnlyImport::class), new File($this->file), null, null, $admin);
    }

    private function withAccess(string ...$accesses): Admin
    {
        return $this->createFixtureFactory()->restrictedAdmin([AdminResources::IMPORT => [AccessManager::VIEW, AccessManager::UPDATE], AdminResources::SUPPLIER => array_values($accesses)]);
    }

    private function session(): Session
    {
        $session = $this->getService(RequestStack::class)->getMainRequest()?->getSession();
        self::assertInstanceOf(Session::class, $session);

        return $session;
    }
}
