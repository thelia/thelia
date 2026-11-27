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
    private const string PLUS_PHONE = '/(?<![\d+])\+\s?\d(?:[\s.\-()]*\d){7,14}(?!\d)/u';
    private const string DOUBLE_ZERO_PHONE = '/(?<![\w+])00\s?\d(?:[\s.\-()]*\d){7,14}(?!\w)/u';
    private const string BARCODE = '/^(?:\d{8}|\d{12,14})$/';
    private const string FRENCH_PHONE = '/(?<![\w+])(?:0[1-9]|\(0[1-9]\))(?:[\s.\-]?\d{2}){4}(?!\w)/u';

    public static function found(string $term): bool
    {
        $term = \Normalizer::normalize($term, \Normalizer::FORM_KC);

        if (!\is_string($term)) {
            return false;
        }

        return 1 === preg_match(self::EMAIL, $term)
            || 1 === preg_match(self::PLUS_PHONE, $term)
            || 1 === preg_match(self::FRENCH_PHONE, $term)
            || self::doubleZeroPhone($term);
    }

    private static function doubleZeroPhone(string $term): bool
    {
        if (false === preg_match_all(self::DOUBLE_ZERO_PHONE, $term, $matches)) {
            return false;
        }

        foreach ($matches[0] as $number) {
            if (1 !== preg_match(self::BARCODE, $number)) {
                return true;
            }
        }

        return false;
    }
}
