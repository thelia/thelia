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

    public function isManaged(string $moduleDirectory): bool
    {
        $vendor = realpath($this->vendorDirectory);
        $module = realpath($moduleDirectory);

        if (false === $vendor || false === $module) {
            return false;
        }

        return str_starts_with($module.\DIRECTORY_SEPARATOR, rtrim($vendor, \DIRECTORY_SEPARATOR).\DIRECTORY_SEPARATOR);
    }

    /**
     * The name of the Composer package of the module, read from its composer.json,
     * or null when the module is not managed by Composer or names no package.
     */
    public function packageName(string $moduleDirectory): ?string
    {
        if (!$this->isManaged($moduleDirectory)) {
            return null;
        }

        $composerJson = rtrim($moduleDirectory, \DIRECTORY_SEPARATOR).\DIRECTORY_SEPARATOR.'composer.json';

        if (!is_file($composerJson)) {
            return null;
        }

        try {
            $data = json_decode((string) file_get_contents($composerJson), true, 512, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        $name = \is_array($data) ? ($data['name'] ?? null) : null;

        return \is_string($name) && '' !== $name ? $name : null;
    }
}
