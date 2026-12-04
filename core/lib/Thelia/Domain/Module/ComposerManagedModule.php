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

namespace Thelia\Domain\Module;

/**
 * Tells whether Composer installed a module directory. Composer owns the files
 * of such a module: removing them leaves composer.json and composer.lock
 * requiring a package that is gone, and the next `composer install` puts the
 * module back. Its code leaves with `composer remove`, never with a delete in
 * the back office.
 */
final readonly class ComposerManagedModule
{
    public function __construct(private string $vendorDirectory)
    {
    }

    /**
     * A module directory that sits under the vendor directory. The directory itself
     * is not resolved: a package Composer installed from a `path` repository is a
     * link under vendor/ to a directory elsewhere, and it is still Composer's.
     */
    public function isManaged(string $moduleDirectory): bool
    {
        $location = $this->location($moduleDirectory);
        $vendor = realpath($this->vendorDirectory);

        if (null === $location || false === $vendor) {
            return false;
        }

        return str_starts_with($location.\DIRECTORY_SEPARATOR, rtrim($vendor, \DIRECTORY_SEPARATOR).\DIRECTORY_SEPARATOR);
    }

    /**
     * The name of the Composer package of the module: the one Composer recorded
     * for that install path, else the one its composer.json declares. Null when
     * the module is not managed by Composer or when neither names it.
     */
    public function packageName(string $moduleDirectory): ?string
    {
        if (!$this->isManaged($moduleDirectory)) {
            return null;
        }

        return $this->installedPackageAt((string) $this->location($moduleDirectory))
            ?? $this->declaredPackage($moduleDirectory);
    }

    /**
     * The path of the module directory with its parents resolved and the directory
     * itself left as it is, or null when it does not exist.
     */
    private function location(string $moduleDirectory): ?string
    {
        $directory = rtrim($moduleDirectory, \DIRECTORY_SEPARATOR);

        if (!file_exists($directory) && !is_link($directory)) {
            return null;
        }

        $parent = realpath(\dirname($directory));

        return false === $parent ? null : $parent.\DIRECTORY_SEPARATOR.basename($directory);
    }

    private function installedPackageAt(string $location): ?string
    {
        $vendor = rtrim($this->vendorDirectory, \DIRECTORY_SEPARATOR);
        $installed = $this->readJson($vendor.\DIRECTORY_SEPARATOR.'composer'.\DIRECTORY_SEPARATOR.'installed.json');
        $packages = $installed['packages'] ?? $installed;

        if (!\is_array($packages)) {
            return null;
        }

        foreach ($packages as $package) {
            if (!\is_array($package) || !\is_string($package['name'] ?? null) || !\is_string($package['install-path'] ?? null)) {
                continue;
            }

            $installPath = $this->location($vendor.\DIRECTORY_SEPARATOR.'composer'.\DIRECTORY_SEPARATOR.$package['install-path']);

            if ($installPath === $location) {
                return $package['name'];
            }
        }

        return null;
    }

    private function declaredPackage(string $moduleDirectory): ?string
    {
        $name = $this->readJson(rtrim($moduleDirectory, \DIRECTORY_SEPARATOR).\DIRECTORY_SEPARATOR.'composer.json')['name'] ?? null;

        return \is_string($name) && '' !== $name ? $name : null;
    }

    /**
     * @return array<mixed>|null
     */
    private function readJson(string $file): ?array
    {
        if (!is_file($file)) {
            return null;
        }

        try {
            $data = json_decode((string) file_get_contents($file), true, 512, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        return \is_array($data) ? $data : null;
    }
}
