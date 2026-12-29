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

namespace Thelia\Domain\DataTransfer\Export\Type;

use Propel\Runtime\ActiveQuery\ModelCriteria;
use Propel\Runtime\Propel;
use Thelia\Domain\DataTransfer\Export\ConvertedPriceSql;
use Thelia\Domain\DataTransfer\Export\JsonFileAbstractExport;
use Thelia\Domain\DataTransfer\Export\PurchasePriceScopedExportInterface;
use Thelia\Domain\DataTransfer\Export\SpreadsheetFormulaGuard;

/**
 * The prices as they are sold: one that follows the default currency is written converted, with the
 * exchange rate it was converted at, which the prices import reads to tell a line left as exported.
 *
 * @author Benjamin Perche <bperche@openstudio.fr>
 * @author Jérôme Billiras <jbilliras@openstudio.fr>
 *
 * @contributor Thomas Arnaud <tarnaud@openstudio.fr>
 *
 * @author Florian Bernard <fbernard@openstudio.fr>
 */
class ProductPricesExport extends JsonFileAbstractExport implements PurchasePriceScopedExportInterface
{
    public const FILE_NAME = 'product_price';

    protected array $orderAndAliases = [
        'product_sale_elements_id' => 'id',
        'product_i18n_id' => 'product_id',
        'product_i18n_title' => 'product_title',
        'attribute_av_i18n_title' => 'attributes',
        'product_sale_elements_ean_code' => 'ean',
        'product_sale_elements_mpn' => 'mpn',
        'product_price_price' => 'price',
        'product_price_promo_price' => 'promo_price',
        'product_sale_elements_purchase_price' => 'purchase_price',
        'currency_code' => 'currency',
        'product_sale_elements_promo' => 'promo',
        'exchange_rate' => 'exchange_rate',
    ];

    public function beforeSerialize(array $data): array
    {
        return SpreadsheetFormulaGuard::neutralizeColumns(
            parent::beforeSerialize($data),
            ['product_sale_elements_ean_code', 'product_sale_elements_mpn'],
        );
    }

    private bool $purchasePrices = false;

    public function allowPurchasePrices(bool $allowed): void
    {
        $this->purchasePrices = $allowed;
    }

    /**
     * The purchase price column is not in the file of an administrator without the right on the purchase prices.
     */
    public function applyOrderAndAliases(array $data): array
    {
        $line = parent::applyOrderAndAliases($data);

        if (!$this->purchasePrices) {
            unset($line[$this->orderAndAliases['product_sale_elements_purchase_price']]);
        }

        return $line;
    }

    protected function getData(): array|string|ModelCriteria
    {
        $locale = $this->language->getLocale();

        $convertedPrice = new ConvertedPriceSql();
        $con = Propel::getConnection();
        $query = 'SELECT
                        product_sale_elements.id as "product_sale_elements_id",
                        product_i18n.id as "product_i18n_id",
                        product_i18n.title as "product_i18n_title",
                        (
                            SELECT GROUP_CONCAT(attribute_av_i18n.title ORDER BY attribute_combination.position, attribute_combination.attribute_id, attribute_combination.attribute_av_id SEPARATOR \', \')
                            FROM attribute_combination
                            INNER JOIN attribute_av_i18n ON attribute_av_i18n.id = attribute_combination.attribute_av_id AND attribute_av_i18n.locale = :attribute_locale
                            WHERE attribute_combination.product_sale_elements_id = product_sale_elements.id
                        ) as "attribute_av_i18n_title",
                        product_sale_elements.ean_code as "product_sale_elements_ean_code",
                        product_sale_elements.mpn as "product_sale_elements_mpn",
                        '.$convertedPrice->amount('price').' as "product_price_price",
                        '.$convertedPrice->amount('promo_price').' as "product_price_promo_price",
                        product_sale_elements.purchase_price as "product_sale_elements_purchase_price",
                        currency.code as "currency_code",
                        product_sale_elements.promo as "product_sale_elements_promo",
                        '.$convertedPrice->rate().' as "exchange_rate"
                    FROM product_sale_elements
                    LEFT JOIN product_i18n ON product_i18n.id = product_sale_elements.product_id AND product_i18n.locale = :locale
                    LEFT JOIN product_price ON product_price.product_sale_elements_id = product_sale_elements.id
                    '.$convertedPrice->join().'
                    LEFT JOIN currency ON currency.id = product_price.currency_id';

        $stmt = $con->prepare($query);
        $stmt->bindValue('locale', $locale);
        $stmt->bindValue('attribute_locale', $locale);
        $stmt->execute();

        return $this->getDataJsonCache($stmt, 'product_price');
    }
}
