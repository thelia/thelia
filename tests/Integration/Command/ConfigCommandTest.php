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

namespace Thelia\Tests\Integration\Command;

use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Thelia\Core\Security\Encryption\SecretCipher;
use Thelia\Core\Security\Encryption\StoredSecret;
use Thelia\Model\ConfigQuery;
use Thelia\Test\IntegrationTestCase;

final class ConfigCommandTest extends IntegrationTestCase
{
    public function testListDisplaysConfigVariables(): void
    {
        $tester = new CommandTester(
            (new Application(self::$kernel))->find('thelia:config'),
        );
        $tester->execute(['COMMAND' => 'list']);

        self::assertSame(0, $tester->getStatusCode());

        $output = $tester->getDisplay();
        self::assertStringContainsString('Name', $output);
        self::assertStringContainsString('store_name', $output);
    }

    public function testListNeverShowsASecretAndSurvivesOneItCannotRead(): void
    {
        ConfigQuery::setSmtpPassword('smtp-secret-value');
        ConfigQuery::write('test_plain_var', 'plain-value');

        $shown = $this->configOutput('list');
        self::assertStringNotContainsString('smtp-secret-value', $shown);
        self::assertStringContainsString('plain-value', $shown);
        self::assertStringNotContainsString('smtp-secret-value', $this->configOutput('get', 'smtp.password'));

        StoredSecret::useCipher(static fn (): SecretCipher => new SecretCipher(SecretCipher::generateKey()));

        try {
            self::assertStringContainsString('plain-value', $this->configOutput('list'));
            self::assertStringContainsString('smtp.password', $this->configOutput('get', 'smtp.password'));
        } finally {
            StoredSecret::useCipher(static fn (): SecretCipher => static::getContainer()->get(SecretCipher::class));
        }
    }

    public function testSetCreatesNewVariable(): void
    {
        $tester = new CommandTester(
            (new Application(self::$kernel))->find('thelia:config'),
        );
        $tester->execute([
            'COMMAND' => 'set',
            'name' => 'test_config_var',
            'value' => 'hello_world',
        ]);

        self::assertSame(0, $tester->getStatusCode());
        self::assertSame('hello_world', ConfigQuery::read('test_config_var'));
    }

    public function testGetDisplaysExistingVariable(): void
    {
        ConfigQuery::write('test_get_var', 'get_value');

        $tester = new CommandTester(
            (new Application(self::$kernel))->find('thelia:config'),
        );
        $tester->execute([
            'COMMAND' => 'get',
            'name' => 'test_get_var',
        ]);

        self::assertSame(0, $tester->getStatusCode());
        self::assertStringContainsString('get_value', $tester->getDisplay());
    }

    public function testGetDisplaysErrorForUnknownVariable(): void
    {
        $tester = new CommandTester(
            (new Application(self::$kernel))->find('thelia:config'),
        );
        $tester->execute([
            'COMMAND' => 'get',
            'name' => 'this_does_not_exist',
        ]);

        self::assertSame(0, $tester->getStatusCode());
        self::assertStringContainsString('Unknown variable', $tester->getDisplay());
    }

    public function testDeleteRemovesVariable(): void
    {
        ConfigQuery::write('test_delete_var', 'to_delete');
        self::assertNotNull(ConfigQuery::read('test_delete_var'));

        $tester = new CommandTester(
            (new Application(self::$kernel))->find('thelia:config'),
        );
        $tester->execute([
            'COMMAND' => 'delete',
            'name' => 'test_delete_var',
        ]);

        self::assertSame(0, $tester->getStatusCode());
        self::assertNull(ConfigQuery::read('test_delete_var'));
    }

    private function configOutput(string $command, ?string $name = null): string
    {
        $tester = new CommandTester((new Application(self::$kernel))->find('thelia:config'));
        $tester->execute(array_filter(['COMMAND' => $command, 'name' => $name]));
        self::assertSame(0, $tester->getStatusCode());

        return $tester->getDisplay();
    }
}
