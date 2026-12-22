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

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Model\Admin;
use Thelia\Model\AdminLogQuery;
use Thelia\Model\Map\ModuleConfigTableMap;
use Thelia\Model\Map\ModuleImageTableMap;
use Thelia\Model\Map\SaleUnitModuleConfigTableMap;
use Thelia\Model\Module;
use Thelia\Model\ModuleConfig;
use Thelia\Model\ModuleConfigQuery;
use Thelia\Model\ModuleImage;
use Thelia\Model\ModuleImageQuery;
use Thelia\Model\ModuleQuery;
use Thelia\Model\ProfileModule;
use Thelia\Model\SaleUnitModuleConfig;
use Thelia\Test\ApiTestCase;
use Thelia\Tests\Support\Trait\CreatesTestFiles;

/**
 * The right on the modules in general does not open every module: the admin API also asks
 * for the access of the profile on the module a row belongs to, or is given to.
 */
final class ModuleAccessApiTest extends ApiTestCase
{
    use CreatesTestFiles;

    private const ALL_ACCESSES = [
        AccessManager::VIEW,
        AccessManager::CREATE,
        AccessManager::UPDATE,
        AccessManager::DELETE,
    ];

    private Module $granted;

    private Module $foreign;

    protected function setUp(): void
    {
        parent::setUp();

        $this->granted = $this->module('CustomDelivery');
        $this->foreign = $this->module('Cheque');
    }

    protected function tearDown(): void
    {
        $this->cleanUpTestFiles();
        ModuleConfigQuery::resetConfigCache();

        parent::tearDown();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function ownedResources(): iterable
    {
        yield 'a setting' => ['module_configs'];
        yield 'an image' => ['module_images'];
        yield 'a setting of a sale unit' => ['sale_unit_module_configs'];
        yield 'the module itself' => ['modules'];
    }

    #[DataProvider('ownedResources')]
    public function testARowOfAModuleOutOfTheProfileIsRefused(string $collection): void
    {
        $token = $this->authenticateAsAdmin($this->moduleAdmin($this->granted));
        $path = '/api/admin/'.$collection.'/'.$this->row($collection, $this->foreign);

        // The lists of the modules and of their images already give what one of them reads.
        self::assertSame(\in_array($collection, ['modules', 'module_images'], true) ? 200 : 403, $this->jsonRequest('GET', $path, token: $token)->getStatusCode());
        self::assertSame(403, $this->update($collection, $path, $token)->getStatusCode());
        self::assertSame(403, $this->jsonRequest('DELETE', $path, token: $token)->getStatusCode());
    }

    #[DataProvider('ownedResources')]
    public function testARowOfAModuleOfTheProfileIsReadAndWritten(string $collection): void
    {
        $token = $this->authenticateAsAdmin($this->moduleAdmin($this->granted));
        $path = '/api/admin/'.$collection.'/'.$this->row($collection, $this->granted);

        self::assertJsonResponseSuccessful($this->jsonRequest('GET', $path, token: $token));
        self::assertJsonResponseSuccessful($this->update($collection, $path, $token));
    }

    #[DataProvider('ownedResources')]
    public function testASuperAdministratorReachesEveryModule(string $collection): void
    {
        $token = $this->authenticateAsAdmin();
        $path = '/api/admin/'.$collection.'/'.$this->row($collection, $this->foreign);

        self::assertJsonResponseSuccessful($this->jsonRequest('GET', $path, token: $token));
        self::assertJsonResponseSuccessful($this->update($collection, $path, $token));
    }

    public function testARefusedSettingKeepsItsValueAndTheRefusalIsLogged(): void
    {
        $id = $this->row('module_configs', $this->foreign);
        $admin = $this->moduleAdmin();

        $response = $this->update('module_configs', '/api/admin/module_configs/'.$id, $this->authenticateAsAdmin($admin));

        self::assertSame(403, $response->getStatusCode());
        self::assertSame('stored', $this->storedValue($id));
        $log = AdminLogQuery::create()->filterByAdminLogin($admin->getLogin())->orderById('desc')->findOne($this->getPropelConnection());
        self::assertStringContainsString('module [Cheque]', (string) $log?->getMessage());
    }

    public function testTheAccessOnTheModuleHasToBeTheOneOfTheRequest(): void
    {
        $admin = $this->moduleAdmin($this->foreign, [AccessManager::VIEW]);
        $token = $this->authenticateAsAdmin($admin);
        $path = '/api/admin/module_configs/'.$this->row('module_configs', $this->foreign);

        self::assertJsonResponseSuccessful($this->jsonRequest('GET', $path, token: $token));
        self::assertSame(403, $this->update('module_configs', $path, $token)->getStatusCode());
        self::assertSame(403, $this->jsonRequest('DELETE', $path, token: $token)->getStatusCode());
    }

    /**
     * @return iterable<string, array{callable(int): mixed}>
     */
    public static function waysToNameAModule(): iterable
    {
        yield 'an IRI' => [static fn (int $id): string => '/api/admin/modules/'.$id];
        yield 'an identifier' => [static fn (int $id): int => $id];
        yield 'an identifier in a string' => [static fn (int $id): string => (string) $id];
        yield 'an embedded resource' => [static fn (int $id): array => ['id' => $id]];
    }

    /**
     * @return iterable<string, array{callable(int): mixed}>
     */
    public static function waysToNameAModuleInACreation(): iterable
    {
        yield from self::waysToNameAModule();
        // A merge patch does not read the @id of an embedded resource: it moves nothing.
        yield 'an embedded IRI' => [static fn (int $id): array => ['@id' => '/api/admin/modules/'.$id]];
    }

    /**
     * @param callable(int): mixed $reference
     */
    #[DataProvider('waysToNameAModuleInACreation')]
    public function testASettingIsCreatedForAModuleOfTheProfileOnly(callable $reference): void
    {
        $token = $this->authenticateAsAdmin($this->moduleAdmin($this->granted));

        $refused = $this->jsonRequest('POST', '/api/admin/module_configs', $this->newSetting($reference((int) $this->foreign->getId())), $token);
        $accepted = $this->jsonRequest('POST', '/api/admin/module_configs', $this->newSetting($reference((int) $this->granted->getId())), $token);

        self::assertSame(403, $refused->getStatusCode(), (string) $refused->getContent());
        self::assertSame(201, $accepted->getStatusCode(), (string) $accepted->getContent());
        self::assertSame([0, 1], [$this->countSettings($this->foreign), $this->countSettings($this->granted)]);
    }

    /**
     * @param callable(int): mixed $reference
     */
    #[DataProvider('waysToNameAModule')]
    public function testASettingIsMovedToAModuleOfTheProfileOnly(callable $reference): void
    {
        $id = $this->row('module_configs', $this->granted);
        $body = ['module' => $reference((int) $this->foreign->getId())];

        $refused = $this->jsonRequest('PATCH', '/api/admin/module_configs/'.$id, $body, $this->authenticateAsAdmin($this->moduleAdmin($this->granted)), 'merge-patch+json');
        self::assertSame(403, $refused->getStatusCode(), (string) $refused->getContent());
        self::assertSame((int) $this->granted->getId(), $this->moduleIdOfSetting($id));

        $admin = $this->moduleAdmin($this->granted);
        $this->grant($admin, $this->foreign);
        $accepted = $this->jsonRequest('PATCH', '/api/admin/module_configs/'.$id, $body, $this->authenticateAsAdmin($admin), 'merge-patch+json');
        self::assertSame(200, $accepted->getStatusCode(), (string) $accepted->getContent());
        self::assertSame((int) $this->foreign->getId(), $this->moduleIdOfSetting($id));
    }

    public function testTheModuleThatWouldBeWrittenIsTheOneChecked(): void
    {
        $token = $this->authenticateAsAdmin($this->moduleAdmin($this->granted));
        $body = $this->newSetting(['@id' => '/api/admin/modules/'.$this->foreign->getId(), 'id' => (int) $this->granted->getId()]);
        $id = $this->row('module_configs', $this->granted);

        $created = $this->jsonRequest('POST', '/api/admin/module_configs', $body, $token);
        $replaced = $this->jsonRequest('PUT', '/api/admin/module_configs/'.$id, $body, $token);

        self::assertSame(
            [403, 403, 0, (int) $this->granted->getId()],
            [$created->getStatusCode(), $replaced->getStatusCode(), $this->countSettings($this->foreign), $this->moduleIdOfSetting($id)],
            $created->getContent().$replaced->getContent(),
        );
    }

    public function testTheModuleNamedInTheBodyDecidesOfACreation(): void
    {
        $token = $this->authenticateAsAdmin($this->moduleAdmin($this->granted));

        $refused = $this->jsonRequest('POST', '/api/admin/module_configs', $this->newSetting('/api/admin/modules/'.$this->foreign->getId()), $token);
        $accepted = $this->jsonRequest('POST', '/api/admin/module_configs', $this->newSetting('/api/admin/modules/'.$this->granted->getId()), $token);
        $superAdministrator = $this->jsonRequest('POST', '/api/admin/module_configs', $this->newSetting('/api/admin/modules/'.$this->foreign->getId()), $this->authenticateAsAdmin());

        self::assertSame(403, $refused->getStatusCode());
        self::assertSame(201, $accepted->getStatusCode(), (string) $accepted->getContent());
        self::assertSame(201, $superAdministrator->getStatusCode(), (string) $superAdministrator->getContent());
    }

    public function testASettingIsMovedOnlyBetweenModulesOfTheProfile(): void
    {
        $id = $this->row('module_configs', $this->granted);
        $body = ['module' => '/api/admin/modules/'.$this->foreign->getId()];

        $refused = $this->jsonRequest('PATCH', '/api/admin/module_configs/'.$id, $body, $this->authenticateAsAdmin($this->moduleAdmin($this->granted)), 'merge-patch+json');
        $superAdministrator = $this->jsonRequest('PATCH', '/api/admin/module_configs/'.$id, $body, $this->authenticateAsAdmin(), 'merge-patch+json');

        self::assertSame(403, $refused->getStatusCode());
        self::assertJsonResponseSuccessful($superAdministrator);
    }

    public function testASettingOfASaleUnitIsCreatedForAModuleOfTheProfileOnly(): void
    {
        $token = $this->authenticateAsAdmin($this->moduleAdmin($this->granted));
        $saleUnit = '/api/admin/sale_units/'.$this->createFixtureFactory()->saleUnit()->getId();

        $refused = $this->jsonRequest('POST', '/api/admin/sale_unit_module_configs', ['saleUnit' => $saleUnit, 'module' => '/api/admin/modules/'.$this->foreign->getId(), 'name' => 'mode', 'value' => 'TEST'], $token);
        $accepted = $this->jsonRequest('POST', '/api/admin/sale_unit_module_configs', ['saleUnit' => $saleUnit, 'module' => '/api/admin/modules/'.$this->granted->getId(), 'name' => 'mode', 'value' => 'TEST'], $token);

        self::assertSame(403, $refused->getStatusCode());
        self::assertSame(201, $accepted->getStatusCode(), (string) $accepted->getContent());
    }

    public function testAnImageIsUploadedForAModuleOfTheProfileOnly(): void
    {
        $token = $this->authenticateAsAdmin($this->moduleAdmin($this->granted));

        $refused = $this->upload($this->foreign, $token);
        self::assertSame(403, $refused->getStatusCode(), (string) $refused->getContent());
        self::assertSame(0, ModuleImageQuery::create()->filterByModuleId($this->foreign->getId())->count($this->getPropelConnection()));

        $accepted = $this->upload($this->granted, $token);
        self::assertSame(201, $accepted->getStatusCode(), (string) $accepted->getContent());
        $this->trackFileForCleanup(THELIA_LOCAL_DIR.'media/images/module/'.$this->decode($accepted)['file']);
    }

    public function testTheFileOfAnImageIsReadByEveryModuleRightAndReplacedWithTheAccessOnTheModule(): void
    {
        $created = $this->decode($this->upload($this->foreign, $this->authenticateAsAdmin()));
        $this->trackFileForCleanup(THELIA_LOCAL_DIR.'media/images/module/'.$created['file']);
        $token = $this->authenticateAsAdmin($this->moduleAdmin($this->granted));
        $path = '/api/admin/module_images/'.$created['id'].'/file';

        self::assertSame(200, $this->jsonRequest('GET', $path, token: $token)->getStatusCode());
        self::assertSame(403, $this->upload($this->foreign, $token, $path)->getStatusCode());
        ModuleImageTableMap::clearInstancePool();
        self::assertSame($created['file'], ModuleImageQuery::create()->findPk($created['id'], $this->getPropelConnection())?->getFile());
    }

    public function testTheSettingsListsHoldTheModulesOfTheProfile(): void
    {
        foreach (['module_configs', 'sale_unit_module_configs'] as $collection) {
            $own = $this->row($collection, $this->granted);
            $other = $this->row($collection, $this->foreign);
            $path = '/api/admin/'.$collection.'?itemsPerPage=100&id[]='.$own.'&id[]='.$other;

            self::assertSame([$own], $this->ids($this->jsonRequest('GET', $path, token: $this->authenticateAsAdmin($this->moduleAdmin($this->granted)))));
            self::assertSame([], $this->ids($this->jsonRequest('GET', $path, token: $this->authenticateAsAdmin($this->moduleAdmin()))));
            self::assertEqualsCanonicalizing([$own, $other], $this->ids($this->jsonRequest('GET', $path, token: $this->authenticateAsAdmin())));

            $asked = '/api/admin/'.$collection.'?module.id='.$this->foreign->getId();
            self::assertSame([], $this->ids($this->jsonRequest('GET', $asked, token: $this->authenticateAsAdmin($this->moduleAdmin($this->granted)))));
        }
    }

    public function testTheListOfTheModulesStaysWhole(): void
    {
        $path = '/api/admin/modules?id[]='.$this->granted->getId().'&id[]='.$this->foreign->getId();

        self::assertCount(2, $this->ids($this->jsonRequest('GET', $path, token: $this->authenticateAsAdmin($this->moduleAdmin($this->granted)))));
    }

    /**
     * @param list<string> $accesses
     */
    private function moduleAdmin(?Module $module = null, array $accesses = self::ALL_ACCESSES): Admin
    {
        $admin = $this->createFixtureFactory()->restrictedAdmin([AdminResources::MODULE => self::ALL_ACCESSES]);

        if (null !== $module) {
            $this->grant($admin, $module, $accesses);
        }

        return $admin;
    }

    /**
     * @param list<string> $accesses
     */
    private function grant(Admin $admin, Module $module, array $accesses = self::ALL_ACCESSES): void
    {
        $access = new AccessManager(0);
        $access->build($accesses);

        (new ProfileModule())
            ->setProfileId($admin->getProfileId())
            ->setModuleId($module->getId())
            ->setAccess($access->getAccessValue())
            ->save($this->getPropelConnection());
    }

    private function moduleIdOfSetting(int $id): int
    {
        ModuleConfigTableMap::clearInstancePool();

        return (int) ModuleConfigQuery::create()->findPk($id, $this->getPropelConnection())?->getModuleId();
    }

    private function module(string $code): Module
    {
        return ModuleQuery::create()->findOneByCode($code, $this->getPropelConnection())
            ?? throw new \RuntimeException(\sprintf('The module %s is not installed: run bin/test-prepare.', $code));
    }

    private function row(string $collection, Module $module): int
    {
        if ('modules' === $collection) {
            return (int) $module->getId();
        }

        if ('module_configs' === $collection) {
            $row = (new ModuleConfig())->setModuleId($module->getId())->setName('access_probe')->setLocale('en_US')->setValue('stored');
        } elseif ('module_images' === $collection) {
            $row = (new ModuleImage())->setModuleId($module->getId())->setFile('access-probe.png')->setVisible(1)->setPosition(1);
        } else {
            $row = (new SaleUnitModuleConfig())->setSaleUnitId($this->createFixtureFactory()->saleUnit()->getId())->setModuleId($module->getId())->setName('access_probe')->setValue('stored');
        }

        $row->save($this->getPropelConnection());
        ModuleConfigTableMap::clearInstancePool();
        ModuleImageTableMap::clearInstancePool();
        SaleUnitModuleConfigTableMap::clearInstancePool();

        return (int) $row->getId();
    }

    private function update(string $collection, string $path, string $token): Response
    {
        return match ($collection) {
            'modules' => $this->jsonRequest('PUT', $path, ['i18ns' => ['en_US' => ['title' => 'Changed']]], $token),
            'module_configs' => $this->jsonRequest('PATCH', $path, ['i18ns' => ['en_US' => ['value' => 'changed']]], $token, 'merge-patch+json'),
            'module_images' => $this->jsonRequest('PATCH', $path, ['visible' => false], $token, 'merge-patch+json'),
            default => $this->jsonRequest('PATCH', $path, ['value' => 'changed'], $token, 'merge-patch+json'),
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function newSetting(mixed $module): array
    {
        return ['module' => $module, 'name' => 'created_probe', 'i18ns' => ['en_US' => ['value' => 'created']]];
    }

    private function countSettings(Module $module): int
    {
        return ModuleConfigQuery::create()->filterByModuleId($module->getId())->filterByName('created_probe')->count($this->getPropelConnection());
    }

    private function storedValue(int $id): ?string
    {
        ModuleConfigTableMap::clearInstancePool();

        return ModuleConfigQuery::create()->findPk($id, $this->getPropelConnection())?->setLocale('en_US')->getValue();
    }

    private function upload(Module $module, string $token, string $path = '/api/admin/module_images'): Response
    {
        $this->client->request(
            'POST',
            $path,
            parameters: ['module' => (string) $module->getId()],
            files: ['fileToUpload' => $this->createUploadedFile($this->createTestPng(), 'access.png', 'image/png')],
            server: [
                'CONTENT_TYPE' => 'multipart/form-data',
                'HTTP_ACCEPT' => 'application/ld+json',
                'HTTP_AUTHORIZATION' => 'Bearer '.$token,
            ],
        );

        return $this->client->getResponse();
    }

    /**
     * @return list<int>
     */
    private function ids(Response $response): array
    {
        self::assertJsonResponseSuccessful($response);

        return array_column($this->decode($response)['hydra:member'], 'id');
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(Response $response): array
    {
        return json_decode((string) $response->getContent(), true, flags: \JSON_THROW_ON_ERROR);
    }
}
