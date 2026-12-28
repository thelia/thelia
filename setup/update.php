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

use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Finder\Finder;
use Thelia\Core\Install\Exception\UpdateException;

if (\PHP_SAPI !== 'cli') {
    throw new Exception('this script can only be launched with cli sapi');
}

// How many times an unusable answer is asked again before the script gives up.
const UPDATE_MAX_INPUT_ATTEMPTS = 3;

$bootstrapToggle = false;
$bootstraped = false;
$interactive = true;

$env = 'dev';

// Autoload bootstrap
foreach ($argv as $arg) {
    // A deployment pipeline has no terminal to answer from: every question is
    // answered with its default, yes.
    if (in_array($arg, ['-n', '--no-interaction', '--yes'], true)) {
        $interactive = false;

        continue;
    }

    if ('-b' === $arg) {
        $bootstrapToggle = true;

        continue;
    }

    if (preg_match_all('/--env=(\S+)/', $arg, $matchs)) {
        $env = $matchs[1][0];
    }

    if ($bootstrapToggle) {
        require __DIR__.\DIRECTORY_SEPARATOR.$arg;

        $bootstraped = true;
    }
}

define('UPDATE_INTERACTIVE', $interactive);

if (!$bootstraped) {
    if (isset($bootstrapFile)) {
        require $bootstrapFile;
    } elseif (is_file($file = __DIR__.'/../vendor/autoload.php')) {
        // A thelia/thelia checkout: setup/ sits at the root, next to vendor/.
        require $file;
    } elseif (is_file($file = __DIR__.'/../../bootstrap.php') && is_file($autoload = __DIR__.'/../../vendor/autoload.php')) {
        // A thelia-project install: the script sits in local/setup/, and the project
        // root holds bootstrap.php next to vendor/. bootstrap.php only defines the
        // path constants and deliberately leaves the autoloader alone, so both have
        // to be loaded, and in that order: vendor/autoload.php pulls in the core
        // bootstrap.php, which would otherwise read THELIA_ROOT off vendor/thelia/core.
        // public/index.php and bin/install of the project load them the same way.
        require $file;
        require $autoload;
    } else {
        echo 'No autoload file found. Please use the -b argument to include yours';
        exit(1);
    }
}

if (is_file(dirname(__DIR__)."/.env.{$env}.local")) {
    (new Symfony\Component\Dotenv\Dotenv())->bootEnv(dirname(__DIR__)."/.env.{$env}.local");
} elseif (is_file(dirname(__DIR__).'/.env')) {
    (new Symfony\Component\Dotenv\Dotenv())->bootEnv(dirname(__DIR__).'/.env');
} elseif (is_file($file = __DIR__.'/../../bootstrap.php')) {
    // Here we are on a thelia/thelia-project
    (new Symfony\Component\Dotenv\Dotenv())->bootEnv(dirname(__DIR__).'/../.env');
}

// The code was just updated, and the compiled container and the generated Propel
// models on disk still describe the previous release. Booting on them does not
// always fail: it can succeed and leave the update running on the models of the
// old schema. Whenever the database is not on the version of the code, both are
// removed before the first boot and rebuilt from the new schema. A shop that is
// already up to date keeps its caches.
$databaseVersion = readDatabaseVersion();

if (null !== $databaseVersion && Thelia\Core\TheliaKernel::THELIA_VERSION !== $databaseVersion) {
    cliOutput(sprintf(
        'The database is on version %s and the code on %s: removing the caches of the previous release',
        $databaseVersion,
        Thelia\Core\TheliaKernel::THELIA_VERSION,
    ), 'info');
    removeCompiledEnvironment($_ENV['APP_ENV']);
}

$thelia = new App\Kernel($_ENV['APP_ENV'], false);

try {
    $thelia->boot();
} catch (Throwable $bootFailure) {
    // The database version could not be read, or the caches were written by
    // something else than the previous release: rebuild them and start again.
    cliOutput(sprintf('Boot failed on the previous release caches (%s), rebuilding them', $bootFailure->getMessage()), 'info');
    removeCompiledEnvironment($_ENV['APP_ENV']);

    $thelia = new App\Kernel($_ENV['APP_ENV'], false);

    try {
        $thelia->boot();
    } catch (Throwable $secondBootFailure) {
        abortOnBootFailure($secondBootFailure, $_ENV['APP_ENV']);
    }
}

/*
 * Load Update class
 */

try {
    $update = new Thelia\Core\Install\Update(false);
} catch (UpdateException $ex) {
    cliOutput($ex->getMessage(), 'error');
    exit(2);
}

/*
 * Check if update is needed
 */

if ($update->isLatestVersion()) {
    // Nothing to do is a success: a deployment calls this script on every release.
    cliOutput('You already have the latest version of Thelia : '.$update->getCurrentVersion(), 'success');
    exit(0);
}

$current = $update->getCurrentVersion();
$files = $update->getLatestVersion();
$web = $update->getWebVersion();

if (null !== $web && $files !== $web) {
    cliOutput(sprintf(
        'Thelia server is reporting the current stable release version is %s ',
        $web,
    ), 'warning');
}

cliOutput(sprintf(
    'You are going to update Thelia from version %s to version %s.',
    $current,
    $files,
), 'info');

if (null !== $web && $files < $web) {
    cliOutput(sprintf(
        'Your files belongs to version %s, which is not the latest stable release.',
        $files,
    ), 'warning');
    cliOutput(
        'It is recommended to upgrade your files first then run this script again.'.\PHP_EOL
        .'The latest version is available at http://thelia.net/#download .',
        'warning',
    );
    $question = 'Continue update process anyway ? (Y/n)';
} else {
    $question = 'Continue update process ? (Y/n)';
}

if (!askConfirmation($question)) {
    cliOutput('Update aborted', 'warning');
    exit(0);
}

$backup = askConfirmation('Would you like to backup the current database before proceeding ? (Y/n)');

/*
 * Update
 */

$updateError = null;

try {
    // backup db
    if (true === $backup) {
        try {
            $update->backupDb();
            cliOutput(sprintf('Your database has been backed up. The sql file : %s', $update->getBackupFile()), 'info');
        } catch (Exception $e) {
            cliOutput('Sorry, your database can\'t be backed up. Reason : '.$e->getMessage(), 'error');
            exit(4);
        }
    }
    // update
    $update->process($backup);
} catch (UpdateException $ex) {
    $updateError = $ex;
}

// A failed run may have written part of the configuration as well.
dropSharedConfiguration($thelia);

foreach ($update->getMessages() as $message) {
    cliOutput($message[0], $message[1]);
}

if (null === $updateError) {
    cliOutput(sprintf('Thelia has been successfully updated to version %s', $update->getCurrentVersion()), 'success');

    if ($update->hasPostInstructions()) {
        cliOutput('===================================');
        cliOutput($update->getPostInstructions());
        cliOutput('===================================');
    }
} else {
    cliOutput(sprintf('Sorry, an unexpected error has occured : %s', $updateError->getMessage()), 'error');
    echo $updateError->getTraceAsString().\PHP_EOL;
    echo 'Trace: '.\PHP_EOL;

    foreach ($update->getLogs() as $log) {
        cliOutput(sprintf('[%s] %s'.\PHP_EOL, $log[0], $log[1]), 'error');
    }

    if (true === $backup) {
        // Say what the restore does before asking. It rewrites every table from the
        // backup, so it undoes the versions the run did manage to apply and drops
        // everything written since the backup was taken.
        $appliedVersions = $update->getUpdatedVersions();

        if ([] !== $appliedVersions) {
            cliOutput(sprintf(
                'Applied to the database before the failure: %s.',
                implode(', ', $appliedVersions),
            ), 'warning');
        }

        cliOutput(
            'Restoring rewrites every table from the backup: those versions, and anything '
            .'written since the backup was taken, are lost.',
            'warning',
        );

        if (askConfirmation('Would you like to restore the backup database ? (Y/n)')) {
            cliOutput('Database restore started. Wait, it could take a while...');

            $printedMessages = count($update->getMessages());
            $restored = $update->restoreDb();
            dropSharedConfiguration($thelia);

            foreach (array_slice($update->getMessages(), $printedMessages) as $message) {
                cliOutput($message[0], $message[1]);
            }

            if (false === $restored) {
                cliOutput($update->getRestoreFailure() ?? 'The backup could not be restored.', 'error');
                cliOutput(sprintf(
                    'Sorry, your database can\'t be restore. Try to do it manually : %s',
                    $update->getBackupFile(),
                ), 'error');
                exit(5);
            }

            cliOutput('Database successfully restore.');
            cliOutput(sprintf(
                'The restore only rewrites the tables of the backup: the tables added by version %s are still there and have no effect.',
                $update->getLatestVersion(),
            ), 'info');
            exit(5);
        }
    }
}

/*
 * Try to delete cache
 */

$finder = new Finder();
$fs = new Filesystem();
$hasDeleteError = false;

$finder->files()->in(THELIA_CACHE_DIR);

cliOutput(sprintf('Try to delete cache in : %s', THELIA_CACHE_DIR), 'info');

foreach ($finder as $file) {
    try {
        // remove() takes a path, a Traversable or an array: a Finder entry is an
        // SplFileInfo and would raise a TypeError.
        $fs->remove($file->getPathname());
    } catch (Symfony\Component\Filesystem\Exception\IOException $ex) {
        $hasDeleteError = true;
    }
}

if (true === $hasDeleteError) {
    cliOutput('The cache has not been cleared properly. Try to run the command manually : '.
        '(sudo) php Thelia thelia:cache:clear (--env=prod).');
}

cliOutput('Update process finished.', 'info');
exit(null === $updateError ? 0 : 7);

/*
 * Utils
 */

/**
 * @return string|false the answer, or false when standard input is exhausted
 */
function readStdin($normalize = false)
{
    // Kept open across calls: closing php://stdin makes every later read fail,
    // and a piped input then dies on the second question.
    static $stream = null;

    if (null === $stream) {
        $stream = fopen('php://stdin', 'r');
    }

    if (false === $stream) {
        return false;
    }

    $input = fgets($stream, 128);

    // End of input: a pipe that ran out, or no stdin at all.
    if (false === $input) {
        return false;
    }

    $input = rtrim($input);

    if ($normalize) {
        $input = strtolower(trim($input));
    }

    return $input;
}

function askConfirmation($question): bool
{
    if (!UPDATE_INTERACTIVE) {
        cliOutput($question.' y (--no-interaction)');

        return true;
    }

    for ($attempt = 0; $attempt < UPDATE_MAX_INPUT_ATTEMPTS; ++$attempt) {
        cliOutput($question);

        $answer = readStdin(true);

        if (false === $answer) {
            abortUpdate('standard input is exhausted or is not a terminal, no answer can be read.');
        }

        if ('y' === $answer) {
            return true;
        }

        if ('n' === $answer) {
            return false;
        }

        cliOutput('Please answer y or n.', 'warning');
    }

    abortUpdate(sprintf('no valid answer after %d attempts.', UPDATE_MAX_INPUT_ATTEMPTS));
}

function abortUpdate($reason): never
{
    cliOutput('Update aborted : '.$reason, 'error');
    exit(6);
}

/**
 * The version the database is on, read before the kernel boots, on the connection
 * parameters the kernel itself uses. Null when it cannot be read: the boot then
 * decides, and a failure there still rebuilds the caches.
 */
function readDatabaseVersion(): ?string
{
    $host = Thelia\Core\TheliaKernel::resolveEnv('DATABASE_HOST');

    if (null === $host) {
        return null;
    }

    try {
        $connection = new PDO(
            sprintf(
                'mysql:host=%s;dbname=%s;port=%s',
                $host,
                Thelia\Core\TheliaKernel::resolveEnv('DATABASE_NAME', ''),
                Thelia\Core\TheliaKernel::resolveEnv('DATABASE_PORT', '3306'),
            ),
            Thelia\Core\TheliaKernel::resolveEnv('DATABASE_USER', ''),
            Thelia\Core\TheliaKernel::resolveEnv('DATABASE_PASSWORD', ''),
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
        );
        $version = $connection->query("SELECT `value` FROM `config` WHERE `name` = 'thelia_version'")->fetchColumn();
    } catch (Throwable) {
        return null;
    }

    return false === $version || null === $version ? null : (string) $version;
}

/**
 * The compiled container and the generated Propel models of one environment.
 *
 * Booting on them is what the removal prevents, so a directory that cannot be
 * moved out of the way stops the script before anything else runs. Files that
 * belong to another user (the web server, on a live shop) are left behind in the
 * renamed directory, where nothing loads them, and the script carries on.
 */
function removeCompiledEnvironment(string $environment): void
{
    require_once __DIR__.\DIRECTORY_SEPARATOR.'CompiledDirectoryRemover.php';

    $remover = new Thelia\Setup\CompiledDirectoryRemover();

    foreach ([THELIA_CACHE_DIR.$environment, THELIA_ROOT.'var'.DS.'propel'.DS.$environment] as $compiledDirectory) {
        if (!is_dir($compiledDirectory)) {
            continue;
        }

        cliOutput(sprintf('Removing : %s', $compiledDirectory), 'info');

        try {
            $leftover = $remover->remove($compiledDirectory);
        } catch (RuntimeException $exception) {
            cliOutput('Update aborted, the database was not changed : '.$exception->getMessage(), 'error');
            exit(8);
        }

        if (null !== $leftover) {
            $owner = Thelia\Setup\CompiledDirectoryRemover::ownerOf(
                Thelia\Setup\CompiledDirectoryRemover::directoryKeepingFiles($leftover),
            );
            cliOutput(sprintf(
                'Some files of %s belong to %s and could not be deleted. They were moved to %s, '
                .'which is never loaded, and the update goes on. Delete them as that user: sudo -u %s rm -rf %s',
                $compiledDirectory,
                $owner,
                $leftover,
                $owner,
                escapeshellarg($leftover),
            ), 'warning');
        }
    }
}

/**
 * The kernel did not boot on caches the script had just removed. On a live shop
 * this is the web server recreating the cache directory under its own user while
 * the script runs, which the script cannot write to. Nothing has touched the
 * database yet, so the update stops with the code a deployment can test, and with
 * the command that clears the way.
 */
function abortOnBootFailure(Throwable $bootFailure, string $environment): never
{
    $cacheDirectory = THELIA_CACHE_DIR.$environment;
    $message = sprintf('Update aborted, the database was not changed : the kernel could not boot (%s).', $bootFailure->getMessage());

    if (is_dir($cacheDirectory) && !is_writable($cacheDirectory)) {
        require_once __DIR__.\DIRECTORY_SEPARATOR.'CompiledDirectoryRemover.php';

        $owner = Thelia\Setup\CompiledDirectoryRemover::ownerOf($cacheDirectory);
        $message .= sprintf(
            ' %s was recreated by %s while the script ran, usually by the web server serving the shop. '
            .'Put the shop in maintenance or stop its web server, remove the directory as that user, '
            .'then run this script again: sudo -u %s rm -rf %s',
            $cacheDirectory,
            $owner,
            $owner,
            escapeshellarg($cacheDirectory),
        );
    } else {
        $message .= ' Fix the cause above, then run this script again.';
    }

    cliOutput($message, 'error');
    exit(8);
}

function joinPaths()
{
    $args = func_get_args();
    $paths = [];

    foreach ($args as $arg) {
        $paths[] = trim($arg, '/\\');
    }

    $path = implode(\DIRECTORY_SEPARATOR, $paths);

    if ('/' === substr($args[0], 0, 1)) {
        $path = \DIRECTORY_SEPARATOR.$path;
    }

    return $path;
}

/*
 * The update scripts write the config table in SQL (3.4.0.sql stores thelia_version and
 * last_float_line_rounding_order_id), and so does a restored backup. Neither dispatches the
 * event that drops the shared configuration entry, and with THELIA_CACHE_DSN that entry lives
 * in a remote cache that removing the cache directory does not reach: every process would go
 * on reading the settings of the previous release until a setting is saved. The next request
 * rebuilds the entry from the database.
 */
function dropSharedConfiguration(App\Kernel $kernel): void
{
    try {
        $kernel->getContainer()->get(Thelia\Core\Cache\ConfigCacheService::class)->dropSharedEntry();
    } catch (Throwable $failure) {
        cliOutput(sprintf(
            'The shared configuration cache could not be dropped (%s): delete its "%s" entry by hand, or save any configuration variable in the back office.',
            $failure->getMessage(),
            Thelia\Core\Cache\ConfigCacheService::CACHE_KEY,
        ), 'warning');
    }
}

function cliOutput($message, $type = null): void
{
    switch ($type) {
        case 'success':
            $color = "\033[0;32m";
            break;
        case 'info':
            $color = "\033[0;34m";
            break;
        case 'error':
            $color = "\033[0;31m";
            break;
        case 'warning':
            $color = "\033[1;33m";
            break;
        default:
            $color = "\033[0m";
    }

    echo \PHP_EOL.$color.$message."\033[0m".\PHP_EOL;
}
