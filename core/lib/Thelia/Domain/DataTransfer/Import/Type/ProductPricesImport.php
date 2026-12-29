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

namespace Thelia\Domain\DataTransfer\Import\Type;

use Symfony\Component\Translation\TranslatableMessage;
use Thelia\Domain\DataTransfer\Import\AbstractImport;
use Thelia\Domain\DataTransfer\Import\ExportFileImportInterface;
use Thelia\Domain\Pricing\CurrencyConverter;
use Thelia\Model\Currency;
use Thelia\Model\CurrencyQuery;
use Thelia\Model\ProductPrice;
use Thelia\Model\ProductPriceQuery;
use Thelia\Model\ProductSaleElementsQuery;

/**
 * Class ProductPricesImport.
 *
 * @author Benjamin Perche <bperche@openstudio.fr>
 */
class ProductPricesImport extends AbstractImport implements ExportFileImportInterface
{
    protected array $mandatoryColumns = [
        'id',
        'price',
    ];

    protected array $optionalColumns = [
        'currency',
        'promo_price',
        'promo',
        'exchange_rate',
    ];

    private bool $purchasePriceToldIgnored = false;

    /** @var array<int, array{float, float}> price and promo price in the default currency before this file changed them, by product sale element */
    private array $defaultPricesBefore = [];

    /** @var array<int, bool> whether the product sale element was on sale before this file, by id */
    private array $onSaleBefore = [];

    /**
     * The file of the prices export, edited.
     */
    public function exportRef(): string
    {
        return 'thelia.export.prices';
    }

    public function importData(array $data): string|TranslatableMessage|null
    {
        $pse = ProductSaleElementsQuery::create()->findPk($data['id']);

        if (null === $pse) {
            return new TranslatableMessage(
                "The product sale element id %id doesn't exist",
                [
                    '%id' => $data['id'],
                ],
            );
        }

        // A price is stored as a decimal string; JSON and XML files give numbers. A
        // cell that is not a number refuses this row only, checked before anything is
        // attached to the combination: a new price left on it would be saved, at 0,
        // with the next row of the same combination.
        // A JSON file may give a null price, a list or an object: refused too, rather than
        // written as an empty price the database refuses for the whole import.
        foreach (['price', 'promo_price'] as $column) {
            $required = 'price' === $column;

            if ((!$required && !isset($data[$column])) || self::isStorableNumber($data[$column] ?? null)) {
                continue;
            }

            return new TranslatableMessage(
                'The value "%value" of the column %column is not a number (product sale element id %id)',
                ['%value' => self::cellText($data[$column] ?? null), '%column' => $column, '%id' => self::cellText($data['id'] ?? null)],
            );
        }

        // The export leaves it empty for a price that does not follow the default currency.
        $exchangeRate = $data['exchange_rate'] ?? null;

        if (\is_string($exchangeRate) && '' === trim($exchangeRate)) {
            $exchangeRate = null;
        }

        if (null !== $exchangeRate && !self::isStorableNumber($exchangeRate)) {
            return new TranslatableMessage(
                'The value "%value" of the column %column is not a number (product sale element id %id)',
                ['%value' => self::cellText($exchangeRate), '%column' => 'exchange_rate', '%id' => self::cellText($data['id'] ?? null)],
            );
        }

        // The default currency is for a row that names none: a code the shop does not
        // have refuses the row, rather than writing its price in another currency.
        $code = \is_string($data['currency'] ?? null) ? trim($data['currency']) : '';
        $currency = '' === $code ? Currency::getDefaultCurrency() : CurrencyQuery::create()->findOneByCode($code);

        if (null === $currency) {
            return new TranslatableMessage(
                'The currency "%code" does not exist (product sale element id %id)',
                ['%code' => $code, '%id' => self::cellText($data['id'] ?? null)],
            );
        }

        // Checked before anything is written: a refused row changes nothing.
        $promo = self::promoFlag($data['promo'] ?? null);

        if (false === $promo) {
            return new TranslatableMessage(
                'The value "%value" of the column %column must be 0 or 1 (product sale element id %id)',
                ['%value' => self::cellText($data['promo']), '%column' => 'promo', '%id' => self::cellText($data['id'] ?? null)],
            );
        }

        $price = ProductPriceQuery::create()
            ->filterByProductSaleElementsId($pse->getId())
            ->findOneByCurrencyId($currency->getId());

        if (null === $price) {
            $price = new ProductPrice();

            $price
                ->setProductSaleElements($pse)
                ->setCurrency($currency);
        }

        $defaultCurrency = Currency::getDefaultCurrency();
        $keepsFollowing = false;
        $wasOnSale = $this->onSaleBefore[(int) $pse->getId()] ??= (bool) $pse->getPromo();
        $isOnSale = null === $promo ? (bool) $pse->getPromo() : 1 === $promo;
        // A stored promo price of 0 stays out of a sale, and on one that was already running: an operation
        // at 100 % off stores it. On a sale this file starts, in any of its rows, it would be sold at 0.
        $keepsStoredZero = !$price->isNew() && 0.0 === (float) $price->getPromoPrice() && ($wasOnSale || !$isOnSale);

        if ($currency->getId() === $defaultCurrency->getId()) {
            $this->rememberDefaultPrice($price);
            self::writeOwnAmounts($price, $data, $keepsStoredZero);
        } elseif (!$price->isNew() && !$price->getFromDefaultCurrency()) {
            self::writeOwnAmounts($price, $data, $keepsStoredZero);
        } else {
            $keepsFollowing = $this->importFollowingPrice($price, $data, $currency, $defaultCurrency, null === $exchangeRate ? null : (float) $exchangeRate);
        }

        if (null !== $promo) {
            $pse
                ->setPromo($promo)
                ->save();
        }

        if (!$keepsFollowing) {
            $price->save();
            $pse->getProduct()->priceInTheDefaultCurrency($pse, (int) $currency->getId(), (float) $price->getPrice(), (float) $price->getPromoPrice());
        }

        ++$this->importedRows;

        // The export has this column: said once, whatever the amount, which only an administrator with the
        // right on the purchase prices may compare with the stored one.
        if (!$this->purchasePriceToldIgnored && '' !== trim(self::cellText($data['purchase_price'] ?? null))) {
            $this->purchasePriceToldIgnored = true;

            return new TranslatableMessage('The purchase_price column was not imported: this import writes the selling prices only. The other columns were imported.');
        }

        return null;
    }

    /**
     * A promo price of 0 stands for none, as in a currency that follows: the price is written in its
     * place, or the combination would be sold at 0 as soon as it is on sale.
     *
     * @param array<string, mixed> $data
     */
    private static function writeOwnAmounts(ProductPrice $price, array $data, bool $keepsStoredZero): void
    {
        $price
            ->setFromDefaultCurrency(0)
            ->setPrice((string) $data['price']);

        if (isset($data['promo_price'])) {
            $price->setPromoPrice((string) $data['promo_price']);
        }

        if (0.0 === (float) $price->getPromoPrice() && !$keepsStoredZero) {
            $price->setPromoPrice($price->getPrice());
        }
    }

    /**
     * A combination without a price of its own in the currency is sold at the converted price of the
     * default currency. A row that gives nothing else, 0 or the converted amounts, leaves it so; any
     * other amount is sold as given, and the amount the row does not give is the converted one, never 0.
     * The rate the file was exported at tells its converted amounts when the rate has changed since.
     *
     * @param array<string, mixed> $data
     *
     * @return bool whether the price keeps following the default currency: nothing is written
     */
    private function importFollowingPrice(ProductPrice $price, array $data, Currency $currency, Currency $defaultCurrency, ?float $exportedRate): bool
    {
        $pseId = (int) $price->getProductSaleElementsId();
        $default = ProductPriceQuery::create()
            ->filterByProductSaleElementsId($pseId)
            ->findOneByCurrencyId($defaultCurrency->getId());
        $current = null === $default ? null : [(float) $default->getPrice(), (float) $default->getPromoPrice()];
        $factor = (new CurrencyConverter())->factor($currency);
        $given = [(float) $data['price'], (float) ($data['promo_price'] ?? 0)];
        $givenRate = $exportedRate ?? $factor;
        $isNew = $price->isNew();
        $follows = [true, true];

        foreach ([0, 1] as $index) {
            if (0.0 === $given[$index]) {
                continue;
            }

            // On a row that tells its rate, written by the export, the default price as it was before this file changed it
            // counts as well: a price raised on the row of the default currency is not a reason to stop following it.
            // Without a rate nothing says the amount is a converted one: it is sold as given.
            $follows[$index] = !$isNew && null !== $givenRate && (
                (null !== $current && self::isSameAmount($given[$index], $current[$index] * $givenRate))
                || (null !== $exportedRate && isset($this->defaultPricesBefore[$pseId]) && self::isSameAmount($given[$index], $this->defaultPricesBefore[$pseId][$index] * $givenRate))
            );
        }

        if ($follows[0] && $follows[1]) {
            return true;
        }

        $amounts = [];

        foreach ([0, 1] as $index) {
            $amount = 0.0 === $given[$index] && null !== $current && null !== $factor ? $current[$index] * $factor : $given[$index];
            $amounts[$index] = number_format($amount, 6, '.', '');
        }

        $price
            ->setFromDefaultCurrency(0)
            ->setPrice($amounts[0])
            ->setPromoPrice($amounts[1]);

        return false;
    }

    private function rememberDefaultPrice(ProductPrice $price): void
    {
        if (!$price->isNew()) {
            $this->defaultPricesBefore[(int) $price->getProductSaleElementsId()] ??= [(float) $price->getPrice(), (float) $price->getPromoPrice()];
        }
    }

    /**
     * Whether two amounts are the same but for the last of the six decimals of the column: the database
     * rounded the one exported, on a decimal, and an amount computed here is a float.
     */
    private static function isSameAmount(float $given, float $expected): bool
    {
        return abs($given - $expected) < 0.000001;
    }

    /**
     * The promo flag of a cell: 0 or 1 (a spreadsheet gives text, JSON numbers or
     * booleans), null for an empty cell, which leaves the flag alone, false for any
     * other value, which refuses the row.
     */
    private static function promoFlag(mixed $cell): int|false|null
    {
        if (null === $cell || (\is_string($cell) && '' === trim($cell))) {
            return null;
        }

        return match (\is_string($cell) ? strtolower(trim($cell)) : $cell) {
            0, '0', false, 'false' => 0,
            1, '1', true, 'true' => 1,
            default => false,
        };
    }
}
