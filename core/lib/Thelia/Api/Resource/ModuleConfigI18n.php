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

namespace Thelia\Api\Resource;

use Symfony\Component\Serializer\Annotation\Groups;

class ModuleConfigI18n extends I18n
{
    /**
     * Left out for a setting the module declares as a secret: it is written, never read
     * back (ModuleConfig::hidesTranslatedField()).
     */
    #[Groups([ModuleConfig::GROUP_ADMIN_READ, ModuleConfig::GROUP_ADMIN_WRITE])]
    protected ?string $value = null;

    public function getValue(): ?string
    {
        return $this->value;
    }

    public function setValue(?string $value): self
    {
        $this->value = $value;

        return $this;
    }
}
