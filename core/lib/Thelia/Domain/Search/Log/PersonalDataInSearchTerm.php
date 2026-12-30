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
    private const string DASH = '/[\p{Pd}\x{2212}]/u';
    private const string EMAIL = '/[^\s@]+@[^\s@]+\.[^\s@]+/u';
    private const string SPACED_EMAIL = '/[^\s@]+\s?@\s?[^\s@.]+(?:\s?\.\s?[^\s@.]+)*\s?\.\s?\p{L}{2,}/u';
    private const string PLUS_PHONE = '/(?<![\d+])\+\s?\d(?:[\s.\-\/_()]*\d){7,14}(?!\d)/u';
    private const string DOUBLE_ZERO_PHONE = '/(?<![\d+])00\s?\d(?:[\s.\-\/_()]*\d){7,14}(?!\d)/u';
    private const string BARCODE = '/^(?:\d{8}|\d{12,14})$/';
    private const string FRENCH_PHONE = '/(?<![\d+])(?:0[1-9]|\(0[1-9]\))(?:[\s.\-\/_]?\d{2}){4}(?!\d)/u';
    private const string CARD_NUMBER = '/(?<!\d)\d(?:[\s\-]?\d){12,}(?!\d)/u';
    private const int CARD_MINIMUM_LENGTH = 13;
    private const int CARD_MAXIMUM_LENGTH = 19;
    private const string IBAN = '/(?<![a-z0-9])(?=([a-z]{2}\d{2}(?:[\s\-]?[a-z0-9]){11,30}(?![a-z0-9])))/iu';
    private const int IBAN_MINIMUM_LENGTH = 15;
    private const int IBAN_MAXIMUM_LENGTH = 34;

    public static function found(string $term): bool
    {
        $term = \Normalizer::normalize($term, \Normalizer::FORM_KC);

        if (!\is_string($term)) {
            return true;
        }

        $term = preg_replace(self::DASH, '-', $term);

        if (!\is_string($term)) {
            return true;
        }

        return self::matches(self::EMAIL, $term)
            || self::matches(self::SPACED_EMAIL, $term)
            || self::matches(self::PLUS_PHONE, $term)
            || self::matches(self::FRENCH_PHONE, $term)
            || self::doubleZeroPhone($term)
            || self::cardNumber($term)
            || self::iban($term);
    }

    /**
     * A pattern that fails to run, past the backtracking limit of a long term for instance,
     * counts as found: a term the filter could not read is never logged.
     */
    private static function matches(string $pattern, string $term): bool
    {
        return 0 !== preg_match($pattern, $term);
    }

    private static function doubleZeroPhone(string $term): bool
    {
        if (false === preg_match_all(self::DOUBLE_ZERO_PHONE, $term, $matches)) {
            return true;
        }

        foreach ($matches[0] as $number) {
            if (1 !== preg_match(self::BARCODE, $number)) {
                return true;
            }
        }

        return false;
    }

    private static function cardNumber(string $term): bool
    {
        if (false === preg_match_all(self::CARD_NUMBER, $term, $matches)) {
            return true;
        }

        foreach ($matches[0] as $number) {
            if (1 === preg_match(self::BARCODE, $number)) {
                continue;
            }

            if (self::holdsACardNumber(preg_split('/[\s\-]+/u', $number, -1, \PREG_SPLIT_NO_EMPTY) ?: [])) {
                return true;
            }
        }

        return false;
    }

    /**
     * A card number typed among other digits (its security code, a quantity) is a run of whole
     * groups: every run of groups of card length is checked, a lone barcode group excepted.
     *
     * @param list<string> $groups
     */
    private static function holdsACardNumber(array $groups): bool
    {
        foreach (array_keys($groups) as $first) {
            $digits = '';

            for ($last = $first; $last < \count($groups); ++$last) {
                $digits .= $groups[$last];
                $length = \strlen($digits);

                if ($length > self::CARD_MAXIMUM_LENGTH) {
                    break;
                }

                $loneBarcode = $first === $last && 1 === preg_match(self::BARCODE, $digits);

                if ($length >= self::CARD_MINIMUM_LENGTH && !$loneBarcode && self::passesLuhn($digits)) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function passesLuhn(string $digits): bool
    {
        $sum = 0;
        $double = false;

        for ($position = \strlen($digits) - 1; $position >= 0; --$position) {
            $digit = (int) $digits[$position];

            if ($double) {
                $digit *= 2;
                $digit = $digit > 9 ? $digit - 9 : $digit;
            }

            $sum += $digit;
            $double = !$double;
        }

        return 0 === $sum % 10;
    }

    private static function iban(string $term): bool
    {
        if (false === preg_match_all(self::IBAN, $term, $matches)) {
            return true;
        }

        // Read ahead, not consumed: a reference that starts like an IBAN does not hide the one after it.
        foreach ($matches[1] as $candidate) {
            $iban = '';

            foreach (preg_split('/[\s\-]+/u', strtoupper($candidate), -1, \PREG_SPLIT_NO_EMPTY) ?: [] as $group) {
                $iban .= $group;
                $length = \strlen($iban);

                if ($length > self::IBAN_MAXIMUM_LENGTH) {
                    break;
                }

                if ($length >= self::IBAN_MINIMUM_LENGTH && self::passesIbanChecksum($iban)) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function passesIbanChecksum(string $iban): bool
    {
        $rearranged = substr($iban, 4).substr($iban, 0, 4);
        $remainder = 0;

        foreach (str_split($rearranged) as $character) {
            $value = ctype_digit($character) ? $character : (string) (\ord($character) - 55);

            foreach (str_split($value) as $digit) {
                $remainder = ($remainder * 10 + (int) $digit) % 97;
            }
        }

        return 1 === $remainder;
    }
}
