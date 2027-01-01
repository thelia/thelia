<?php

declare(strict_types=1);

/*
 * PHPUnit extension of the test impact map: records, for each test class, the
 * methods of the project it executes (see .github/workflows/test-impact-map.yml).
 *
 * Nothing here runs unless THELIA_TEST_IMPACT=1 is set and the pcov extension is
 * loaded and enabled: the file can be required in any PHPUnit run without effect.
 *
 * How a run is recorded:
 *   - bootstrap.php starts pcov, loads the bootstrap of the suite, and hands over
 *     what it executed (the "bootstrap" bucket);
 *   - the extension then collects the coverage at three moments and attributes it:
 *       start of a test class   -> bootstrap bucket (data providers, autoloading)
 *       end of a test           -> the class of the test
 *       end of a test class     -> the class (afterClass hooks)
 *     after each collection the coverage is cleared, so that a test only owns what
 *     it executed itself;
 *   - at the end of the run, the classes and edges are written to one JSON part,
 *     which merge.php combines with the parts of the other processes.
 *
 * A unit is a method or a function of a PHP file. Code outside any of them (class
 * body, constants, attributes) is the unit "#outside". A compiled Twig template is
 * reported as its source template, with no unit (a template is a whole).
 */

namespace Thelia\TestImpact;

use PHPUnit\Event\Code\TestMethod;
use PHPUnit\Event\Test\Errored;
use PHPUnit\Event\Test\ErroredSubscriber;
use PHPUnit\Event\Test\Failed;
use PHPUnit\Event\Test\FailedSubscriber;
use PHPUnit\Event\Test\Finished as TestFinished;
use PHPUnit\Event\Test\FinishedSubscriber as TestFinishedSubscriber;
use PHPUnit\Event\Test\MarkedIncomplete;
use PHPUnit\Event\Test\MarkedIncompleteSubscriber;
use PHPUnit\Event\Test\Prepared;
use PHPUnit\Event\Test\PreparedSubscriber;
use PHPUnit\Event\Test\Skipped;
use PHPUnit\Event\Test\SkippedSubscriber;
use PHPUnit\Event\TestRunner\ExecutionFinished;
use PHPUnit\Event\TestRunner\ExecutionFinishedSubscriber;
use PHPUnit\Event\TestSuite\Finished as SuiteFinished;
use PHPUnit\Event\TestSuite\FinishedSubscriber as SuiteFinishedSubscriber;
use PHPUnit\Event\TestSuite\Started as SuiteStarted;
use PHPUnit\Event\TestSuite\StartedSubscriber as SuiteStartedSubscriber;
use PHPUnit\Runner\Extension\Extension as PhpUnitExtension;
use PHPUnit\Runner\Extension\Facade;
use PHPUnit\Runner\Extension\ParameterCollection;
use PHPUnit\TextUI\Configuration\Configuration;

/**
 * Turns an absolute path into the key of the map: relative to the project root,
 * or `<package>:<path in the package>` for a theme or a module, so that a theme
 * cloned under templates/ or installed under vendor/ has the same key.
 */
final class Paths
{
    private const OUTSIDE_PACKAGE = 'thelia/core';

    /** @var array<string, string> real path of the package => package name, longest first */
    private array $packages = [];

    /** @var array<string, ?string> */
    private array $keys = [];

    /** @var array<string, list<string>> compiled Twig file => keys of its source template */
    private array $templates = [];

    /** @var ?array<string, list<string>> base name of a template => real paths of the templates with that name */
    private ?array $templateIndex = null;

    private int $unresolvedTemplates = 0;

    public function __construct(private readonly string $root)
    {
        $installed = $this->root.'/vendor/composer/installed.json';
        $list = is_file($installed) ? (json_decode((string) file_get_contents($installed), true)['packages'] ?? []) : [];
        foreach ($list as $package) {
            $real = realpath($this->root.'/vendor/composer/'.($package['install-path'] ?? '-'));
            if (false !== $real && self::OUTSIDE_PACKAGE !== $package['name']) {
                $this->packages[$real] = $package['name'];
            }
        }
        uksort($this->packages, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
    }

    /**
     * @return array<string, string> package name => commit it was installed at
     */
    public function revisions(): array
    {
        $installed = $this->root.'/vendor/composer/installed.json';
        $list = is_file($installed) ? (json_decode((string) file_get_contents($installed), true)['packages'] ?? []) : [];
        $revisions = [];
        foreach ($list as $package) {
            $revisions[$package['name']] = $package['source']['reference'] ?? $package['dist']['reference'] ?? 'unknown';
        }

        return $revisions;
    }

    public function packageOf(string $key): ?string
    {
        $position = strpos($key, ':');

        return false === $position ? null : substr($key, 0, $position);
    }

    /**
     * Keys of a file the code coverage reported: its own, or those of the source
     * template for a compiled Twig template. Empty for a file the map ignores.
     *
     * @return list<string>
     */
    public function keysOfExecuted(string $file): array
    {
        $real = realpath($file);
        if (false === $real) {
            return [];
        }
        if ($this->isCompiledTemplate($real)) {
            return $this->templates[$real] ??= $this->sourcesOfCompiledTemplate($real);
        }

        return [$this->keyOf($real)];
    }

    public function unresolvedTemplates(): int
    {
        return $this->unresolvedTemplates;
    }

    public function isCompiledTemplate(string $file): bool
    {
        return str_contains($file, '/var/cache/') && str_contains($file, '/twig/');
    }

    public function keyOf(string $path): string
    {
        $real = realpath($path) ?: $path;

        return $this->keys[$real] ??= $this->computeKey($real);
    }

    private function computeKey(string $real): string
    {
        foreach ($this->packages as $directory => $name) {
            if (str_starts_with($real, $directory.'/')) {
                return $name.':'.substr($real, strlen($directory) + 1);
            }
        }

        return str_starts_with($real, $this->root.'/') ? substr($real, strlen($this->root) + 1) : $real;
    }

    /**
     * A compiled template says where it comes from in getSourceContext(): the path
     * itself in `new Source("", "name", "/absolute/path.twig")` (Twig before 3.21),
     * or only its name in `Source::createWithLazyPath("", "@Namespace/name.twig", ...)`.
     * A name is looked up among the templates of the project: when several share the
     * name, all of them are returned (selecting too much is the safe error).
     *
     * @return list<string>
     */
    private function sourcesOfCompiledTemplate(string $compiled): array
    {
        $code = (string) file_get_contents($compiled);
        $string = '"((?:[^"\\\\]|\\\\.)*)"';
        if (1 === preg_match('/function getSourceContext\(\)[^{]*\{\s*return new Source\(.*?,\s*"(?:[^"\\\\]|\\\\.)*",\s*'.$string.'\)/s', $code, $match)) {
            $source = stripcslashes($match[1]);
            if ('' !== $source && is_file($source)) {
                return [$this->keyOf($source)];
            }
        }
        if (1 === preg_match('/createWithLazyPath\(\s*"(?:[^"\\\\]|\\\\.)*",\s*'.$string.'/', $code, $match)) {
            $name = stripcslashes($match[1]);
            $relative = str_starts_with($name, '@') ? substr($name, (int) strpos($name, '/') + 1) : $name;
            $keys = [];
            foreach ($this->templateIndex()[basename($relative)] ?? [] as $path) {
                if (str_ends_with($path, '/'.ltrim($relative, '/'))) {
                    $keys[$this->keyOf($path)] = true;
                }
            }
            if ([] !== $keys) {
                return array_keys($keys);
            }
        }
        ++$this->unresolvedTemplates;

        return [];
    }

    /**
     * @return array<string, list<string>>
     */
    private function templateIndex(): array
    {
        if (null === $this->templateIndex) {
            $this->templateIndex = [];
            foreach (['templates', 'vendor/thelia/modules', 'local/modules', 'core', 'src'] as $directory) {
                if (!is_dir($this->root.'/'.$directory)) {
                    continue;
                }
                $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root.'/'.$directory, \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::FOLLOW_SYMLINKS));
                foreach ($files as $file) {
                    if (str_ends_with($file->getFilename(), '.twig') && false !== ($real = $file->getRealPath())) {
                        $this->templateIndex[$file->getFilename()][$real] = $real;
                    }
                }
            }
            $this->templateIndex = array_map(array_values(...), $this->templateIndex);
        }

        return $this->templateIndex;
    }
}

/**
 * The units (methods, functions) of a PHP file and the unit each line belongs to.
 */
final class UnitIndex
{
    public const OUTSIDE = '#outside';

    /** @var array<string, array{names: list<string>, lines: array<int, int>}> */
    private static array $cache = [];

    /**
     * @return array{names: list<string>, lines: array<int, int>} names[0] is "#outside"; lines maps a line to an index of names
     */
    public static function of(string $file): array
    {
        return self::$cache[$file] ??= self::build($file);
    }

    /**
     * The units a set of executed lines belongs to.
     *
     * @param array<int|string, int> $lines
     *
     * @return list<string>
     */
    public static function unitsOf(string $file, array $lines): array
    {
        $index = self::of($file);
        $seen = [];
        foreach ($lines as $line => $hits) {
            if ($hits > 0) {
                $seen[$index['lines'][$line] ?? 0] = true;
            }
        }

        return array_map(static fn (int $position): string => $index['names'][$position], array_keys($seen));
    }

    /**
     * @return array{names: list<string>, lines: array<int, int>}
     */
    private static function build(string $file): array
    {
        $names = [self::OUTSIDE];
        $lines = [];
        $source = is_file($file) ? file_get_contents($file) : false;
        if (false === $source) {
            return ['names' => $names, 'lines' => $lines];
        }

        $tokens = token_get_all($source);
        $count = count($tokens);
        $line = 1;
        $depth = 0;
        $parentheses = 0;
        $classes = [];          // [name, depth of the body]
        $pendingClass = null;
        $pendingFunction = null; // [name, first line]
        $function = null;        // [name, first line, depth of the body]
        $modifierLine = null;
        $previous = null;        // previous significant token: id, or the character

        for ($i = 0; $i < $count; ++$i) {
            $token = $tokens[$i];
            if (is_array($token)) {
                [$id, $text, $line] = $token;
                $next = $line + substr_count($text, "\n");
                if (\in_array($id, [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                    $line = $next;
                    continue;
                }
                switch ($id) {
                    case T_PUBLIC:
                    case T_PROTECTED:
                    case T_PRIVATE:
                    case T_STATIC:
                    case T_FINAL:
                    case T_ABSTRACT:
                    case T_READONLY:
                        if (null === $function && null === $modifierLine) {
                            $modifierLine = $line;
                        }
                        break;
                    case T_CLASS:
                    case T_INTERFACE:
                    case T_TRAIT:
                    case T_ENUM:
                        if (null === $function && T_DOUBLE_COLON !== $previous && T_NEW !== $previous) {
                            $name = self::nextName($tokens, $i);
                            $pendingClass = $name;
                        }
                        break;
                    case T_FUNCTION:
                        if (null === $function && null === $pendingFunction) {
                            $name = self::nextName($tokens, $i);
                            // A closure has no name: it belongs to the unit around it.
                            if (null !== $name) {
                                $prefix = [] !== $classes ? $classes[array_key_last($classes)][0].'::' : '';
                                $pendingFunction = [$prefix.$name, $modifierLine ?? $line];
                            }
                        }
                        break;
                    case T_CURLY_OPEN:
                    case T_DOLLAR_OPEN_CURLY_BRACES:
                        ++$depth;
                        break;
                }
                $previous = $id;
                $line = $next;
                continue;
            }

            switch ($token) {
                case '(':
                    ++$parentheses;
                    break;
                case ')':
                    --$parentheses;
                    break;
                case ';':
                    if (0 === $parentheses) {
                        $pendingFunction = null; // abstract or interface method: no body
                        $modifierLine = null;
                    }
                    break;
                case '{':
                    ++$depth;
                    if (null !== $pendingFunction && 0 === $parentheses) {
                        $function = [$pendingFunction[0], $pendingFunction[1], $depth];
                        $pendingFunction = null;
                    } elseif (null !== $pendingClass) {
                        $classes[] = [$pendingClass, $depth];
                        $pendingClass = null;
                    }
                    $modifierLine = null;
                    break;
                case '}':
                    if (null !== $function && $function[2] === $depth) {
                        $position = count($names);
                        $names[] = $function[0];
                        for ($covered = $function[1]; $covered <= $line; ++$covered) {
                            $lines[$covered] = $position;
                        }
                        $function = null;
                    } elseif ([] !== $classes && $classes[array_key_last($classes)][1] === $depth) {
                        array_pop($classes);
                    }
                    --$depth;
                    $modifierLine = null;
                    break;
            }
            $previous = $token;
        }

        return ['names' => $names, 'lines' => $lines];
    }

    /**
     * The name after the keyword at $position, or null when there is none (a
     * closure, an anonymous class), skipping a by-reference marker.
     *
     * @param list<array{0: int, 1: string, 2: int}|string> $tokens
     */
    private static function nextName(array $tokens, int $position): ?string
    {
        for ($i = $position + 1, $count = count($tokens); $i < $count; ++$i) {
            $token = $tokens[$i];
            if (is_array($token) && \in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            if ('&' === $token || (is_array($token) && \in_array($token[0], [T_AMPERSAND_FOLLOWED_BY_VAR_OR_VARARG, T_AMPERSAND_NOT_FOLLOWED_BY_VAR_OR_VARARG], true))) {
                continue;
            }

            // Reserved words are valid method names (list, match...).
            return is_array($token) && 1 === preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $token[1]) ? $token[1] : null;
        }

        return null;
    }
}

/**
 * The state of one run: the pcov calls, and what each test class executed.
 */
final class Recorder
{
    private static ?self $instance = null;

    /** @var array<string, true> files executed before the first test class (key => true) */
    private array $bootstrap = [];

    /** @var array<string, array{id: int, file: string, suite: string, duration: float, opaque: bool}> */
    private array $classes = [];

    /** @var array<string, array<string, list<int>>> file key => unit => ids of the classes, ascending ('' = the whole file) */
    private array $edges = [];

    /** @var list<string> */
    private array $red = [];

    /** @var list<string> */
    private array $skipped = [];

    /** @var array<string, bool> file => does it start a child process */
    private array $opaqueFiles = [];

    private bool $written = false;

    private function __construct(
        private readonly string $root,
        private readonly string $configuration,
        private readonly string $suite,
        private readonly string $output,
        private readonly Paths $paths,
    ) {
    }

    public static function enabled(): bool
    {
        return null !== self::$instance;
    }

    public static function instance(): self
    {
        return self::$instance ?? throw new \LogicException('The test impact recorder is not started.');
    }

    /**
     * Starts the recording when the run asks for it; does nothing otherwise.
     *
     * @param array<string, mixed> $server $_SERVER of the run (the configuration copy sets the THELIA_TEST_IMPACT_* entries)
     */
    public static function start(array $server): void
    {
        if ('1' !== (getenv('THELIA_TEST_IMPACT') ?: '') || !function_exists('pcov\start') || !filter_var(ini_get('pcov.enabled'), FILTER_VALIDATE_BOOLEAN)) {
            return;
        }
        $root = (string) ($server['THELIA_TEST_IMPACT_ROOT'] ?? '');
        $output = (string) ($server['THELIA_TEST_IMPACT_OUTPUT'] ?? '');
        if ('' === $root || '' === $output) {
            return;
        }
        self::$instance = new self($root, (string) ($server['THELIA_TEST_IMPACT_CONFIG'] ?? ''), (string) ($server['THELIA_TEST_IMPACT_SUITE'] ?? ''), $output, new Paths($root));
        \pcov\start();
    }

    /**
     * What the code executed since the last clear(), as file key => units (null for a
     * template, which is a whole). Stops the collection: call resume() after clear().
     *
     * @return array<string, ?list<string>>
     */
    public function collect(): array
    {
        \pcov\stop();
        $waiting = \pcov\waiting();
        $executed = [];
        if ([] === $waiting) {
            return $executed;
        }
        foreach (\pcov\collect(\pcov\inclusive, $waiting) as $file => $lines) {
            $keys = $this->paths->keysOfExecuted($file);
            if ([] === $keys) {
                continue;
            }
            $units = $this->paths->isCompiledTemplate($file)
                ? (\in_array(true, array_map(static fn (int $hits): bool => $hits > 0, $lines), true) ? null : [])
                : UnitIndex::unitsOf($file, $lines);
            if ([] !== $units) {
                foreach ($keys as $key) {
                    $executed[$key] = $units;
                }
            }
        }

        return $executed;
    }

    public function clear(): void
    {
        \pcov\clear();
    }

    public function resume(): void
    {
        \pcov\start();
    }

    /**
     * @param array<string, ?list<string>> $executed
     */
    public function toBootstrap(array $executed): void
    {
        foreach ($executed as $key => $units) {
            $this->bootstrap[$key] = true;
        }
    }

    /**
     * @param array<string, ?list<string>> $executed
     */
    public function attribute(string $class, string $classFile, array $executed): void
    {
        $id = $this->classId($class, $classFile);
        foreach ($executed as $key => $units) {
            foreach ($units ?? [''] as $unit) {
                $list = &$this->edges[$key][$unit];
                if (null === $list || $id !== $list[array_key_last($list)]) {
                    $list[] = $id;
                }
                unset($list);
            }
        }
    }

    public function addDuration(string $class, string $classFile, float $seconds): void
    {
        $this->classes[$class] ??= $this->newClass($class, $classFile);
        $this->classes[$class]['duration'] += $seconds;
    }

    public function markRed(string $name): void
    {
        $this->red[$name] = $name;
    }

    public function markSkipped(string $name): void
    {
        $this->skipped[$name] = $name;
    }

    /**
     * Writes the part. $complete is true only when PHPUnit reached the end of its run: a run
     * that died (fatal error, exit in a test) leaves a part marked incomplete, which merge.php refuses.
     */
    public function write(bool $complete): void
    {
        if ($this->written) {
            return;
        }
        $this->written = true;

        $tests = [];
        foreach ($this->classes as $class) {
            $tests[$class['id']] = [
                'id' => $class['id'],
                'file' => $class['file'],
                'config' => $this->configuration,
                'suite' => $class['suite'],
                'duration_s' => round($class['duration'], 3),
                'opaque' => $class['opaque'],
            ];
        }
        $used = [];
        foreach (array_merge(array_keys($this->edges), array_keys($this->bootstrap), array_column($tests, 'file')) as $key) {
            if (null !== ($package = $this->paths->packageOf($key))) {
                $used[$package] = true;
            }
        }
        $revisions = array_intersect_key($this->paths->revisions(), $used);

        $part = [
            'complete' => $complete,
            'tests' => array_values($tests),
            'edges' => $this->edges,
            'bootstrap' => array_keys($this->bootstrap),
            'red' => array_values($this->red),
            'skipped' => array_values($this->skipped),
            'packages' => $revisions,
            'unresolved_templates' => $this->paths->unresolvedTemplates(),
        ];
        $directory = dirname($this->output);
        if (!is_dir($directory)) {
            mkdir($directory, 0o777, true);
        }
        file_put_contents($this->output, json_encode($part, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    private function classId(string $class, string $classFile): int
    {
        return ($this->classes[$class] ??= $this->newClass($class, $classFile))['id'];
    }

    /**
     * @return array{id: int, file: string, suite: string, duration: float, opaque: bool}
     */
    private function newClass(string $class, string $classFile): array
    {
        $key = $this->paths->keyOf($classFile);
        return [
            'id' => count($this->classes),
            'file' => $key,
            'suite' => '' !== $this->suite ? $this->suite : $this->suiteOf($key),
            'duration' => 0.0,
            // A child process is invisible to pcov: its coverage is lost, so the pipe also selects the class by name.
            'opaque' => $this->startsChildProcess($class, $classFile),
        ];
    }

    /**
     * Whether the class, one of its traits (at any depth) or one of its parents starts a
     * child process. Files of vendor/ are not read: they are the framework's.
     */
    private function startsChildProcess(string $class, string $classFile): bool
    {
        $files = [$classFile => true];
        if (class_exists($class, false)) {
            $reflections = [new \ReflectionClass($class)];
            while (null !== ($reflection = array_pop($reflections))) {
                if (false !== ($file = $reflection->getFileName())) {
                    $files[$file] = true;
                }
                $related = $reflection->getTraits();
                if (false !== ($parent = $reflection->getParentClass())) {
                    $related[] = $parent;
                }
                array_push($reflections, ...array_values($related));
            }
        }
        foreach (array_keys($files) as $file) {
            if (!str_contains($file, '/vendor/') && ($this->opaqueFiles[$file] ??= $this->scansAsOpaque($file))) {
                return true;
            }
        }

        return false;
    }

    private function scansAsOpaque(string $file): bool
    {
        $source = is_file($file) ? (string) file_get_contents($file) : '';

        return 1 === preg_match('/new\s+Process\(|Process::fromShellCommandline|proc_open\(|popen\(|shell_exec\(|passthru\(|(?<![>:\w])(?:exec|system)\(|RunInSeparateProcess|RunTestsInSeparateProcesses/', $source);
    }

    private function suiteOf(string $key): string
    {
        return match (true) {
            str_starts_with($key, 'tests/Unit/') => 'unit',
            str_starts_with($key, 'tests/Integration/') => 'integration',
            str_starts_with($key, 'tests/Api/') => 'api',
            str_starts_with($key, 'tests/Http/Flexy/') => 'http-flexy',
            str_starts_with($key, 'tests/Http/BackOffice/') => 'http-backoffice',
            default => 'other',
        };
    }

}

final class Extension implements PhpUnitExtension
{
    public function bootstrap(Configuration $configuration, Facade $facade, ParameterCollection $parameters): void
    {
        if (!Recorder::enabled()) {
            return;
        }
        $recorder = Recorder::instance();

        // What ran between the bootstrap and now (extensions, test discovery) is boot code too.
        $recorder->toBootstrap($recorder->collect());
        $recorder->clear();
        $recorder->resume();

        $started = new \ArrayObject();
        $facade->registerSubscribers(
            new class($recorder) implements SuiteStartedSubscriber {
                public function __construct(private readonly Recorder $recorder)
                {
                }

                public function notify(SuiteStarted $event): void
                {
                    if (!$event->testSuite()->isForTestClass()) {
                        return;
                    }
                    // Data providers and autoloading ran before this class: they belong to no test.
                    $this->recorder->toBootstrap($this->recorder->collect());
                    $this->recorder->clear();
                    $this->recorder->resume();
                }
            },
            new class($started) implements PreparedSubscriber {
                /** @param \ArrayObject<string, float> $started */
                public function __construct(private readonly \ArrayObject $started)
                {
                }

                public function notify(Prepared $event): void
                {
                    $this->started[$event->test()->id()] = hrtime(true) / 1e9;
                }
            },
            new class($recorder, $started) implements TestFinishedSubscriber {
                /** @param \ArrayObject<string, float> $started */
                public function __construct(private readonly Recorder $recorder, private readonly \ArrayObject $started)
                {
                }

                public function notify(TestFinished $event): void
                {
                    $test = $event->test();
                    $executed = $this->recorder->collect();
                    $this->recorder->clear();
                    $this->recorder->resume();
                    if (!$test instanceof TestMethod) {
                        $this->recorder->toBootstrap($executed);

                        return;
                    }
                    $this->recorder->attribute($test->className(), $test->file(), $executed);
                    if (isset($this->started[$test->id()])) {
                        $this->recorder->addDuration($test->className(), $test->file(), hrtime(true) / 1e9 - $this->started[$test->id()]);
                        unset($this->started[$test->id()]);
                    }
                }
            },
            new class($recorder) implements SuiteFinishedSubscriber {
                public function __construct(private readonly Recorder $recorder)
                {
                }

                public function notify(SuiteFinished $event): void
                {
                    $suite = $event->testSuite();
                    if (!$suite->isForTestClass()) {
                        return;
                    }
                    // afterClass hooks run after the last test of the class.
                    $this->recorder->attribute($suite->className(), $suite->file(), $this->recorder->collect());
                    $this->recorder->clear();
                    $this->recorder->resume();
                }
            },
            new class($recorder) implements FailedSubscriber {
                public function __construct(private readonly Recorder $recorder)
                {
                }

                public function notify(Failed $event): void
                {
                    $test = $event->test();
                    $this->recorder->markRed($test instanceof TestMethod ? $test->className().'::'.$test->methodName() : $test->name());
                }
            },
            new class($recorder) implements ErroredSubscriber {
                public function __construct(private readonly Recorder $recorder)
                {
                }

                public function notify(Errored $event): void
                {
                    $test = $event->test();
                    $this->recorder->markRed($test instanceof TestMethod ? $test->className().'::'.$test->methodName() : $test->name());
                }
            },
            new class($recorder) implements ExecutionFinishedSubscriber {
                public function __construct(private readonly Recorder $recorder)
                {
                }

                public function notify(ExecutionFinished $event): void
                {
                    $this->recorder->write(true);
                }
            },
            new class($recorder) implements SkippedSubscriber {
                public function __construct(private readonly Recorder $recorder)
                {
                }

                public function notify(Skipped $event): void
                {
                    $test = $event->test();
                    $this->recorder->markSkipped($test instanceof TestMethod ? $test->className().'::'.$test->methodName() : $test->name());
                }
            },
            new class($recorder) implements MarkedIncompleteSubscriber {
                public function __construct(private readonly Recorder $recorder)
                {
                }

                public function notify(MarkedIncomplete $event): void
                {
                    $test = $event->test();
                    $this->recorder->markSkipped($test instanceof TestMethod ? $test->className().'::'.$test->methodName() : $test->name());
                }
            },
        );

        // A run that dies (fatal error, exit in a test) leaves what it recorded, marked incomplete.
        register_shutdown_function(static fn () => Recorder::instance()->write(false));
    }
}
