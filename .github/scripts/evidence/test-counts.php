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

// Counts the test methods a change adds and removes, per test level, so that the
// review sees where the tests of a pull request live. A method is counted by its
// name in each changed file, before and after: a renamed method is one removed
// and one added.
//
// Usage: php test-counts.php <base> <head> <output.json>

const LEVELS = [
    'unit' => 'tests/Unit/',
    'integration' => 'tests/Integration/',
    'api' => 'tests/Api/',
    'http' => 'tests/Http/',
];

function git(string ...$arguments): string
{
    $command = 'git '.implode(' ', array_map(escapeshellarg(...), $arguments));
    exec($command, $lines, $status);
    if (0 !== $status) {
        fwrite(\STDERR, "Command failed: $command\n");
        exit(1);
    }

    return implode("\n", $lines);
}

/** @return list<string> */
function testMethods(string $code): array
{
    preg_match_all('/function\s+(test\w*)\s*\(/', $code, $named);
    preg_match_all('/#\[\s*(?:\\\\?PHPUnit\\\\Framework\\\\Attributes\\\\)?Test\s*\][^{;]*?function\s+(\w+)\s*\(/s', $code, $attributed);

    return array_values(array_unique([...$named[1], ...$attributed[1]]));
}

function contentAt(string $revision, string $path): string
{
    exec('git show '.escapeshellarg("$revision:$path").' 2>/dev/null', $lines, $status);

    return 0 === $status ? implode("\n", $lines) : '';
}

if (4 !== $argc) {
    fwrite(\STDERR, "Usage: php test-counts.php <base> <head> <output.json>\n");
    exit(2);
}

[, $base, $head, $output] = $argv;

$levels = array_map(static fn (): array => ['added' => 0, 'removed' => 0], LEVELS);

$paths = array_filter(explode("\n", git('diff', '--name-only', '--no-renames', $base, $head, '--', ...array_values(LEVELS))));
foreach ($paths as $path) {
    if (!str_ends_with($path, '.php')) {
        continue;
    }

    $before = testMethods(contentAt($base, $path));
    $after = testMethods(contentAt($head, $path));

    foreach (LEVELS as $level => $prefix) {
        if (str_starts_with($path, $prefix)) {
            $levels[$level]['added'] += count(array_diff($after, $before));
            $levels[$level]['removed'] += count(array_diff($before, $after));
        }
    }
}

file_put_contents($output, json_encode(['levels' => $levels], \JSON_PRETTY_PRINT)."\n");
