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

namespace Thelia\Domain\Catalog\Quantity;

enum QuantityRuleMode: string
{
    public const string CONFIG_KEY = 'quantity_rule_mode';

    case Refuse = 'refuse';
    case RoundUp = 'round_up';

    public static function fromConfig(?string $value): self
    {
        return self::tryFrom(trim((string) $value)) ?? self::Refuse;
    }
}
