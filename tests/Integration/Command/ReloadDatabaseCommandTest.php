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

use Propel\Runtime\Connection\ConnectionManagerSingle;
use Propel\Runtime\Connection\ConnectionWrapper;
use Propel\Runtime\Connection\PdoConnection;
use Propel\Runtime\Propel;
use Propel\Runtime\ServiceContainer\StandardServiceContainer;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Thelia\Command\ReloadDatabaseCommand;
use Thelia\Model\Map\ProductTableMap;
use Thelia\Test\IntegrationTestCase;
use Thelia\Tests\Support\Install\UserWithoutTriggerPrivilege;

/**
 * `thelia:dev:reloadDB` rebuilds the whole database, on a database of its own here, for a user
 * who may not create the trigger of the schema too.
 */
final class ReloadDatabaseCommandTest extends IntegrationTestCase
{
    protected bool $useTransaction = false;

    private string $database;
    private \PDO $pdo;

    protected function setUp(): void
    {
        parent::setUp();

        $this->database = 'thelia_reload_'.bin2hex(random_bytes(4));
        $this->pdo = new \PDO($this->dsn(), (string) $_SERVER['DATABASE_USER'], (string) $_SERVER['DATABASE_PASSWORD'], [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        $this->pdo->exec("CREATE DATABASE `{$this->database}` CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci");
    }

    protected function tearDown(): void
    {
        $this->pdo->exec("DROP DATABASE IF EXISTS `{$this->database}`");

        parent::tearDown();
    }

    public function testTheDatabaseIsReloadedWithItsTrigger(): void
    {
        $tester = $this->reloadAs((string) $_SERVER['DATABASE_USER'], (string) $_SERVER['DATABASE_PASSWORD']);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertStringNotContainsString('could not be created', $tester->getDisplay());
        self::assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = '{$this->database}'")->fetchColumn());
        self::assertGreaterThan(0, (int) $this->pdo->query("SELECT COUNT(*) FROM `{$this->database}`.`customer_title`")->fetchColumn());
    }

    public function testAUserWithoutTheTriggerPrivilegeReloadsTheRestAndIsToldWhatIsMissing(): void
    {
        $user = new UserWithoutTriggerPrivilege($this->pdo, $this->database);

        try {
            $tester = $this->reloadAs($user->name, $user->password);
        } finally {
            $user->drop();
        }

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertStringContainsString('The trigger remove_free_text_feature_av could not be created', $tester->getDisplay());
        self::assertGreaterThan(0, (int) $this->pdo->query("SELECT COUNT(*) FROM `{$this->database}`.`customer_title`")->fetchColumn());
    }

    private function reloadAs(string $user, string $password): CommandTester
    {
        $container = Propel::getServiceContainer();
        self::assertInstanceOf(StandardServiceContainer::class, $container);
        $shop = $container->getConnectionManager(ProductTableMap::DATABASE_NAME);
        $scratch = new ConnectionManagerSingle(ProductTableMap::DATABASE_NAME);
        $scratch->setConnection(new ConnectionWrapper(new PdoConnection($this->dsn().';dbname='.$this->database, $user, $password)));
        $tester = new CommandTester(new ReloadDatabaseCommand());

        $container->setConnectionManager($scratch);

        try {
            $tester->execute(['--force' => true]);
        } finally {
            $container->setConnectionManager($shop);
        }

        return $tester;
    }

    private function dsn(): string
    {
        return \sprintf('mysql:host=%s;port=%s;charset=utf8mb4', $_SERVER['DATABASE_HOST'], $_SERVER['DATABASE_PORT'] ?? '3306');
    }
}
