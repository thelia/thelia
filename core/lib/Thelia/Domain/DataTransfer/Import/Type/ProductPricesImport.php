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

        // A price that follows the default currency ignores the amount of its row: the price of the file is
        // sold as given, unless it repeats what is stored, as a line left as exported does.
        if ($price->isNew()
            || !self::isSameAmount($data['price'], $price->getPrice())
            || (isset($data['promo_price']) && !self::isSameAmount($data['promo_price'], $price->getPromoPrice()))) {
            $price->setFromDefaultCurrency(0);
        }

        $price->setPrice((string) $data['price']);

        if (isset($data['promo_price'])) {
            $price->setPromoPrice((string) $data['promo_price']);
        }

        if (null !== $promo) {
            $price
                ->getProductSaleElements()
                ->setPromo($promo)
                ->save();
        }

        $price->save();
        ++$this->importedRows;

        return null;
    }

    /**
     * Whether two amounts are the same once stored, with the six decimals of the column.
     */
    private static function isSameAmount(mixed $given, mixed $stored): bool
    {
        return number_format((float) $given, 6, '.', '') === number_format((float) $stored, 6, '.', '');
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
