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
use Thelia\Model\Base\SaleUnitModuleConfig as BaseSaleUnitModuleConfig;
use Thelia\Model\Map\SaleUnitModuleConfigTableMap;
use Thelia\Module\ModuleSecretSettings;

/**
 * A value a sale unit gives a module setting, read by BaseModule::getConfigValue()
 * instead of the national value while the configuration of that unit is in scope.
 */
class SaleUnitModuleConfig extends BaseSaleUnitModuleConfig
{
    /**
     * The value the admin API reads: none for a secret.
     */
    public function getValueForApi(): ?string
    {
        return $this->holdsASecret() ? null : $this->getValue();
    }

    /**
     * The value the admin API writes: a secret is replaced by a new value, never
     * blanked by a write that does not send one.
     */
    public function setValueForApi(?string $value): static
    {
        if (null === $value && $this->holdsASecret()) {
            return $this;
        }

        return $this->setValue($value);
    }

    /**
     * A value marked secret, or one of a setting the module declares as a secret, is
     * encrypted before it is saved.
     */
    public function preSave(?ConnectionInterface $con = null): bool
    {
        if ($this->isColumnModified(SaleUnitModuleConfigTableMap::COL_VALUE) || $this->isColumnModified(SaleUnitModuleConfigTableMap::COL_SECRET)) {
            if ($this->holdsASecret()) {
                $this->value = StoredSecret::seal($this->value);
            }
        }

        return parent::preSave($con);
    }

    public function postSave(?ConnectionInterface $con = null): void
    {
        ModuleConfigQuery::resetConfigCache();

        parent::postSave($con);
    }

    public function postDelete(?ConnectionInterface $con = null): void
    {
        ModuleConfigQuery::resetConfigCache();

        parent::postDelete($con);
    }

    private function holdsASecret(): bool
    {
        return true === $this->getSecret() || ModuleSecretSettings::isSecret((int) $this->getModuleId(), (string) $this->getName());
    }
}
