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

use Symfony\Component\HttpFoundation\Response;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Module;
use Thelia\Model\ModuleConfigQuery;
use Thelia\Module\BaseModule;
use Thelia\Module\ModuleSecretSettings;
use Thelia\Test\ApiTestCase;
use Thelia\Tests\Support\Module\SecretKeeperProbe;

/**
 * The admin API writes the secret settings, never reads them back: an API key a module
 * declares, and the SMTP password of the shop.
 */
final class SecretSettingsApiTest extends ApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        (new \ReflectionProperty(BaseModule::class, 'moduleIds'))->setValue(null, []);
        ModuleSecretSettings::reset();
    }

    protected function tearDown(): void
    {
        (new \ReflectionProperty(BaseModule::class, 'moduleIds'))->setValue(null, []);
        ModuleConfigQuery::resetConfigCache();
        ConfigQuery::resetCache();

        parent::tearDown();
    }

    public function testTheApiKeyOfAModuleIsNeverReadBackAndAnotherSettingIs(): void
    {
        $module = (new Module())
            ->setCode('SecretKeeperProbe')
            ->setType(BaseModule::CLASSIC_MODULE_TYPE)
            ->setActivate(BaseModule::IS_ACTIVATED)
            ->setPosition(1)
            ->setFullNamespace(SecretKeeperProbe::class);
        $module->save($this->getPropelConnection());
        SecretKeeperProbe::setConfigValue('api_key', 'sk_live_api_secret', 'en_US');
        SecretKeeperProbe::setConfigValue('mode', 'PRODUCTION', 'en_US');

        $token = $this->authenticateAsAdmin();
        $collection = $this->jsonRequest('GET', '/api/admin/module_configs?module.id='.$module->getId(), token: $token);

        self::assertJsonResponseSuccessful($collection);
        self::assertStringNotContainsString('sk_live_api_secret', (string) $collection->getContent());
        self::assertStringNotContainsString('thelia:enc:', (string) $collection->getContent());
        self::assertStringContainsString('PRODUCTION', (string) $collection->getContent());

        $keyId = ModuleConfigQuery::create()->filterByModuleId($module->getId())->findOneByName('api_key')?->getId();
        $renamed = $this->jsonRequest('PATCH', '/api/admin/module_configs/'.$keyId, ['i18ns' => ['en_US' => ['value' => null]]], $token, 'merge-patch+json');
        self::assertJsonResponseSuccessful($renamed);
        ModuleConfigQuery::resetConfigCache();
        self::assertSame('sk_live_api_secret', SecretKeeperProbe::getConfigValue('api_key', null, 'en_US'), 'Sending back no value must not blank the key.');

        $replaced = $this->jsonRequest('PATCH', '/api/admin/module_configs/'.$keyId, ['i18ns' => ['en_US' => ['value' => 'sk_live_replaced']]], $token, 'merge-patch+json');
        self::assertJsonResponseSuccessful($replaced);
        self::assertStringNotContainsString('sk_live_replaced', (string) $replaced->getContent());
        ModuleConfigQuery::resetConfigCache();
        self::assertSame('sk_live_replaced', SecretKeeperProbe::getConfigValue('api_key', null, 'en_US'));
    }

    public function testTheSmtpPasswordIsNeverReadBackAndAnEmptyWriteKeepsIt(): void
    {
        ConfigQuery::write('smtp.password', 'smtp-api-secret');
        $id = ConfigQuery::create()->findOneByName('smtp.password')?->getId();
        $token = $this->authenticateAsAdmin();

        $read = $this->jsonRequest('GET', '/api/admin/configs/'.$id, token: $token);
        self::assertJsonResponseSuccessful($read);
        self::assertStringNotContainsString('smtp-api-secret', (string) $read->getContent());
        self::assertStringNotContainsString('thelia:enc:', (string) $read->getContent());
        self::assertSame('', $this->decode($read)['value'] ?? '');

        $unchanged = $this->jsonRequest('PATCH', '/api/admin/configs/'.$id, ['value' => ''], $token, 'merge-patch+json');
        self::assertJsonResponseSuccessful($unchanged);
        ConfigQuery::resetCache();
        self::assertSame('smtp-api-secret', ConfigQuery::getSmtpPassword(), 'Sending back the empty value read must not blank the password.');

        $replaced = $this->jsonRequest('PATCH', '/api/admin/configs/'.$id, ['value' => 'smtp-new-secret'], $token, 'merge-patch+json');
        self::assertJsonResponseSuccessful($replaced);
        self::assertStringNotContainsString('smtp-new-secret', (string) $replaced->getContent());
        ConfigQuery::resetCache();
        self::assertSame('smtp-new-secret', ConfigQuery::getSmtpPassword());
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(Response $response): array
    {
        return json_decode((string) $response->getContent(), true, flags: \JSON_THROW_ON_ERROR);
    }
}
