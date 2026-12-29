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

namespace Thelia\Tests\Integration\Core\Security;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\ErrorHandler\ErrorRenderer\HtmlErrorRenderer;
use Thelia\Command\SecretsEncryptCommand;
use Thelia\Core\Security\Encryption\EncryptionKeyException;
use Thelia\Core\Security\Encryption\SecretCipher;
use Thelia\Core\Security\Encryption\SecretDecryptionException;
use Thelia\Core\Security\Encryption\StoredSecret;
use Thelia\Model\Admin;
use Thelia\Model\AdminTwoFactor;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Map\AdminTwoFactorTableMap;
use Thelia\Model\Map\WebhookSubscriptionTableMap;
use Thelia\Model\Module;
use Thelia\Model\ModuleConfigQuery;
use Thelia\Model\SaleUnit;
use Thelia\Model\WebhookSubscription;
use Thelia\Model\WebhookSubscriptionQuery;
use Thelia\Module\BaseModule;
use Thelia\Module\ModuleSecretSettings;
use Thelia\Test\IntegrationTestCase;
use Thelia\Tests\Support\Module\SecretKeeperProbe;

/**
 * A read of the database (a leaked backup) gives none of the secrets the shop keeps: the
 * API keys a module declares, the SMTP password, the TOTP secret of the administrators and
 * the signing secret of the webhooks are stored encrypted with THELIA_ENCRYPTION_KEY, and
 * read in clear by the code that uses them, which does not change.
 */
final class EncryptedSecretsTest extends IntegrationTestCase
{
    private const API_KEY = 'sk_live_51HxYzAbCdEfGhIjKlMnOp';

    protected function setUp(): void
    {
        parent::setUp();

        // The id of a module code is memoised: the probe module is a new row in each test.
        (new \ReflectionProperty(BaseModule::class, 'moduleIds'))->setValue(null, []);
        ModuleSecretSettings::reset();
    }

    protected function tearDown(): void
    {
        StoredSecret::useCipher(static fn (): SecretCipher => static::getContainer()->get(SecretCipher::class));
        (new \ReflectionProperty(BaseModule::class, 'moduleIds'))->setValue(null, []);
        ModuleConfigQuery::resetConfigCache();
        ConfigQuery::resetCache();

        parent::tearDown();
    }

    public function testASecretSettingOfAModuleIsStoredEncryptedAndReadInClearByTheModule(): void
    {
        $this->probeModule();

        SecretKeeperProbe::setConfigValue('api_key', self::API_KEY);
        SecretKeeperProbe::setConfigValue('mode', 'PRODUCTION');

        $stored = $this->storedModuleValue('api_key');
        self::assertTrue(SecretCipher::isEncrypted($stored));
        self::assertStringNotContainsString(self::API_KEY, (string) $stored);
        self::assertSame('PRODUCTION', $this->storedModuleValue('mode'), 'A setting the module does not declare stays in clear.');

        ModuleConfigQuery::resetConfigCache();
        self::assertSame(self::API_KEY, SecretKeeperProbe::getConfigValue('api_key'));
        self::assertSame('PRODUCTION', SecretKeeperProbe::getConfigValue('mode'));
    }

    public function testASecretStoredInClearByAPreviousVersionIsReadThenEncryptedWhenSavedAgain(): void
    {
        $module = $this->probeModule();
        $this->getPropelConnection()->exec(\sprintf(
            "INSERT INTO `module_config` (`module_id`, `name`) VALUES (%d, 'api_key')",
            $module->getId(),
        ));
        $this->getPropelConnection()->exec(\sprintf(
            "INSERT INTO `module_config_i18n` (`id`, `locale`, `value`) VALUES (LAST_INSERT_ID(), 'en_US', '%s')",
            self::API_KEY,
        ));
        ModuleConfigQuery::resetConfigCache();

        self::assertSame(self::API_KEY, SecretKeeperProbe::getConfigValue('api_key'));

        SecretKeeperProbe::setConfigValue('api_key', 'sk_live_new');

        self::assertTrue(SecretCipher::isEncrypted($this->storedModuleValue('api_key')));
        self::assertSame('sk_live_new', SecretKeeperProbe::getConfigValue('api_key'));
    }

    public function testASecretValueOfASaleUnitIsStoredEncrypted(): void
    {
        $this->probeModule();
        $saleUnit = $this->createFixtureFactory()->saleUnit();

        SecretKeeperProbe::setConfigValueForSaleUnit($saleUnit->getId(), 'webhook_password', 'unit-password', secret: true);
        SecretKeeperProbe::setConfigValueForSaleUnit($saleUnit->getId(), 'api_key', 'unit-key');
        SecretKeeperProbe::setConfigValueForSaleUnit($saleUnit->getId(), 'mode', 'TEST');

        $stored = $this->storedSaleUnitValues($saleUnit);
        self::assertTrue(SecretCipher::isEncrypted($stored['webhook_password']), 'A value marked secret is encrypted.');
        self::assertTrue(SecretCipher::isEncrypted($stored['api_key']), 'A setting the module declares is encrypted.');
        self::assertSame('TEST', $stored['mode']);

        ModuleConfigQuery::resetConfigCache();
        self::assertSame('unit-password', SecretKeeperProbe::getConfigValueForSaleUnit($saleUnit->getId(), 'webhook_password'));
        self::assertSame('unit-key', SecretKeeperProbe::getConfigValueForSaleUnit($saleUnit->getId(), 'api_key'));
    }

    public function testTheSmtpPasswordIsStoredEncryptedAndTheSharedCacheHoldsItEncrypted(): void
    {
        ConfigQuery::write('smtp.password', 'smtp-secret');
        ConfigQuery::write('smtp.username', 'mailer');

        $stored = $this->getPropelConnection()->query("SELECT `value` FROM `config` WHERE `name` = 'smtp.password'")->fetchColumn();
        self::assertTrue(SecretCipher::isEncrypted($stored));
        self::assertTrue(SecretCipher::isEncrypted(ConfigQuery::findAllAsMap()['smtp.password']), 'The snapshot shared by the processes keeps the value encrypted.');

        ConfigQuery::resetCache();
        self::assertSame('smtp-secret', ConfigQuery::getSmtpPassword());
        self::assertSame('mailer', ConfigQuery::getSmtpUsername());
        self::assertSame('smtp-secret', ConfigQuery::create()->findOneByName('smtp.password')?->getValue());
    }

    public function testTheTotpSecretAndTheWebhookSecretAreStoredEncrypted(): void
    {
        $admin = $this->createFixtureFactory()->admin();
        (new AdminTwoFactor())->setAdminId($admin->getId())->setSecret('JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP')->save();
        $webhook = (new WebhookSubscription())
            ->setTitle('ERP')
            ->setUrl('https://erp.example/hook')
            ->setSecret(str_repeat('ab', 32))
            ->setEvents('[]')
            ->setPayloadMode('full')
            ->setStatus('active');
        $webhook->save();

        $connection = $this->getPropelConnection();
        self::assertTrue(SecretCipher::isEncrypted($connection->query(\sprintf('SELECT `secret` FROM `admin_two_factor` WHERE `admin_id` = %d', $admin->getId()))->fetchColumn()));
        self::assertTrue(SecretCipher::isEncrypted($connection->query(\sprintf('SELECT `secret` FROM `webhook_subscription` WHERE `id` = %d', $webhook->getId()))->fetchColumn()));

        AdminTwoFactorTableMap::clearInstancePool();
        WebhookSubscriptionTableMap::clearInstancePool();
        self::assertSame('JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP', $this->twoFactorOf($admin)->getSecret());
        self::assertSame(str_repeat('ab', 32), WebhookSubscriptionQuery::create()->findPk($webhook->getId())?->getSecret());
    }

    public function testWithoutAKeyASecretIsRefusedAndAValueInClearIsStillRead(): void
    {
        $this->probeModule();
        SecretKeeperProbe::setConfigValue('mode', 'PRODUCTION');
        StoredSecret::useCipher(static fn (): SecretCipher => new SecretCipher(null));

        SecretKeeperProbe::setConfigValue('label', 'still written');
        ModuleConfigQuery::resetConfigCache();
        self::assertSame('PRODUCTION', SecretKeeperProbe::getConfigValue('mode'));

        $this->expectException(EncryptionKeyException::class);
        SecretKeeperProbe::setConfigValue('api_key', self::API_KEY);
    }

    public function testASecretEncryptedWithALostKeyIsAnErrorNotAnEmptySetting(): void
    {
        $this->probeModule();
        SecretKeeperProbe::setConfigValue('api_key', self::API_KEY);
        StoredSecret::useCipher(static fn (): SecretCipher => new SecretCipher(SecretCipher::generateKey()));
        ModuleConfigQuery::resetConfigCache();

        $this->expectException(SecretDecryptionException::class);
        SecretKeeperProbe::getConfigValue('api_key');
    }

    public function testTheDebugErrorPageOfAnUndecryptableSecretShowsNeitherTheSecretNorAKey(): void
    {
        $previousKey = SecretCipher::generateKey();
        $previous = new SecretCipher($previousKey);
        StoredSecret::useCipher(static fn (): SecretCipher => $previous);
        ConfigQuery::write('smtp.password', 'smtp-secret-for-the-error-page');
        $stored = (string) $this->getPropelConnection()->query("SELECT `value` FROM `config` WHERE `name` = 'smtp.password'")->fetchColumn();

        $currentKey = SecretCipher::generateKey();
        $current = new SecretCipher($currentKey);
        StoredSecret::useCipher(static fn (): SecretCipher => $current);
        ConfigQuery::resetCache();

        // A development setup keeps the arguments of each call in the trace the debug page shows.
        $ignoreArguments = ini_set('zend.exception_ignore_args', '0');

        $exception = null;

        try {
            ConfigQuery::getSmtpPassword();
        } catch (SecretDecryptionException $thrown) {
            $exception = $thrown;
        } finally {
            ini_set('zend.exception_ignore_args', false === $ignoreArguments ? '1' : $ignoreArguments);
        }

        self::assertNotNull($exception, 'A secret encrypted with another key must not be read.');
        $page = (new HtmlErrorRenderer(true))->render($exception)->getAsString();

        self::assertStringContainsString('SecretDecryptionException', $page);
        foreach (['the secret' => 'smtp-secret-for-the-error-page', 'the stored value' => $stored, 'the previous key' => $previousKey, 'the configured key' => $currentKey] as $what => $value) {
            self::assertStringNotContainsString($value, $page, \sprintf('The debug error page shows %s.', $what));
            self::assertStringNotContainsString(htmlspecialchars($value, \ENT_QUOTES), $page, \sprintf('The debug error page shows %s.', $what));
        }
    }

    public function testTheCommandEncryptsTheSecretsLeftInClearAndADryRunWritesNothing(): void
    {
        $this->probeModule();
        ConfigQuery::write('smtp.password', 'smtp-secret');
        $this->getPropelConnection()->exec("UPDATE `config` SET `value` = 'smtp-secret' WHERE `name` = 'smtp.password'");

        $dryRun = $this->runEncryptCommand(static::getContainer()->get(SecretCipher::class), ['--dry-run' => true]);
        self::assertSame(Command::SUCCESS, $dryRun->getStatusCode());
        self::assertStringContainsString('Dry run', $dryRun->getDisplay());
        self::assertSame('smtp-secret', $this->getPropelConnection()->query("SELECT `value` FROM `config` WHERE `name` = 'smtp.password'")->fetchColumn());

        $run = $this->runEncryptCommand(static::getContainer()->get(SecretCipher::class));
        self::assertSame(Command::SUCCESS, $run->getStatusCode());
        $stored = $this->getPropelConnection()->query("SELECT `value` FROM `config` WHERE `name` = 'smtp.password'")->fetchColumn();
        self::assertTrue(SecretCipher::isEncrypted($stored));
        self::assertStringNotContainsString('smtp-secret', $run->getDisplay());

        $again = $this->runEncryptCommand(static::getContainer()->get(SecretCipher::class));
        self::assertSame(Command::SUCCESS, $again->getStatusCode());
        self::assertSame($stored, $this->getPropelConnection()->query("SELECT `value` FROM `config` WHERE `name` = 'smtp.password'")->fetchColumn(), 'A value already under the current key is left alone: a stopped run resumes.');
    }

    public function testAfterAKeyChangeTheCommandReEncryptsWithTheNewKeyAndTheSecretsStayUsable(): void
    {
        $this->probeModule();
        $previousKey = SecretCipher::generateKey();
        $previous = new SecretCipher($previousKey);
        StoredSecret::useCipher(static fn (): SecretCipher => $previous);
        SecretKeeperProbe::setConfigValue('api_key', self::API_KEY);
        ConfigQuery::write('smtp.password', 'smtp-secret');

        $current = new SecretCipher(SecretCipher::generateKey());
        StoredSecret::useCipher(static fn (): SecretCipher => $current);

        $withoutPreviousKey = $this->runEncryptCommand($current);
        self::assertSame(Command::FAILURE, $withoutPreviousKey->getStatusCode(), 'Without the previous key, nothing can be read: the command says so.');
        self::assertStringNotContainsString(self::API_KEY, $withoutPreviousKey->getDisplay());

        $_SERVER[SecretsEncryptCommand::PREVIOUS_KEY_VARIABLE] = $previousKey;

        try {
            $run = $this->runEncryptCommand($current);
        } finally {
            unset($_SERVER[SecretsEncryptCommand::PREVIOUS_KEY_VARIABLE]);
        }

        self::assertSame(Command::SUCCESS, $run->getStatusCode(), $run->getDisplay());
        self::assertStringNotContainsString($previousKey, $run->getDisplay());
        self::assertSame($current->keyId(), SecretCipher::keyIdOf($this->storedModuleValue('api_key')));

        ModuleConfigQuery::resetConfigCache();
        ConfigQuery::resetCache();
        self::assertSame(self::API_KEY, SecretKeeperProbe::getConfigValue('api_key'));
        self::assertSame('smtp-secret', ConfigQuery::getSmtpPassword());
    }

    private function probeModule(): Module
    {
        $module = (new Module())
            ->setCode('SecretKeeperProbe')
            ->setType(BaseModule::CLASSIC_MODULE_TYPE)
            ->setActivate(BaseModule::IS_ACTIVATED)
            ->setPosition(1)
            ->setFullNamespace(SecretKeeperProbe::class);
        $module->save();

        ModuleConfigQuery::resetConfigCache();

        return $module;
    }

    private function storedModuleValue(string $name): ?string
    {
        $value = $this->getPropelConnection()->query(\sprintf(
            "SELECT `i18n`.`value` FROM `module_config` `config` JOIN `module_config_i18n` `i18n` ON `i18n`.`id` = `config`.`id` WHERE `config`.`module_id` = %d AND `config`.`name` = '%s'",
            SecretKeeperProbe::getModuleId(),
            $name,
        ))->fetchColumn();

        return false === $value ? null : $value;
    }

    /**
     * @return array<string, string|null>
     */
    private function storedSaleUnitValues(SaleUnit $saleUnit): array
    {
        return $this->getPropelConnection()->query(\sprintf(
            'SELECT `name`, `value` FROM `sale_unit_module_config` WHERE `sale_unit_id` = %d AND `module_id` = %d',
            $saleUnit->getId(),
            SecretKeeperProbe::getModuleId(),
        ))->fetchAll(\PDO::FETCH_KEY_PAIR);
    }

    private function twoFactorOf(Admin $admin): AdminTwoFactor
    {
        $twoFactor = \Thelia\Model\AdminTwoFactorQuery::create()->findPk($admin->getId());
        self::assertNotNull($twoFactor);

        return $twoFactor;
    }

    public function testAKeyInTheWrongFormatIsNotReportedAsMissing(): void
    {
        $run = $this->runEncryptCommand(new SecretCipher(str_repeat('ab', 32)));

        self::assertSame(Command::FAILURE, $run->getStatusCode());
        self::assertStringContainsString('is not a key', preg_replace('/\s+/', ' ', $run->getDisplay()) ?? '');
    }

    /**
     * @param array<string, mixed> $options
     */
    private function runEncryptCommand(SecretCipher $cipher, array $options = []): CommandTester
    {
        $tester = new CommandTester(new SecretsEncryptCommand($cipher));
        $tester->execute($options);

        return $tester;
    }
}
