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

use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\HelperSet;
use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;
use Thelia\Command\Install;
use Thelia\Core\Install\Database;
use Thelia\Install\Standalone\ModuleRegistrationStep;
use Thelia\Tests\Support\Install\UserWithoutTriggerPrivilege;

/**
 * `thelia:install` erases the database it installs into and seeds a shop in English, like
 * `bin/install`: it stops before erasing the customers of a real shop, and takes the
 * language of the shop.
 */
final class InstallShopDataTest extends TestCase
{
    private string $database;
    private \PDO $pdo;
    private ?CommandTester $tester = null;

    protected function setUp(): void
    {
        $this->database = 'thelia_install_'.bin2hex(random_bytes(4));
        $this->pdo = new \PDO(
            \sprintf('mysql:host=%s;port=%s;charset=utf8mb4', $_SERVER['DATABASE_HOST'], $_SERVER['DATABASE_PORT'] ?? '3306'),
            (string) $_SERVER['DATABASE_USER'],
            (string) $_SERVER['DATABASE_PASSWORD'],
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
        $this->pdo->exec("CREATE DATABASE `{$this->database}`");
        $this->pdo->exec("CREATE TABLE `{$this->database}`.`customer` (`id` INT AUTO_INCREMENT PRIMARY KEY, `email` VARCHAR(255))");
        $this->pdo->exec("INSERT INTO `{$this->database}`.`customer` (`email`) VALUES ('jane@acme-shop.fr')");
    }

    protected function tearDown(): void
    {
        $this->pdo->exec("DROP DATABASE IF EXISTS `{$this->database}`");
    }

    public function testADatabaseHoldingTheCustomersOfAShopIsNotErased(): void
    {
        $tester = $this->install();

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('--erase-existing-data', $tester->getDisplay());
        self::assertStringNotContainsString('Creating Thelia database', $tester->getDisplay());
        self::assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM `{$this->database}`.`customer`")->fetchColumn());
    }

    public function testTheCustomersAreErasedOnExplicitRequest(): void
    {
        $this->expectExceptionMessage('past the schema');

        $this->install(['--erase-existing-data' => true]);
    }

    public function testTheShopIsInstalledInTheLanguageAskedFor(): void
    {
        $this->pdo->exec("DELETE FROM `{$this->database}`.`customer`");

        try {
            $this->install(['--default_language' => 'fr']);
        } catch (\LogicException) {
        }

        self::assertSame(
            ['fr_FR'],
            $this->pdo->query("SELECT `locale` FROM `{$this->database}`.`lang` WHERE `by_default` = 1")->fetchAll(\PDO::FETCH_COLUMN),
        );
    }

    public function testAUserWithoutTheTriggerPrivilegeInstallsTheWholeSchemaAndIsToldWhatIsMissing(): void
    {
        $this->pdo->exec("DELETE FROM `{$this->database}`.`customer`");
        $user = new UserWithoutTriggerPrivilege($this->pdo, $this->database);

        try {
            $this->install(['--database_username' => $user->name, '--database_password' => $user->password]);
        } catch (\LogicException) {
        } finally {
            $user->drop();
        }

        self::assertStringContainsString('The trigger remove_free_text_feature_av could not be created', (string) $this->tester?->getDisplay());
        self::assertGreaterThan(0, (int) $this->pdo->query("SELECT COUNT(*) FROM `{$this->database}`.`customer_title`")->fetchColumn());
    }

    public function testAnUnknownLanguageStopsTheInstall(): void
    {
        $tester = $this->install(['--default_language' => 'xx']);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('--default_language must be one of', $tester->getDisplay());
    }

    /**
     * @param array<string, mixed> $options
     */
    private function install(array $options = []): CommandTester
    {
        // The test shop is installed: the permission check refuses a second install. The run
        // stops once the schema is applied, before anything is written in the project.
        $install = new class('test', new ModuleRegistrationStep([])) extends Install {
            protected function checkPermission(OutputInterface $output): void
            {
            }

            protected function manageSecret(Database $database): void
            {
                throw new \LogicException('past the schema');
            }
        };

        $install->setHelperSet(new HelperSet([new QuestionHelper()]));
        $this->tester = $tester = new CommandTester($install);
        $tester->execute($options + [
            '--database_host' => $_SERVER['DATABASE_HOST'],
            '--database_port' => $_SERVER['DATABASE_PORT'] ?? '3306',
            '--database_username' => $_SERVER['DATABASE_USER'],
            '--database_password' => $_SERVER['DATABASE_PASSWORD'],
            '--database_name' => $this->database,
        ], ['interactive' => false]);

        return $tester;
    }
}
