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

namespace Thelia\Domain\Search\Log;

final readonly class PersonalDataInSearchTerm
{
    private const string EMAIL = '/[^\s@]+@[^\s@]+\.[^\s@]+/u';
    private const string INTERNATIONAL_PHONE = '/(?<![\w+])(?:\+|00)\s?\d(?:[\s.\-()]*\d){7,14}(?!\w)/u';
    private const string PRODUCT_CODE = '/(?<![\w+])(?:\d{8}|\d{12,14})(?!\w)/u';
    private const string FRENCH_PHONE = '/(?<![\w+])0[1-9](?:[\s.\-]?\d{2}){4}(?!\w)/u';

    public static function found(string $term): bool
    {
        $term = preg_replace(self::PRODUCT_CODE, ' ', $term) ?? $term;

        return 1 === preg_match(self::EMAIL, $term)
            || 1 === preg_match(self::INTERNATIONAL_PHONE, $term)
            || 1 === preg_match(self::FRENCH_PHONE, $term);
    }
}
