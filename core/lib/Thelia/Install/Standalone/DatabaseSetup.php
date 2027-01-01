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

namespace Thelia\Install\Standalone;

use Thelia\Core\Install\Database;
use Thelia\Core\TheliaKernel;
use Thelia\Tools\TerminalText;
use Thelia\Tools\Version\Version;

final class DatabaseSetup
{
    /**
     * Errors a module update script raises when its change is already in the
     * schema: TheliaMain.sql creates the current shape, then every update/*.sql
     * is replayed over it. A table, column or key it adds already exists (1050,
     * 1060, 1061, 1068, 1826), a column or key it drops is already gone (1091).
     */
    private const array IGNORABLE_MYSQL_CODES = [1050, 1060, 1061, 1068, 1091, 1826];

    private \PDO $pdo;

    /** @var string[] */
    private array $warnings = [];

    /** @var string[] */
    private array $schemaWarnings = [];

    public function __construct(
        private readonly string $host,
        private readonly string $port,
        private readonly string $dbName,
        private readonly string $user,
        private readonly string $password,
    ) {
        if (!preg_match('/^[a-zA-Z0-9_\-]+$/', $this->dbName)) {
            throw new \InvalidArgumentException(\sprintf('Invalid database name: "%s"', $this->dbName));
        }
    }

    public function createDatabase(): void
    {
        $pdo = new \PDO("mysql:host={$this->host};port={$this->port};charset=utf8mb4", $this->user, $this->password, [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
        ]);
        // The collation must match the one the core tables declare: comparing two
        // columns that share a charset but not a collation raises "1267 Illegal mix
        // of collations", and module tables inherit this database default.
        $pdo->exec("CREATE DATABASE IF NOT EXISTS `{$this->dbName}` CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci");
    }

    /**
     * @return array{customers: int, orders: int}
     */
    public function countShopData(): array
    {
        $pdo = new \PDO("mysql:host={$this->host};port={$this->port};charset=utf8mb4", $this->user, $this->password, [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
        ]);

        return self::countShopDataIn($pdo, $this->dbName);
    }

    /**
     * Customers and orders that did not come with the demonstration data. Applying the
     * schema again erases them for good. An anonymised account is still one of them.
     *
     * @return array{customers: int, orders: int}
     */
    public static function countShopDataIn(\PDO $pdo, string $dbName): array
    {
        $statement = $pdo->prepare("SELECT `table_name` FROM information_schema.tables WHERE `table_schema` = ? AND `table_name` IN ('customer', 'order')");
        $statement->execute([$dbName]);
        $tables = $statement->fetchAll(\PDO::FETCH_COLUMN);

        if (!\in_array('customer', $tables, true)) {
            return ['customers' => 0, 'orders' => 0];
        }

        $schema = '`'.str_replace('`', '``', $dbName).'`';
        // The demonstration customers live on domains reserved for examples, plus one test account.
        $shopCustomer = "(`customer`.`email` IS NULL OR (`customer`.`email` NOT REGEXP '@example[.](com|org|net)$' AND `customer`.`email` <> 'test@thelia.net'))";

        $customers = (int) $pdo->query("SELECT COUNT(*) FROM {$schema}.`customer` WHERE {$shopCustomer}")->fetchColumn();
        $orders = !\in_array('order', $tables, true) ? 0 : (int) $pdo->query(
            "SELECT COUNT(*) FROM {$schema}.`order` INNER JOIN {$schema}.`customer` ON `customer`.`id` = `order`.`customer_id` WHERE {$shopCustomer}",
        )->fetchColumn();

        return ['customers' => $customers, 'orders' => $orders];
    }

    public function connect(): void
    {
        $this->pdo = new \PDO(
            "mysql:host={$this->host};dbname={$this->dbName};port={$this->port};charset=utf8mb4",
            $this->user,
            $this->password,
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
    }

    public function applyCoreSchemaAndSeed(): void
    {
        $database = new Database($this->pdo);
        $database->installSchema();
        $this->schemaWarnings = $database->getWarnings();
        $this->writeTheliaVersion();
    }

    /**
     * Overwrites the version seeded by insert.sql with the version of the running code.
     *
     * insert.sql is generated from insert.sql.tpl by the generate:sql command, so its version
     * number is a snapshot of the code version at generation time and drifts as soon as a
     * release bumps TheliaKernel::THELIA_VERSION. A fresh install left with an older number
     * announces the wrong version and makes setup/update.php replay every update script above
     * it, on a database that already has the latest schema.
     */
    private function writeTheliaVersion(): void
    {
        $parsedVersion = Version::parse(TheliaKernel::THELIA_VERSION);

        $this->setConfig('thelia_version', $parsedVersion['version']);
        $this->setConfig('thelia_major_version', $parsedVersion['major']);
        $this->setConfig('thelia_minus_version', $parsedVersion['minus']);
        $this->setConfig('thelia_release_version', $parsedVersion['release']);
        $this->setConfig('thelia_extra_version', $parsedVersion['extra']);
    }

    /**
     * The languages a fresh install seeds.
     *
     * @return array<string, string> the locale of each language, keyed by its code
     */
    public static function seededLanguages(): array
    {
        preg_match_all("/^\(\d+, '[^']*', '([a-z]{2})', '([a-z]{2}_[A-Z]{2})'/m", (string) file_get_contents(THELIA_SETUP_DIRECTORY.'insert.sql'), $rows);

        return array_combine($rows[1], $rows[2]);
    }

    /**
     * The seeded locale a language code (fr) or a locale (fr_FR) names, null when the
     * install seeds no such language.
     */
    public static function seededLocale(string $language): ?string
    {
        $languages = self::seededLanguages();

        return $languages[$language] ?? (\in_array($language, $languages, true) ? $language : null);
    }

    public function setDefaultLanguage(string $locale): void
    {
        self::setDefaultLanguageIn($this->pdo, $locale);
    }

    public static function setDefaultLanguageIn(\PDO $pdo, string $locale): void
    {
        $pdo->exec('UPDATE `lang` SET `by_default` = 0');
        // Some languages are shipped switched off: the one of the shop cannot be.
        $pdo->prepare('UPDATE `lang` SET `by_default` = 1, `active` = 1, `visible` = 1 WHERE `locale` = ?')->execute([$locale]);
        self::completeWordingIn($pdo, $locale);
    }

    public function completeWording(string $locale): void
    {
        self::completeWordingIn($this->pdo, $locale);
    }

    /**
     * Writes in English what the given language does not name. The seed, the modules and the
     * demonstration data are all written in English but hardly in some languages, and a missing
     * wording is read in the default language: when that is the one missing, nothing is shown.
     */
    public static function completeWordingIn(\PDO $pdo, string $locale): void
    {
        if ('en_US' === $locale) {
            return;
        }

        $columns = $pdo->query(
            "SELECT `TABLE_NAME`, `COLUMN_NAME`, `IS_NULLABLE` FROM `information_schema`.`COLUMNS`
             WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` LIKE '%\\_i18n' ORDER BY `TABLE_NAME`, `ORDINAL_POSITION`",
        )->fetchAll(\PDO::FETCH_NUM);
        $tables = [];

        foreach ($columns as [$table, $column, $nullable]) {
            $tables[$table][$column] = 'YES' === $nullable;
        }

        foreach ($tables as $table => $nullables) {
            if (!isset($nullables['id'], $nullables['locale'])) {
                continue;
            }

            $names = array_keys(array_diff_key($nullables, ['locale' => true]));
            $pdo->prepare(\sprintf(
                'INSERT IGNORE INTO `%1$s` (`locale`, %2$s) SELECT ?, %2$s FROM `%1$s` WHERE `locale` = \'en_US\'',
                $table,
                implode(', ', array_map(static fn (string $name): string => '`'.$name.'`', $names)),
            ))->execute([$locale]);

            $optional = array_keys(array_filter($nullables));

            if ([] !== $optional) {
                $pdo->prepare(\sprintf(
                    'UPDATE `%1$s` `shop` INNER JOIN `%1$s` `english` ON `english`.`id` = `shop`.`id` AND `english`.`locale` = \'en_US\' SET %2$s WHERE `shop`.`locale` = ?',
                    $table,
                    implode(', ', array_map(static fn (string $name): string => \sprintf('`shop`.`%1$s` = COALESCE(`shop`.`%1$s`, `english`.`%1$s`)', $name), $optional)),
                ))->execute([$locale]);
            }
        }
    }

    public function generateFormSecret(): void
    {
        $secret = \Thelia\Tools\TokenProvider::generateToken();
        $this->pdo->prepare("UPDATE `config` SET `value` = ? WHERE `name` = 'form.secret'")->execute([$secret]);
    }

    public function getConfig(string $name): ?string
    {
        $statement = $this->pdo->prepare('SELECT `value` FROM `config` WHERE `name` = :name');
        $statement->execute(['name' => $name]);

        $value = $statement->fetchColumn();

        return false === $value ? null : (string) $value;
    }

    public function setConfig(string $name, string $value): void
    {
        $this->pdo->prepare('UPDATE `config` SET `value` = :value WHERE `name` = :name')->execute([
            'value' => $value,
            'name' => $name,
        ]);
    }

    /**
     * Register every module found in the given directories and apply their SQL schema.
     *
     * A module is registered active unless its descriptor declares
     * `<enabled-by-default>0</enabled-by-default>`: such a module ships with the
     * distribution but waits for the merchant to activate it from the back-office, and
     * template:set does not activate it either, unless a module the theme brings and
     * activates lists it under <required> (see
     * ModuleManagement::installModulesFromTemplatePath()). A row the module table already
     * holds keeps its activation and its mandatory flag: only the namespace and the version
     * are refreshed. The installers recreate the table before they register, so there that
     * row is the first copy of a module found in two directories; a caller that registers on
     * a table it did not recreate keeps the state of every row it finds. A mandatory module
     * found inactive once registered, and an active module whose <required> module is
     * registered inactive, are reported in the warnings.
     *
     * Every descriptor is read before anything is written: a refused declaration stops
     * the registration with the module table untouched, whatever order the disk lists
     * the modules in. getWarnings() describes the last registration, after the core schema.
     *
     * @param string[] $moduleDirectories
     */
    public function registerAndApplyModules(array $moduleDirectories = [THELIA_MODULE_DIR, THELIA_LOCAL_MODULE_DIR]): int
    {
        $this->warnings = [];
        $modules = (new ModuleDescriptorReader())->read($moduleDirectories);

        $insertModule = $this->pdo->prepare(
            'INSERT INTO `module` (`code`, `version`, `type`, `category`, `activate`, `position`, `full_namespace`, `mandatory`, `hidden`, `created_at`)
             VALUES (:code, :version, :type, :category, :activate, :position, :namespace, :mandatory, :hidden, NOW())
             ON DUPLICATE KEY UPDATE `full_namespace` = VALUES(`full_namespace`), `version` = VALUES(`version`)'
        );

        $upsertModuleI18n = $this->pdo->prepare(
            'INSERT INTO `module_i18n` (`id`, `locale`, `title`, `description`, `chapo`, `postscriptum`)
             VALUES (:id, :locale, :title, :description, :chapo, :postscriptum)
             ON DUPLICATE KEY UPDATE `title` = VALUES(`title`)'
        );
        $selectModuleId = $this->pdo->prepare('SELECT `id` FROM `module` WHERE `code` = :code');

        foreach ($modules as $position => $module) {
            $insertModule->execute([...$module->row, 'position' => $position + 1]);

            $this->insertModuleDescriptions($module->descriptor, $module->code, $upsertModuleI18n, $selectModuleId);
            $this->applyModuleSchema($module->path, $module->code);
        }

        // The state written is read back: a row the table already held, the first copy of
        // a module found twice included, keeps the activation and the mandatory flag it had.
        $registered = array_map(
            static fn (array $row): array => ['activate' => (int) $row['activate'], 'mandatory' => (int) $row['mandatory']],
            $this->pdo->query('SELECT `code`, `activate`, `mandatory` FROM `module`')->fetchAll(\PDO::FETCH_UNIQUE | \PDO::FETCH_ASSOC),
        );
        foreach (ModuleRegistrationWarnings::describe($modules, $registered) as $warning) {
            $this->warnings[] = $warning;
        }
        // Both copies of a module apply the same SQL files: say a failure once.
        $this->warnings = array_values(array_unique($this->warnings));

        return \count($modules);
    }

    /**
     * A warning names a module by its directory and may quote an SQL error: the names come
     * on one line, and no control character but the line feed and the tab of an SQL error
     * reaches the terminal of the entry point that prints it.
     */
    private function warn(string $warning): void
    {
        $this->warnings[] = TerminalText::withoutControlCharacters($warning);
    }

    /**
     * Persist `<descriptive>` blocks from module.xml into `module_i18n`. Without this step
     * vendor modules registered by registerAndApplyModules() would have no translations,
     * which breaks every consumer that calls Module::getTitle() (e.g. the delivery
     * `DeliveryModuleOption::setTitle()` strict-typed setter, payment module pickers).
     */
    private function insertModuleDescriptions(
        \SimpleXMLElement $xml,
        string $code,
        \PDOStatement $upsert,
        \PDOStatement $selectId,
    ): void {
        $descriptions = $xml->descriptive ?? null;
        if (null === $descriptions || 0 === \count($descriptions)) {
            return;
        }

        $selectId->execute(['code' => $code]);
        $moduleId = $selectId->fetchColumn();
        if (false === $moduleId) {
            return;
        }

        foreach ($descriptions as $desc) {
            $locale = trim((string) ($desc->attributes()->locale ?? ''));
            if ('' === $locale) {
                continue;
            }
            $upsert->execute([
                'id' => (int) $moduleId,
                'locale' => $locale,
                'title' => isset($desc->title) ? (string) $desc->title : $code,
                'description' => isset($desc->description) ? (string) $desc->description : null,
                'chapo' => isset($desc->subtitle) ? (string) $desc->subtitle : null,
                'postscriptum' => isset($desc->postscriptum) ? (string) $desc->postscriptum : null,
            ]);
        }
    }

    /**
     * What the core schema could not create, then what the last registration has to say.
     *
     * @return string[]
     */
    public function getWarnings(): array
    {
        return [...$this->schemaWarnings, ...$this->warnings];
    }

    public function getPdo(): \PDO
    {
        return $this->pdo;
    }

    private function applyModuleSchema(string $modulePath, string $moduleName): void
    {
        $mainSql = $modulePath.'/Config/TheliaMain.sql';
        if (!file_exists($mainSql)) {
            return;
        }

        $files = [$mainSql];

        $updateDir = $modulePath.'/Config/update';
        if (is_dir($updateDir)) {
            $updates = glob($updateDir.'/*.sql') ?: [];
            usort($updates, static fn (string $a, string $b): int => version_compare(basename($a, '.sql'), basename($b, '.sql')));
            $files = array_merge($files, $updates);
        }

        foreach ($files as $file) {
            $sql = file_get_contents($file);
            if (false === $sql) {
                continue;
            }

            foreach (array_filter(explode(";\n", $sql)) as $statement) {
                $statement = trim($statement);
                if ('' === $statement) {
                    continue;
                }

                try {
                    $this->pdo->exec($statement);
                } catch (\PDOException $e) {
                    $code = (int) ($e->errorInfo[1] ?? 0);

                    if (\in_array($code, self::IGNORABLE_MYSQL_CODES, true)) {
                        continue;
                    }
                    if (1005 === $code && str_contains($e->getMessage(), 'errno: 121')) {
                        continue;
                    }

                    $this->warn(\sprintf('%s/%s: %s', TerminalText::singleLine($moduleName), TerminalText::singleLine(basename($file)), $e->getMessage()));
                }
            }
        }
    }
}
