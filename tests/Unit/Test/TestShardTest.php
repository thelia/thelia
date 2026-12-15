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

namespace Thelia\Tests\Unit\Test;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The CI cuts the integration and api suites with bin/test-shard: a test file that
 * belongs to no shard is never played, and the green run does not say so.
 */
final class TestShardTest extends TestCase
{
    private const DURATIONS_FILE = '.github/test-durations.json';

    /**
     * @return iterable<string, array{string, int, bool}>
     */
    public static function suites(): iterable
    {
        yield 'integration by hash' => ['tests/Integration', 3, false];
        yield 'integration by duration' => ['tests/Integration', 3, true];
        yield 'api by hash' => ['tests/Api', 2, false];
        yield 'api by duration' => ['tests/Api', 2, true];
    }

    #[DataProvider('suites')]
    public function testEveryTestFileBelongsToExactlyOneShard(string $directory, int $total, bool $byDuration): void
    {
        $expected = $this->testFiles($directory);
        self::assertNotSame([], $expected);

        $dealt = [];
        for ($index = 1; $index <= $total; ++$index) {
            $shard = $this->shard($directory, $index, $total, $byDuration ? self::DURATIONS_FILE : null);
            self::assertNotSame([], $shard, \sprintf('Shard %d/%d is empty.', $index, $total));
            array_push($dealt, ...$shard);
        }

        sort($dealt, \SORT_STRING);
        self::assertSame($expected, $dealt, 'The shards must hold every test file once and only once.');
    }

    public function testFilesMissingFromTheDurationsFileAreNotLost(): void
    {
        $durationsFile = tempnam(sys_get_temp_dir(), 'durations');
        self::assertNotFalse($durationsFile);
        file_put_contents($durationsFile, '{"tests/Integration/Unknown/NoSuchTest.php": 1.5}');

        try {
            $dealt = [];
            for ($index = 1; $index <= 3; ++$index) {
                array_push($dealt, ...$this->shard('tests/Integration', $index, 3, $durationsFile));
            }
        } finally {
            unlink($durationsFile);
        }

        sort($dealt, \SORT_STRING);
        self::assertSame($this->testFiles('tests/Integration'), $dealt);
    }

    public function testTheSplitByDurationIsEvenAndStable(): void
    {
        $durations = json_decode((string) file_get_contents(self::projectRoot().'/'.self::DURATIONS_FILE), true, 512, \JSON_THROW_ON_ERROR);
        $loads = [];
        for ($index = 1; $index <= 3; ++$index) {
            $shard = $this->shard('tests/Integration', $index, 3, self::DURATIONS_FILE);
            self::assertSame($shard, $this->shard('tests/Integration', $index, 3, self::DURATIONS_FILE));
            $loads[] = array_sum(array_map(static fn (string $file): float => $durations[$file] ?? 0.0, $shard));
        }

        self::assertLessThan(1.05, max($loads) / min($loads), 'The shards must be within 5 % of each other by duration.');
    }

    /**
     * @return list<string>
     */
    private function testFiles(string $directory): array
    {
        $root = self::projectRoot();
        $files = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root.'/'.$directory, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->isFile() && str_ends_with($file->getFilename(), 'Test.php')) {
                $files[] = substr($file->getPathname(), \strlen($root) + 1);
            }
        }
        sort($files, \SORT_STRING);

        return $files;
    }

    /**
     * @return list<string>
     */
    private function shard(string $directory, int $index, int $total, ?string $durationsFile): array
    {
        $command = [\PHP_BINARY, self::projectRoot().'/bin/test-shard', $directory, (string) $index, (string) $total];
        if (null !== $durationsFile) {
            $command[] = '--durations='.(str_starts_with($durationsFile, '/') ? $durationsFile : self::projectRoot().'/'.$durationsFile);
        }

        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]);
        $error = (string) stream_get_contents($pipes[2]);
        $status = proc_close($process);
        self::assertSame(0, $status, 'bin/test-shard failed: '.$error);

        return '' === trim($output) ? [] : explode("\n", trim($output));
    }

    private static function projectRoot(): string
    {
        return \dirname(__DIR__, 3);
    }
}
