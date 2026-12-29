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

namespace Thelia\Tests\Unit\Domain\Search\Log;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Thelia\Domain\Search\Log\PersonalDataInSearchTerm;

final class PersonalDataInSearchTermTest extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function personalTerms(): iterable
    {
        yield 'an e-mail address' => ['jean.dupont@example.com'];
        yield 'an e-mail address within words' => ['commande de Jean.Dupont+shop@mail.example.fr svp'];
        yield 'a French number in pairs' => ['06 12 34 56 78'];
        yield 'a French number with dots' => ['01.23.45.67.89'];
        yield 'a French number with dashes' => ['09-87-65-43-21'];
        yield 'a French number in one block' => ['0612345678'];
        yield 'a French number within words' => ['rappelez moi au 0612345678 merci'];
        yield 'an international number' => ['+33 6 12 34 56 78'];
        yield 'an international number in one block' => ['+33612345678'];
        yield 'an international number with 00' => ['0033 6 12 34 56 78'];
        yield 'an international number with brackets' => ['+44 (0)20 7946 0958'];
        yield 'a North American number' => ['+1 415-555-2671'];
        yield 'an e-mail address whose name is a barcode-long number' => ['12345678@gmail.com'];
        yield 'an e-mail address whose name is an EAN-13' => ['3017620422003@example.fr'];
        yield 'a German number ending in eight digits' => ['+49 30 12345678'];
        yield 'a German mobile number' => ['+49 151 12345678'];
        yield 'a British number ending in eight digits' => ['+44 20 79460958'];
        yield 'a Belgian number ending in eight digits' => ['+32 2 12345678'];
        yield 'an international number glued to a word' => ['tel+33612345678'];
        yield 'a French number with its first pair in brackets' => ['(06) 12 34 56 78'];
        yield 'a French number in full-width digits' => ['０６１２３４５６７８'];
        yield 'a French number with slashes' => ['06/12/34/56/78'];
        yield 'a French number with underscores' => ['06_12_34_56_78'];
        yield 'a French number glued to a word' => ['tel06 12 34 56 78'];
        yield 'a French number followed by a letter' => ['06 12 34 56 78x'];
        yield 'an e-mail address with spaces around the at sign' => ['john @ example.com'];
        yield 'a card number in groups' => ['4111 1111 1111 1111'];
        yield 'a card number in one block' => ['4111111111111111'];
        yield 'a card number with dashes' => ['5555-5555-5555-4444'];
        yield 'an IBAN in groups' => ['FR76 3000 6000 0112 3456 7890 189'];
        yield 'an IBAN in one block within words' => ['virement fr7630006000011234567890189 svp'];
        yield 'a card number followed by its security code' => ['4111 1111 1111 1111 123'];
        yield 'a card number after a quantity' => ['2 4111 1111 1111 1111'];
        yield 'a card number in one block followed by a month' => ['4111111111111111 12'];
        yield 'a card number followed by more than nineteen digits in all' => ['4111 1111 1111 1111 1234 5'];
        yield 'an IBAN in groups split by dashes' => ['FR76-3000-6000-0112-3456-7890-189'];
        yield 'an IBAN with non-breaking hyphens within words' => ["virement fr76\u{2011}3000\u{2011}6000\u{2011}0112\u{2011}3456\u{2011}7890\u{2011}189 svp"];
        yield 'an IBAN joined by a dash to a reference' => ['AB12-FR76 3000 6000 0112 3456 7890 189'];
        yield 'an IBAN after a reference' => ['ab12 fr76 3000 6000 0112 3456 7890 189'];
        yield 'a French number with non-breaking hyphens' => ["06\u{2011}12\u{2011}34\u{2011}56\u{2011}78"];
        yield 'a French number with en dashes' => ["06\u{2013}12\u{2013}34\u{2013}56\u{2013}78"];
        yield 'an international number with minus signs' => ["+33 6\u{2212}12\u{2212}34\u{2212}56\u{2212}78"];
        yield 'a card number with non-breaking hyphens' => ["4111\u{2011}1111\u{2011}1111\u{2011}1111"];
        yield 'an e-mail address with spaces around its dots' => ['jean.dupont @ gmail . com'];
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function catalogueTerms(): iterable
    {
        yield 'words' => ['lampe de bureau'];
        yield 'a model with a number' => ['iphone 15 pro'];
        yield 'an EAN-13' => ['3017620422003'];
        yield 'a UPC-A read as an EAN-13' => ['0012345678905'];
        yield 'an EAN-8' => ['96385074'];
        yield 'a reference' => ['REF-0612-3456'];
        yield 'a year and a size' => ['2026 120x60 cm'];
        yield 'a price' => ['moins de 100 euros'];
        yield 'an at sign alone' => ['@home'];
        yield 'a domain' => ['example.com'];
        yield 'a short number' => ['06 12'];
        yield 'nine digits after a zero' => ['061234567'];
        yield 'eleven digits after a zero' => ['06123456789'];
        yield 'a number with 00 typed as one block, read as a barcode' => ['0033612345678'];
        yield 'sixteen digits failing the card checksum' => ['4111 1111 1111 1112'];
        yield 'an IBAN-like reference failing its checksum' => ['FR76 3000 6000 0112 3456 7890 188'];
        yield 'an IBAN-like reference split by dashes failing its checksum' => ['FR76-3000-6000-0112-3456-7890-188'];
        yield 'a reference split by dashes' => ['AB12-3456-7890-XL-BLUE'];
        yield 'an at sign between a quantity and a price' => ['lot de 3 @ 4.50'];
    }

    #[DataProvider('personalTerms')]
    public function testATermHoldingAnAddressOrAPhoneNumberIsFound(string $term): void
    {
        self::assertTrue(PersonalDataInSearchTerm::found($term));
    }

    #[DataProvider('catalogueTerms')]
    public function testACatalogueTermIsNotFound(string $term): void
    {
        self::assertFalse(PersonalDataInSearchTerm::found($term));
    }

    public function testATermTheFilterCannotReadCountsAsFound(): void
    {
        $limit = \ini_get('pcre.backtrack_limit');
        $jit = \ini_get('pcre.jit');
        ini_set('pcre.jit', '0');
        ini_set('pcre.backtrack_limit', '10');

        try {
            self::assertTrue(PersonalDataInSearchTerm::found(str_repeat('x', 300).'@'.str_repeat('y', 300).' .'));
        } finally {
            ini_set('pcre.backtrack_limit', (string) $limit);
            ini_set('pcre.jit', (string) $jit);
        }
    }
}
