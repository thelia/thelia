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
use Symfony\Component\Validator\Constraints\Length;

class QuantityRuleI18n extends I18n
{
    #[Groups([QuantityRule::GROUP_ADMIN_READ, QuantityRule::GROUP_ADMIN_WRITE])]
    #[Length(max: 255, groups: [QuantityRule::GROUP_ADMIN_WRITE])]
    protected ?string $title = null;

    public function getTitle(): ?string
    {
        return $this->title;
    }

    public function setTitle(?string $title): self
    {
        $this->title = $title;

        return $this;
    }
}
