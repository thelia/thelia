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
    ];

    /** @var array<int, array{float, float}> price and promo price in the default currency before this file changed them, by product sale element */
    private array $defaultPricesBefore = [];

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

        if ($currency->getId() === $defaultCurrency->getId()) {
            $this->rememberDefaultPrice($price);
            self::writeOwnAmounts($price, $data);
        } elseif (!$price->isNew() && !$price->getFromDefaultCurrency()) {
            self::writeOwnAmounts($price, $data);
        } else {
            $keepsFollowing = $this->importFollowingPrice($price, $data, $currency, $defaultCurrency);
        }

        if (null !== $promo) {
            $pse
                ->setPromo($promo)
                ->save();
        }

        if (!$keepsFollowing) {
            $price->save();
        }

        ++$this->importedRows;

        return null;
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function writeOwnAmounts(ProductPrice $price, array $data): void
    {
        $price
            ->setFromDefaultCurrency(0)
            ->setPrice((string) $data['price']);

        if (isset($data['promo_price'])) {
            $price->setPromoPrice((string) $data['promo_price']);
        }
    }

    /**
     * A combination without a price of its own in the currency is sold at the converted price of the
     * default currency. A row that gives nothing else, 0 or the converted amounts, leaves it so; any
     * other amount is sold as given, and the amount the row does not give is the converted one, never 0.
     *
     * @param array<string, mixed> $data
     *
     * @return bool whether the price keeps following the default currency: nothing is written
     */
    private function importFollowingPrice(ProductPrice $price, array $data, Currency $currency, Currency $defaultCurrency): bool
    {
        $pseId = (int) $price->getProductSaleElementsId();
        $default = ProductPriceQuery::create()
            ->filterByProductSaleElementsId($pseId)
            ->findOneByCurrencyId($defaultCurrency->getId());
        $current = null === $default ? null : [(float) $default->getPrice(), (float) $default->getPromoPrice()];
        $factor = (new CurrencyConverter())->factor($currency);
        $given = [(float) $data['price'], (float) ($data['promo_price'] ?? 0)];
        $isNew = $price->isNew();
        $follows = [true, true];

        foreach ([0, 1] as $index) {
            if (0.0 === $given[$index]) {
                continue;
            }

            // The default price as it was before this file changed it counts as well: a price raised on the row of the
            // default currency is not a reason to stop following it.
            $follows[$index] = !$isNew && null !== $factor && (
                (null !== $current && self::isSameAmount($given[$index], $current[$index] * $factor))
                || (isset($this->defaultPricesBefore[$pseId]) && self::isSameAmount($given[$index], $this->defaultPricesBefore[$pseId][$index] * $factor))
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
     * Whether two amounts are the same once stored, with the six decimals of the column.
     */
    private static function isSameAmount(float $given, float $expected): bool
    {
        return number_format($given, 6, '.', '') === number_format($expected, 6, '.', '');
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
