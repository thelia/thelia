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

use Thelia\Core\Translation\Translator;

enum PackagingCode: string
{
    case BOX = 'box';
    case CARTON = 'carton';
    case PACK = 'pack';
    case CASE = 'case';
    case BAG = 'bag';
    case CRATE = 'crate';
    case PALLET = 'pallet';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $packagingCode): string => $packagingCode->value, self::cases());
    }

    public function label(?string $locale = null): string
    {
        try {
            return Translator::getInstance()->trans($this->value, [], null, $locale);
        } catch (\RuntimeException) {
            return $this->value;
        }
    }
}
