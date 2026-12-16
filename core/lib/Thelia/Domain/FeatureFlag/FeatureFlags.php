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

use Propel\Runtime\Exception\ExceptionInterface as PropelExceptionInterface;
use Thelia\Domain\FeatureFlag\Exception\FeatureFlagNotEditableException;
use Thelia\Domain\FeatureFlag\Exception\UnknownFeatureFlagException;
use Thelia\Model\ConfigQuery;

/**
 * Reads and switches the feature flags.
 *
 * The value of a flag is, by priority: the environment variable FEATURE_FLAG_<KEY>, then
 * the store setting feature_flag.<key> for a flag the merchant may switch, then the
 * default of the flag. Each source holds yes or no ("1", "true", "on", "yes" or "0",
 * "false", "off", "no"); "0" is a value, so a flag switched off stays off whatever its
 * default, and an empty or unreadable value leaves the decision to the next source.
 *
 * Nothing here depends on a request: a command, a worker and a page read the same value.
 * The store setting comes from the snapshot of the configuration ConfigQuery keeps for
 * the request, so reading a flag again costs no query; before the database can be
 * reached (kernel boot, installation), the flag reads as its default.
 */
final readonly class FeatureFlags
{
    private const array TRUE_VALUES = ['1', 'true', 'on', 'yes'];

    private const array FALSE_VALUES = ['0', 'false', 'off', 'no'];

    public function __construct(
        private FeatureFlagRegistry $registry,
    ) {
    }

    /**
     * @throws UnknownFeatureFlagException
     */
    public function isEnabled(string $key): bool
    {
        return $this->stateOf($key)->enabled;
    }

    /**
     * @throws UnknownFeatureFlagException
     */
    public function stateOf(string $key): FeatureFlagState
    {
        $flag = $this->registry->get($key);

        $fromEnvironment = self::toBool(self::environmentValue($flag->environmentVariable()));

        if (null !== $fromEnvironment) {
            return new FeatureFlagState($flag, $fromEnvironment, FeatureFlagSource::ENVIRONMENT);
        }

        if ($flag->editableByMerchant) {
            $fromStoreSetting = self::toBool(self::storeSettingValue($flag));

            if (null !== $fromStoreSetting) {
                return new FeatureFlagState($flag, $fromStoreSetting, FeatureFlagSource::STORE_SETTING);
            }
        }

        return new FeatureFlagState($flag, $flag->defaultValue, FeatureFlagSource::DEFAULT);
    }

    /**
     * @return list<FeatureFlagState> every declared flag, in key order
     */
    public function states(): array
    {
        return array_map(
            fn (FeatureFlag $flag): FeatureFlagState => $this->stateOf($flag->key),
            array_values($this->registry->all()),
        );
    }

    /**
     * Writes the store setting of a flag the merchant may switch. It applies from the next
     * read, without a restart: writing the configuration drops the cache every process shares.
     * An environment variable set for the flag still wins over it.
     *
     * @throws UnknownFeatureFlagException
     * @throws FeatureFlagNotEditableException for a technical flag
     */
    public function set(string $key, bool $enabled): void
    {
        $flag = $this->registry->get($key);

        if (!$flag->editableByMerchant) {
            throw new FeatureFlagNotEditableException($flag->key, $flag->environmentVariable());
        }

        // Hidden: the flag is switched from its own screen, not among the system variables.
        ConfigQuery::write($flag->configName(), $enabled ? '1' : '0', false, true);
    }

    private static function environmentValue(string $name): ?string
    {
        // The order Symfony reads an environment variable in: a variable set on the server
        // reaches $_SERVER or getenv() only, a .env file fills $_ENV.
        $value = $_ENV[$name] ?? $_SERVER[$name] ?? getenv($name);

        return \is_scalar($value) ? (string) $value : null;
    }

    private static function storeSettingValue(FeatureFlag $flag): ?string
    {
        try {
            // The variable was read first and held nothing usable: ConfigQuery::read() would
            // hand that same value back, since a variable set in $_ENV overrides the setting.
            $value = ConfigQuery::readIgnoringEnvironment($flag->configName());
        } catch (PropelExceptionInterface|\PDOException) {
            // No database yet: the kernel is booting, or the shop is being installed.
            return null;
        }

        return \is_scalar($value) ? (string) $value : null;
    }

    private static function toBool(?string $value): ?bool
    {
        $value = strtolower(trim((string) $value));

        return match (true) {
            \in_array($value, self::TRUE_VALUES, true) => true,
            \in_array($value, self::FALSE_VALUES, true) => false,
            default => null,
        };
    }
}
