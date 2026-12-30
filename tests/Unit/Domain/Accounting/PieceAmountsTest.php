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
use Thelia\Domain\Accounting\AccountingChart;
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

    /**
     * @return iterable<string, array{float}>
     */
    public static function unitPrices(): iterable
    {
        yield 'two cents' => [0.02];
        yield 'forty-five cents' => [0.45];
        yield 'fifty cents, whose tax is a whole number of cents' => [0.5];
        yield 'six decimals' => [0.123457];
        yield 'an expensive one' => [450.0];
    }

    #[DataProvider('unitPrices')]
    public function testTwoPercentagesMakeOneRateWhateverTheUnitPrice(float $unitPrice): void
    {
        $chart = AccountingChart::forTaxReturn(['5', '7', '10']);
        $first = round($unitPrice * 0.05, 6);

        self::assertSame('12.00', PieceAmounts::lineFiling($chart, $unitPrice, [$first, round($unitPrice * 0.07, 6)], [5.0, 7.0])['rate'], 'side by side');
        self::assertSame('12.35', PieceAmounts::lineFiling($chart, $unitPrice, [$first, round($unitPrice * 1.05 * 0.07, 6)], [5.0, 7.0])['rate'], 'one on top of the other');
    }

    #[DataProvider('unitPrices')]
    public function testAPercentageTheChartLacksIsNamedWhateverTheUnitPrice(float $unitPrice): void
    {
        $chart = AccountingChart::fromValues('VE', 'Ventes', '411000', '708500', '10:706100:445710');

        self::assertSame('12.00', PieceAmounts::lineFiling($chart, $unitPrice, [round($unitPrice * 0.12, 6)], [12.0])['rate']);
    }

    public function testTwoPercentagesKeepTheirFixedTaxInTheBase(): void
    {
        $filing = PieceAmounts::lineFiling(AccountingChart::forTaxReturn(['5', '7']), 0.4, [0.1, 0.025, 0.035], [null, 5.0, 7.0]);

        self::assertSame('12.00', $filing['rate']);
        self::assertSame('12.00', $filing['fixedTaxRate']);
        self::assertEqualsWithDelta(0.1, $filing['fixedTax'], 0.0000001);
    }

    /**
     * @return iterable<string, array{float, float}>
     */
    public static function fixedTaxesOfOldOrders(): iterable
    {
        yield '20 %' => [20.0, 5.34];
        yield '10 %' => [10.0, 5.36];
        yield '5.5 %' => [5.5, 5.39];
        yield '2.1 %' => [2.1, 5.5];
    }

    /**
     * An order placed before the percentages were kept has nothing but its amounts to say its rate.
     */
    #[DataProvider('fixedTaxesOfOldOrders')]
    public function testAnOldLineWithASmallFixedTaxKeepsTheRateOfItsPercentage(float $percent, float $unitPrice): void
    {
        $chart = AccountingChart::fromValues('VE', 'Ventes', '411000', '708500', '20:706200:445720,10:706100:445710,5.5:706055:445705,2.1:706021:445721,0:706000');

        self::assertSame(AccountingChart::rateKey($percent), PieceAmounts::lineFiling($chart, $unitPrice, [round($unitPrice * $percent / 100, 6), 0.01], [null, null])['rate']);
    }
}
