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

namespace Thelia\Tests\Unit\Domain\Accounting;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Thelia\Domain\Accounting\AccountingEntry;
use Thelia\Domain\Accounting\PieceAmounts;

final class PieceAmountsTest extends TestCase
{
    /**
     * @return iterable<string, array{float, int}>
     */
    public static function amounts(): iterable
    {
        // 1.255 x 100 is 125.49999… as a float: PHP 8.4 dropped the pre-rounding of round() and gives 125.
        yield 'a half cent written as such' => [1.255, 126];
        yield 'a half cent computed' => [1.255 * 1.0, 126];
        yield '0.7 kg at 0.75' => [0.75 * 0.7, 53];
        // 0.333333 x 0.015 is 0.004999995, 0.0000005 below half a cent: stored at six decimals it is 0.005, the cent is 0.01.
        yield 'seven decimals just below half a cent' => [0.333333 * 0.015, 1];
        yield 'a refund' => [-1.255, -126];
        yield 'already a cent' => [12.3, 1230];
    }

    #[DataProvider('amounts')]
    public function testAnAmountIsCountedInCentsRoundedHalfUp(float $amount, int $expected): void
    {
        self::assertSame($expected, PieceAmounts::cents($amount));
    }

    public function testALineIsConvertedToTheShopCurrencyHalfUpOnEveryPhpVersion(): void
    {
        // 7 / 0.56 is 12.49999… as a float: PHP 8.4 dropped the pre-rounding of round() and gives 12.
        $converted = PieceAmounts::inShopCurrency([
            new AccountingEntry(AccountingEntry::ROLE_CUSTOMER, '411', null, 7, 0),
            new AccountingEntry(AccountingEntry::ROLE_PRODUCT, '707', '20', 0, 7),
        ], 0.56);

        self::assertSame([13, 0], [$converted[0]->debitCents, $converted[0]->creditCents]);
        self::assertSame([0, 13], [$converted[1]->debitCents, $converted[1]->creditCents]);
    }
}
