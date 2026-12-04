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

namespace Thelia\Domain\Module\Composer;

use Symfony\Component\Process\Process;

class ComposerHelper
{
    /**
     * @param string|null $composerBinary the Composer script to run, vendor/bin/composer of the project by default
     */
    public function __construct(private readonly ?string $composerBinary = null)
    {
    }

    /**
     * @throws \JsonException
     */
    public function getComposerPackagesFromPath(string $path): array
    {
        $composerJsonPath = rtrim($path, '/').'/composer.json';

        if (!file_exists($composerJsonPath)) {
            throw new \InvalidArgumentException(\sprintf("No composer.json find in '%s'", $path));
        }

        return json_decode(file_get_contents($composerJsonPath), true, 512, \JSON_THROW_ON_ERROR);
    }

    public function addNamespaceToBundlesSymfony(string $namespace, array $environnement): void
    {
        $bundlesPath = THELIA_ROOT.'config/bundles.php';

        if (!file($bundlesPath)) {
            throw new \InvalidArgumentException(\sprintf("No bundles.php file found in '%s'", $bundlesPath));
        }

        $bundles = require $bundlesPath;

        if (!isset($bundles[$namespace])) {
            $bundles[$namespace] = $environnement;
            ksort($bundles);
        }

        file_put_contents($bundlesPath, $this->dumpBundlesPhp($bundles));
    }

    public function findFirstClassBundle(string $directory): ?string
    {
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory),
        );

        /** @var \SplFileInfo $file */
        foreach ($iterator as $file) {
            if (!$file->isFile() || 'php' !== $file->getExtension()) {
                continue;
            }

            $content = file_get_contents($file->getRealPath());

            if (!$content) {
                continue;
            }

            if (!preg_match('/namespace\s+([^;]+);/', $content, $nsMatch)) {
                continue;
            }

            if (!preg_match('/class\s+(\w+Bundle)\b/', $content, $classMatch)) {
                continue;
            }

            return $nsMatch[1].'\\'.$classMatch[1];
        }

        return null;
    }

    /**
     * Declare in the composer.json of the project the PSR-4 namespaces of a theme bundle, so that
     * they stay autoloadable whatever the Composer run that dumps the autoloader.
     *
     * The namespaces come from the "autoload" of the composer.json of the theme (Flexy declares
     * "FlexyBundle\\" and "FlexyBundle\\Components\\"). Composer only reads that autoload through the
     * Thelia installer plugin, which gives the package its install path (templates/frontOffice/<name>),
     * and it disables plugins in a non-interactive session run as root without COMPOSER_ALLOW_SUPERUSER:
     * the dump then drops every namespace the project does not declare itself. A theme without
     * composer.json gets the "src/" namespace of its bundle.
     *
     * @param string|null $projectRoot the directory of the project composer.json, THELIA_ROOT by default
     */
    public function addPsr4NamespaceToComposer(
        string $bundleNamespace,
        string $path,
        ?string $projectRoot = null,
    ): void {
        $projectRoot ??= THELIA_ROOT;
        $composerJsonPath = $projectRoot.'composer.json';

        if (!file_exists($composerJsonPath)) {
            throw new \InvalidArgumentException(\sprintf("No composer.json found at '%s'", $composerJsonPath));
        }

        try {
            $composerData = json_decode(file_get_contents($composerJsonPath), true, 512, \JSON_THROW_ON_ERROR);

            $relativePath = str_replace($projectRoot, '', $path);
            $changed = false;

            foreach ($this->themePsr4Namespaces($bundleNamespace, $path) as $namespace => $directories) {
                if (isset($composerData['autoload']['psr-4'][$namespace])) {
                    continue;
                }

                $paths = array_map(
                    static fn (string $directory): string => rtrim($relativePath, '/\\').DS.trim($directory, '/\\').DS,
                    $directories,
                );
                $composerData['autoload']['psr-4'][$namespace] = 1 === \count($paths) ? $paths[0] : $paths;
                $changed = true;
            }

            if ($changed) {
                ksort($composerData['autoload']['psr-4']);

                file_put_contents(
                    $composerJsonPath,
                    json_encode($composerData, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES)."\n",
                );
            }
        } catch (\JsonException $jsonException) {
            throw new \InvalidArgumentException('Invalid JSON in composer.json: '.$jsonException->getMessage(), $jsonException->getCode(), $jsonException);
        }
    }

    /**
     * The bundle namespace always gets its "src/" directory when the theme does not map it itself,
     * and a composer.json of the theme that cannot be read only leaves that namespace.
     *
     * @return array<string, list<string>> the PSR-4 namespaces of the theme, with their directories relative to it
     */
    private function themePsr4Namespaces(string $bundleNamespace, string $path): array
    {
        $namespaces = [];

        $themeComposerPath = rtrim($path, '/\\').DS.'composer.json';
        if (is_file($themeComposerPath)) {
            try {
                $themeData = json_decode((string) file_get_contents($themeComposerPath), true, 512, \JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                $themeData = null;
            }

            $declared = \is_array($themeData) ? ($themeData['autoload']['psr-4'] ?? null) : null;

            foreach (\is_array($declared) ? $declared : [] as $namespace => $directories) {
                $directories = array_values(array_filter((array) $directories, static fn (mixed $directory): bool => \is_string($directory) && '' !== trim($directory, '/\\')));

                if ('' !== $namespace && [] !== $directories) {
                    $namespaces[$namespace] = $directories;
                }
            }
        }

        $namespaceParts = explode('\\', $bundleNamespace);
        array_pop($namespaceParts);
        $namespaces[implode('\\', $namespaceParts).'\\'] ??= ['src'];

        return $namespaces;
    }

    public function findInstalledPackagePathByTypeAndInstallerName(string $packageType, string $installerName): ?string
    {
        $installedJsonPath = THELIA_ROOT.'vendor/composer/installed.json';

        if (!is_file($installedJsonPath)) {
            return null;
        }

        try {
            $installed = json_decode((string) file_get_contents($installedJsonPath), true, 512, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        $packages = $installed['packages'] ?? $installed;

        if (!\is_array($packages)) {
            return null;
        }

        foreach ($packages as $package) {
            if (!\is_array($package)) {
                continue;
            }

            $hasTypeMatch = ($package['type'] ?? null) === $packageType;
            $hasKeywordMatch = isset($package['keywords'])
                && \is_array($package['keywords'])
                && \in_array($packageType, $package['keywords'], true);

            if (!$hasTypeMatch && !$hasKeywordMatch) {
                continue;
            }

            $extra = $package['extra'] ?? null;
            if (!\is_array($extra)) {
                continue;
            }

            if (($extra['installer-name'] ?? null) !== $installerName) {
                continue;
            }

            $installPath = $package['install-path'] ?? null;
            if (!\is_string($installPath) || '' === trim($installPath)) {
                continue;
            }

            $resolvedPath = $this->resolveInstalledJsonPath($installPath);

            return is_dir($resolvedPath) ? $resolvedPath : null;
        }

        return null;
    }

    private function resolveInstalledJsonPath(string $installPath): string
    {
        $baseDir = THELIA_ROOT.'vendor/composer';

        if ($this->isAbsolutePath($installPath)) {
            return $installPath;
        }

        $fullPath = $baseDir.DS.$installPath;
        $realPath = realpath($fullPath);

        return false === $realPath ? $fullPath : $realPath;
    }

    private function isAbsolutePath(string $path): bool
    {
        if ('' === $path) {
            return false;
        }

        if ('/' === $path[0] || '\\' === $path[0]) {
            return true;
        }

        return (bool) preg_match('/^[A-Za-z]:[\\\\\\/]/', $path);
    }

    private function dumpBundlesPhp(array $bundles): string
    {
        // Same layout as Symfony Flex's BundlesConfigurator, so that enabling a
        // theme bundle here and a "composer install" afterwards leave the file
        // byte for byte identical instead of fighting over the blank line.
        $lines = ["<?php\n", "\n", "return [\n"];

        foreach ($bundles as $fqcn => $envs) {
            $envParts = [];

            foreach ($envs as $env => $enabled) {
                $envParts[] = \sprintf("'%s' => ", $env).($enabled ? 'true' : 'false');
            }

            $line = \sprintf('    %s::class => [', $fqcn).implode(', ', $envParts)."],\n";
            $lines[] = $line;
        }

        $lines[] = "];\n";

        return implode('', $lines);
    }

    /**
     * Regenerate the Composer autoloader of the project, so that a theme bundle or a module
     * copied on disk is autoloadable.
     *
     * Composer runs with the PHP binary of the current process: its shebang would otherwise
     * pick the first php of the PATH, which can be an older version than the one running Thelia.
     *
     * @throws \RuntimeException with the Composer output when the dump fails
     */
    public function dumpAutoload(): void
    {
        $process = new Process([\PHP_BINARY, $this->composerBinary ?? THELIA_VENDOR.'bin'.DS.'composer', 'dump-autoload']);
        $process->setTimeout(null);
        $process->run();

        if (!$process->isSuccessful()) {
            throw new \RuntimeException(trim($process->getOutput()."\n".$process->getErrorOutput()));
        }
    }
}
