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

namespace Thelia\Domain\FeatureFlag;

use Thelia\Model\Config;

/**
 * A feature that ships switched off, or on, until it becomes the normal behaviour.
 *
 * A flag announces the version it is removed in: a flag kept forever is a permanent
 * branch in the code, which is what a flag is meant to avoid. On that version the
 * flag goes, with the branch of code it guarded.
 *
 * A flag the merchant may switch is read from the environment, then from the store
 * settings, then from its default. A technical flag is read from the environment
 * only: a feature whose security is not finished must not be opened by a store
 * setting, which an administrator or the admin API can write.
 */
final readonly class FeatureFlag
{
    public const string CONFIG_NAME_PREFIX = 'feature_flag.';

    private const string KEY_PATTERN = '/^[a-z][a-z0-9_]{0,59}$/';

    private const string VERSION_PATTERN = '/^\d+\.\d+(\.\d+)?$/';

    /**
     * @param string $key                lower case letters, digits and underscores: it names the store setting
     *                                   (feature_flag.<key>) and the environment variable (FEATURE_FLAG_<KEY>)
     * @param string $description        what the flag switches, in English, translated in $translationDomain
     * @param string $introducedIn       the version the flag appears in
     * @param string $removedIn          the version the flag and the code it guards are removed in
     * @param bool   $editableByMerchant false for a technical flag, which only an environment variable switches
     */
    public function __construct(
        public string $key,
        public string $description,
        public string $introducedIn,
        public string $removedIn,
        public bool $defaultValue = false,
        public bool $editableByMerchant = false,
        public string $translationDomain = 'core',
    ) {
        if (1 !== preg_match(self::KEY_PATTERN, $key)) {
            throw new \InvalidArgumentException(\sprintf('The feature flag key "%s" must be made of lower case letters, digits and underscores, and start with a letter.', $key));
        }

        if ('' === trim($description)) {
            throw new \InvalidArgumentException(\sprintf('The feature flag "%s" needs a description.', $key));
        }

        foreach (['introducedIn' => $introducedIn, 'removedIn' => $removedIn] as $name => $version) {
            if (1 !== preg_match(self::VERSION_PATTERN, $version)) {
                throw new \InvalidArgumentException(\sprintf('The feature flag "%s" needs a version for %s, such as 3.6 or 3.6.0: "%s" is not one.', $key, $name, $version));
            }
        }

        if (version_compare(self::withPatchNumber($removedIn), self::withPatchNumber($introducedIn), '<=')) {
            throw new \InvalidArgumentException(\sprintf('The feature flag "%s" must be removed in a version after the one it appears in (%s).', $key, $introducedIn));
        }
    }

    public function configName(): string
    {
        return self::CONFIG_NAME_PREFIX.$this->key;
    }

    public function environmentVariable(): string
    {
        return Config::getEnvNameFor($this->configName());
    }

    /**
     * Whether the version given is the one the flag was due to go in, or a later one.
     */
    public function isOverdueIn(string $version): bool
    {
        return version_compare(self::withPatchNumber($version), self::withPatchNumber($this->removedIn), '>=');
    }

    /**
     * version_compare() ranks "3.6.0" above "3.6": both name the same version here.
     */
    private static function withPatchNumber(string $version): string
    {
        return 1 === preg_match('/^\d+\.\d+$/', $version) ? $version.'.0' : $version;
    }
}
