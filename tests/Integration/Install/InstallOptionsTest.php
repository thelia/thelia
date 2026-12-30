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

namespace Thelia\Tests\Integration\Install;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;
use Thelia\Core\Install\Database;
use Thelia\Install\Standalone\DatabaseSetup;
use Thelia\Tests\Support\Install\UserWithoutTriggerPrivilege;

/**
 * `bin/install` erases the database it installs into, and seeds a shop in English. It
 * stops before erasing the customers of a real shop, and takes the language of the shop.
 *
 * The script runs on a stand-in tree and a database of its own: nothing of the test
 * database is touched, and the run ends once the kernel of the stand-in cannot boot.
 */
final class InstallOptionsTest extends TestCase
{
    private const REFUSAL = 'pass --erase-existing-data';

    private string $projectRoot;
    private string $database;
    private \PDO $pdo;

    /** @var array{string, string} */
    private array $credentials;

    protected function setUp(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $this->credentials = [(string) $_SERVER['DATABASE_USER'], (string) $_SERVER['DATABASE_PASSWORD']];
        $this->projectRoot = sys_get_temp_dir().'/thelia-install-options-'.$suffix;
        $this->database = 'thelia_install_'.$suffix;

        $this->pdo = new \PDO(
            \sprintf('mysql:host=%s;port=%s;charset=utf8mb4', $_SERVER['DATABASE_HOST'], $_SERVER['DATABASE_PORT'] ?? '3306'),
            (string) $_SERVER['DATABASE_USER'],
            (string) $_SERVER['DATABASE_PASSWORD'],
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );

        $filesystem = new Filesystem();
        $filesystem->mkdir([$this->projectRoot.'/bin', $this->projectRoot.'/vendor', $this->projectRoot.'/setup']);
        $filesystem->dumpFile($this->projectRoot.'/.env', "APP_ENV=dev\n");
        $filesystem->dumpFile(
            $this->projectRoot.'/vendor/autoload.php',
            '<?php return require '.var_export(THELIA_ROOT.'vendor/autoload.php', true).";\n",
        );
        $filesystem->copy(THELIA_ROOT.'bin/install', $this->projectRoot.'/bin/install');
        // Makes the stand-in tree the one whose configuration directory is checked.
        $filesystem->dumpFile($this->projectRoot.'/local/config/schema.xml', '<database/>');

        foreach (['thelia.sql', 'insert.sql'] as $file) {
            $filesystem->copy(THELIA_SETUP_DIRECTORY.$file, $this->projectRoot.'/setup/'.$file);
        }
    }

    protected function tearDown(): void
    {
        $this->pdo->exec("DROP DATABASE IF EXISTS `{$this->database}`");
        (new Filesystem())->remove($this->projectRoot);
    }

    public function testADatabaseHoldingTheCustomersOfAShopIsNotErased(): void
    {
        $this->shopWithCustomers('jane@acme-shop.fr', 'test@thelia.net');

        $process = $this->install();

        self::assertSame(1, $process->getExitCode(), $process->getOutput().$process->getErrorOutput());
        self::assertStringContainsString('1 customer(s) and 1 order(s)', $process->getErrorOutput());
        self::assertStringContainsString(self::REFUSAL, $process->getErrorOutput());
        self::assertSame(2, (int) $this->pdo->query("SELECT COUNT(*) FROM `{$this->database}`.`customer`")->fetchColumn());
    }

    public function testAnAnonymisedCustomerIsStillACustomerOfTheShop(): void
    {
        $this->shopWithCustomers('customer-12@anonymous.invalid');

        self::assertStringContainsString(self::REFUSAL, $this->install()->getErrorOutput());
    }

    /**
     * @return iterable<string, array{list<string>, list<string>}>
     */
    public static function erasableDatabases(): iterable
    {
        yield 'the demonstration data' => [['test@thelia.net', 'kenji.tanaka@example.com'], []];
        yield 'a shop without customers' => [[], []];
        yield 'on explicit request' => [['jane@acme-shop.fr'], ['--erase-existing-data']];
    }

    /**
     * @param list<string> $emails
     * @param list<string> $arguments
     */
    #[DataProvider('erasableDatabases')]
    public function testADatabaseThatMayBeErasedIsInstalledAgain(array $emails, array $arguments): void
    {
        $this->shopWithCustomers(...$emails);

        $process = $this->install(...$arguments);

        self::assertStringNotContainsString(self::REFUSAL, $process->getErrorOutput());
        self::assertStringContainsString('Applying core schema', $process->getOutput(), $process->getErrorOutput());
    }

    public function testAUserWithoutTheTriggerPrivilegeInstallsTheWholeSchemaAndIsToldWhatIsMissing(): void
    {
        $user = new UserWithoutTriggerPrivilege($this->pdo, $this->database);
        $this->credentials = [$user->name, $user->password];

        try {
            $process = $this->install();
        } finally {
            $user->drop();
        }

        self::assertStringNotContainsString('Database operation failed', $process->getErrorOutput());
        self::assertStringContainsString('WARN The trigger remove_free_text_feature_av could not be created', $process->getErrorOutput());
        self::assertStringContainsString('Without it, a free text taken off a product stays', $process->getErrorOutput());
        self::assertGreaterThan(0, (int) $this->pdo->query("SELECT COUNT(*) FROM `{$this->database}`.`customer_title`")->fetchColumn());
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function missingPrivileges(): iterable
    {
        yield 'no TRIGGER on the table' => [1142];
        yield 'another privilege' => [1227];
        yield 'no SUPER while the binary log is on' => [1419];
    }

    #[DataProvider('missingPrivileges')]
    public function testTheSchemaGoesPastATriggerRefusedForAMissingPrivilege(int $code): void
    {
        $this->pdo->exec("CREATE DATABASE `{$this->database}`");
        $connection = new class(\sprintf('mysql:host=%s;port=%s;charset=utf8mb4', $_SERVER['DATABASE_HOST'], $_SERVER['DATABASE_PORT'] ?? '3306'), ...$this->credentials) extends \PDO {
            public int $code = 0;

            public function prepare(string $query, array $options = []): \PDOStatement|false
            {
                if (str_contains($query, 'CREATE TRIGGER')) {
                    $refusal = new \PDOException('The server refuses the trigger.');
                    $refusal->errorInfo = ['HY000', $this->code, 'The server refuses the trigger.'];

                    throw $refusal;
                }

                return parent::prepare($query, $options);
            }
        };
        $connection->code = $code;

        $database = new Database($connection);
        $database->installSchema($this->database);

        self::assertCount(1, $database->getWarnings());
        self::assertGreaterThan(0, (int) $this->pdo->query("SELECT COUNT(*) FROM `{$this->database}`.`customer_title`")->fetchColumn());
    }

    public function testASchemaThatIsWrongStillStopsTheInstall(): void
    {
        $schema = $this->projectRoot.'/setup/thelia.sql';
        $sql = (string) file_get_contents($schema);
        $wrong = str_replace('AFTER DELETE ON `feature_product`', 'AFTER DELETE ON `a_table_that_does_not_exist`', $sql);
        self::assertNotSame($sql, $wrong);
        (new Filesystem())->dumpFile($schema, $wrong);

        $process = $this->install();

        self::assertSame(1, $process->getExitCode());
        self::assertStringContainsString('Database operation failed', $process->getErrorOutput());
    }

    public function testInstallingAgainKeepsTheTriggerOfTheSchema(): void
    {
        $this->install();
        $process = $this->install();

        self::assertStringNotContainsString('WARN The trigger', $process->getErrorOutput());
        self::assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = '{$this->database}'")->fetchColumn());
    }

    /**
     * @return iterable<string, array{array<string, string>, string}>
     */
    public static function mailThemes(): iterable
    {
        yield 'the variable template:set and the shop read' => [['ACTIVE_MAIL_TEMPLATE' => 'mine'], 'mine'];
        yield 'the former name' => [['ACTIVE_EMAIL_TEMPLATE' => 'former'], 'former'];
        yield 'both' => [['ACTIVE_MAIL_TEMPLATE' => 'mine', 'ACTIVE_EMAIL_TEMPLATE' => 'former'], 'mine'];
    }

    /**
     * @param array<string, string> $variables
     */
    #[DataProvider('mailThemes')]
    public function testTheMailThemeIsReadFromTheEnvironment(array $variables, string $theme): void
    {
        $lines = '';
        foreach ($variables as $name => $value) {
            $lines .= $name.'='.$value."\n";
        }
        (new Filesystem())->dumpFile($this->projectRoot.'/.env', "APP_ENV=dev\n".$lines);

        $this->install();

        self::assertSame($theme, $this->pdo->query("SELECT `value` FROM `{$this->database}`.`config` WHERE `name` = 'active-mail-template'")->fetchColumn());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function frenchSpellings(): iterable
    {
        yield 'language code' => ['fr'];
        yield 'locale' => ['fr_FR'];
    }

    #[DataProvider('frenchSpellings')]
    public function testTheShopIsInstalledInTheLanguageAskedFor(string $language): void
    {
        $process = $this->install('--default_language='.$language);

        self::assertSame(
            ['fr_FR'],
            $this->pdo->query("SELECT `locale` FROM `{$this->database}`.`lang` WHERE `by_default` = 1")->fetchAll(\PDO::FETCH_COLUMN),
            $process->getErrorOutput(),
        );
    }

    public function testALanguageShippedSwitchedOffIsSwitchedOnWhenItIsTheShopOne(): void
    {
        $this->install('--default_language=de');

        self::assertSame(
            ['de_DE', 1, 1],
            $this->pdo->query("SELECT `locale`, `active`, `visible` FROM `{$this->database}`.`lang` WHERE `by_default` = 1")->fetch(\PDO::FETCH_NUM),
        );
    }

    public function testAShopInALanguageTheSeedBarelyNamesReadsTheRestInEnglish(): void
    {
        $this->install('--default_language=cs');
        $wording = fn (string $table, string $column): array => $this->pdo->query(
            "SELECT `shop`.`id`, `shop`.`{$column}` AS `shop`, `english`.`{$column}` AS `english` FROM `{$this->database}`.`{$table}` `shop`
             INNER JOIN `{$this->database}`.`{$table}` `english` ON `english`.`id` = `shop`.`id` AND `english`.`locale` = 'en_US'
             WHERE `shop`.`locale` = 'cs_CZ' AND `english`.`{$column}` IS NOT NULL",
        )->fetchAll(\PDO::FETCH_ASSOC);

        foreach (['order_status_i18n' => 'title', 'message_i18n' => 'subject', 'resource_i18n' => 'title', 'customer_title_i18n' => 'long'] as $table => $column) {
            $rows = $wording($table, $column);
            self::assertNotSame([], $rows);
            self::assertNotContains(null, array_column($rows, 'shop'), $table);
        }

        // What the seed says in Czech stays in Czech.
        self::assertContains('Jednání jménem zákazníka', array_column($wording('resource_i18n', 'title'), 'shop'));
    }

    public function testTheWordingAModuleBringsLaterIsCompletedInTheLanguageOfTheShop(): void
    {
        $this->install('--default_language=cs');
        $this->pdo->exec("INSERT INTO `{$this->database}`.`module` (`id`, `code`, `type`, `activate`, `position`, `full_namespace`) VALUES (900, 'EnglishOnly', 1, 1, 1, 'EnglishOnly')");
        $this->pdo->exec("INSERT INTO `{$this->database}`.`module_i18n` (`id`, `locale`, `title`) VALUES (900, 'en_US', 'English only')");
        $setup = new DatabaseSetup($_SERVER['DATABASE_HOST'], (string) ($_SERVER['DATABASE_PORT'] ?? '3306'), $this->database, $_SERVER['DATABASE_USER'], $_SERVER['DATABASE_PASSWORD']);
        $setup->connect();

        $setup->completeWording('cs_CZ');

        self::assertSame('English only', $this->pdo->query("SELECT `title` FROM `{$this->database}`.`module_i18n` WHERE `id` = 900 AND `locale` = 'cs_CZ'")->fetchColumn());
    }

    public function testAnUnknownLanguageStopsTheInstallBeforeAnythingIsCreated(): void
    {
        $process = $this->install('--default_language=xx');

        self::assertSame(1, $process->getExitCode(), $process->getOutput().$process->getErrorOutput());
        self::assertStringContainsString('ERROR: --default_language must be one of', $process->getErrorOutput());
        self::assertFalse($this->pdo->query("SHOW DATABASES LIKE '{$this->database}'")->fetchColumn());
    }

    private function shopWithCustomers(string ...$emails): void
    {
        $this->pdo->exec("CREATE DATABASE `{$this->database}`");
        $this->pdo->exec("CREATE TABLE `{$this->database}`.`customer` (`id` INT AUTO_INCREMENT PRIMARY KEY, `email` VARCHAR(255))");
        $this->pdo->exec("CREATE TABLE `{$this->database}`.`order` (`id` INT AUTO_INCREMENT PRIMARY KEY, `customer_id` INT)");

        foreach ($emails as $email) {
            $this->pdo->prepare("INSERT INTO `{$this->database}`.`customer` (`email`) VALUES (?)")->execute([$email]);
            $this->pdo->exec("INSERT INTO `{$this->database}`.`order` (`customer_id`) VALUES (LAST_INSERT_ID())");
        }
    }

    private function install(string ...$arguments): Process
    {
        $process = new Process(
            [
                \PHP_BINARY,
                $this->projectRoot.'/bin/install',
                '--database_host='.$_SERVER['DATABASE_HOST'],
                '--database_port='.($_SERVER['DATABASE_PORT'] ?? '3306'),
                '--database_user='.$this->credentials[0],
                '--database_password='.$this->credentials[1],
                '--database_name='.$this->database,
                ...$arguments,
            ],
            $this->projectRoot,
            ['APP_ENV' => 'dev', 'THELIA_ENCRYPTION_KEY' => false],
            timeout: 240,
        );
        $process->run();

        return $process;
    }
}
