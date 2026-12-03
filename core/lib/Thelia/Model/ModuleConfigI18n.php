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
use Thelia\Model\Base\ModuleConfigI18n as BaseModuleConfigI18n;
use Thelia\Model\Map\ModuleConfigI18nTableMap;
use Thelia\Model\Tools\I18nTimestampableTrait;
use Thelia\Module\ModuleSecretSettings;

/**
 * The value of a module setting in one locale. A setting the module declares as a secret
 * (BaseModule::getSecretConfigNames()) is encrypted before it is saved; ModuleConfigQuery
 * decrypts it for the module, the admin API never reads it back.
 */
class ModuleConfigI18n extends BaseModuleConfigI18n
{
    use I18nTimestampableTrait;

    public function preSave(?ConnectionInterface $con = null): bool
    {
        if ($this->isColumnModified(ModuleConfigI18nTableMap::COL_VALUE) && $this->holdsASecret()) {
            // The admin API reads no value for a secret: a write that sends none back keeps it.
            $this->value = null === $this->value && !$this->isNew()
                ? ModuleConfigI18nQuery::create()->filterById($this->getId())->filterByLocale($this->getLocale())->select('Value')->findOne($con)
                : StoredSecret::seal($this->value);
        }

        return parent::preSave($con);
    }

    private function holdsASecret(): bool
    {
        $config = $this->getModuleConfig();

        return null !== $config && ModuleSecretSettings::isSecret((int) $config->getModuleId(), (string) $config->getName());
    }
}
