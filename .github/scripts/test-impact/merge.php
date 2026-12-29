<?php

declare(strict_types=1);

/*
 * Combines the parts the recording wrote (one per PHPUnit process) into the test
 * impact map, test-impact-map.json.gz, in the format the gate reads:
 *
 *   php -d memory_limit=-1 merge.php [--verify-suites] <map.json.gz> <part.json>...
 *
 * The commit and run come from the environment of the workflow (GITHUB_SHA,
 * GITHUB_SERVER_URL, GITHUB_REPOSITORY, GITHUB_RUN_ID) and from git (the tree).
 *
 * A part the extension did not close (the run died, or a test called exit) is refused:
 * a partial map would pass for a complete one. --verify-suites, from the directory of the
 * project, also compares the classes of each suite with the *Test.php files of its directory
 * and refuses a map that lacks more than 2 % of them.
 *
 * Exit codes: 0 the map is written; 1 a part is unreadable, empty or incomplete, the
 * suites do not add up, or the map is over the size cap (a map the gate cannot download is no map).
 * The statistics go to the standard output as `name=value` lines.
 */

const MAX_GZIP_BYTES = 25 * 1024 * 1024;
const MAX_MISSING_CLASSES = 0.02;

/** suite name => directory of its tests, as the workflow plays them */
const SUITE_DIRECTORIES = [
    'unit' => 'tests/Unit',
    'integration' => 'tests/Integration',
    'api' => 'tests/Api',
    'http-flexy' => 'tests/Http/Flexy',
    'http-backoffice' => 'tests/Http/BackOffice',
    'theme' => 'templates/backOffice/default-twig/tests',
];

$arguments = array_slice($argv, 1);
$verifySuites = in_array('--verify-suites', $arguments, true);
$arguments = array_values(array_diff($arguments, ['--verify-suites']));
$target = array_shift($arguments);
if (null === $target || [] === $arguments) {
    fwrite(STDERR, "Usage: php merge.php <map.json.gz> <part.json>...\n");
    exit(2);
}

$tests = [];
$units = [];       // file => unit => ids ('' = the whole file)
$bootstrap = [];
$red = [];
$skipped = [];
$packages = [];
$unresolved = 0;

foreach ($arguments as $path) {
    $part = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
    if (!is_array($part) || [] === ($part['tests'] ?? [])) {
        fwrite(STDERR, "::error title=Test impact map::$path is missing, unreadable, or recorded no test\n");
        exit(1);
    }

    if (true !== ($part['complete'] ?? false)) {
        fwrite(STDERR, "::error title=Test impact map::$path is incomplete: the run died or stopped before its end, the map would be partial\n");
        exit(1);
    }

    $offset = count($tests);
    foreach ($part['tests'] as $test) {
        $test['id'] += $offset;
        $tests[] = $test;
    }
    foreach ($part['edges'] as $file => $byUnit) {
        foreach ($byUnit as $unit => $ids) {
            $units[$file][$unit] ??= [];
            array_push($units[$file][$unit], ...array_map(static fn (int $id): int => $id + $offset, $ids));
        }
    }
    foreach ($part['bootstrap'] as $file) {
        $bootstrap[$file] = true;
    }
    foreach ($part['red'] as $name) {
        $red[$name] = true;
    }
    foreach ($part['skipped'] ?? [] as $name) {
        $skipped[$name] = true;
    }
    $packages = array_merge($packages, $part['packages']);
    $unresolved += $part['unresolved_templates'] ?? 0;
}

if ($verifySuites) {
    foreach (SUITE_DIRECTORIES as $suite => $directory) {
        $expected = 0;
        if (is_dir($directory)) {
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS)) as $file) {
                $expected += str_ends_with($file->getFilename(), 'Test.php') ? 1 : 0;
            }
        }
        $recorded = count(array_filter($tests, static fn (array $test): bool => $test['suite'] === $suite));
        if ($recorded < $expected * (1 - MAX_MISSING_CLASSES)) {
            fwrite(STDERR, "::error title=Test impact map::suite $suite: $recorded test classes in the map for $expected *Test.php files in $directory\n");
            exit(1);
        }
    }
}

$files = [];
$edges = 0;
ksort($units);
foreach ($units as $file => $byUnit) {
    $all = [];
    $entry = [];
    foreach ($byUnit as $unit => $ids) {
        $ids = array_values(array_unique($ids));
        sort($ids);
        $all = array_merge($all, $ids);
        if ('' !== $unit) {
            $entry[$unit] = $ids;
        }
    }
    $all = array_values(array_unique($all));
    sort($all);
    $edges += [] === $entry ? count($all) : array_sum(array_map(count(...), $entry));
    ksort($entry);
    $files[$file] = ['all' => $all] + ([] === $entry ? [] : ['units' => $entry]);
}
ksort($packages);

$bootstrapFiles = array_keys($bootstrap);
sort($bootstrapFiles);

$tree = trim((string) shell_exec('git rev-parse "HEAD^{tree}" 2>/dev/null'));
$sha = getenv('GITHUB_SHA') ?: trim((string) shell_exec('git rev-parse HEAD 2>/dev/null'));
$run = getenv('GITHUB_RUN_ID');

$map = [
    'version' => 1,
    'sha' => $sha,
    'tree' => $tree,
    'run_url' => false === $run ? '' : sprintf('%s/%s/actions/runs/%s', getenv('GITHUB_SERVER_URL') ?: 'https://github.com', getenv('GITHUB_REPOSITORY') ?: 'thelia/thelia', $run),
    'php' => PHP_MAJOR_VERSION.'.'.PHP_MINOR_VERSION,
    'created_at' => gmdate('Y-m-d\TH:i:s\Z'),
    'packages' => (object) $packages,
    'tests' => $tests,
    'files' => (object) $files,
    'bootstrap' => $bootstrapFiles,
    'red_at_map' => array_keys($red),
    'skipped_at_map' => array_keys($skipped),
];

$gzip = gzencode(json_encode($map, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), 9);
file_put_contents($target, $gzip);

$opaque = count(array_filter($tests, static fn (array $test): bool => $test['opaque']));
echo 'tests=', count($tests), "\n",
    'files=', count($files), "\n",
    'edges=', $edges, "\n",
    'opaque=', $opaque, "\n",
    'red=', count($red), "\n",
    'skipped=', count($skipped), "\n",
    'bootstrap_files=', count($bootstrap), "\n",
    'unresolved_templates=', $unresolved, "\n",
    'gzip_bytes=', strlen($gzip), "\n";

if (strlen($gzip) > MAX_GZIP_BYTES) {
    fwrite(STDERR, "::error title=Test impact map::the map is ".strlen($gzip)." bytes gzipped, over the cap of ".MAX_GZIP_BYTES."\n");
    exit(1);
}
