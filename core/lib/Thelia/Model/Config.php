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

namespace Thelia\Model;

use Propel\Runtime\Connection\ConnectionInterface;
use Thelia\Core\Security\Encryption\StoredSecret;
use Thelia\Model\Base\Config as BaseConfig;
use Thelia\Model\Map\ConfigTableMap;

class Config extends BaseConfig
{
    /**
     * The environment variable a configuration name is overridden by:
     * 'active-front-template' is overridden by ACTIVE_FRONT_TEMPLATE.
     */
    public static function getEnvNameFor(string $configName): string
    {
        return str_replace(['.', '-'], '_', strtoupper($configName));
    }

    public function getEnvName()
    {
        return self::getEnvNameFor((string) $this->getName());
    }

    /**
     * The stored value, ignoring any environment override. An override belongs to
     * the process that declares it, so this is the only value a cache shared by
     * several processes may hold.
     */
    public function getStoredValue(): ?string
    {
        return parent::getValue();
    }

    /**
     * The value in clear: a secret (ConfigQuery::SECRET_NAMES) is stored encrypted.
     */
    public function getValue(): ?string
    {
        if ($this->isOverriddenInEnv()) {
            return $_ENV[$this->getEnvName()];
        }

        return $this->holdsASecret() ? StoredSecret::open(parent::getValue()) : parent::getValue();
    }

    /**
     * The value the admin API reads: empty for a secret.
     */
    public function getValueForApi(): string
    {
        return $this->holdsASecret() ? '' : (string) parent::getValue();
    }

    /**
     * The value the admin API writes: a secret is replaced by a new value, never blanked
     * by a write that sends back the empty value it read.
     */
    public function setValueForApi(string $value): static
    {
        if ('' === $value && $this->holdsASecret() && !$this->isNew()) {
            return $this;
        }

        return $this->setValue($value);
    }

    public function preSave(?ConnectionInterface $con = null): bool
    {
        if ($this->isColumnModified(ConfigTableMap::COL_VALUE) && $this->holdsASecret()) {
            $this->value = (string) StoredSecret::seal($this->value);
        }

        return parent::preSave($con);
    }

    private function holdsASecret(): bool
    {
        return ConfigQuery::isSecretName((string) $this->getName());
    }

    public function isOverriddenInEnv(): bool
    {
        return isset($_ENV[$this->getEnvName()]);
    }
}
