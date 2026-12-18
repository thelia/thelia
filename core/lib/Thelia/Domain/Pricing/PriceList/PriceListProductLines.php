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

namespace Thelia\Domain\Pricing\PriceList;

use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\Propel;
use Thelia\Config\DatabaseConfiguration;
use Thelia\Model\PriceList;
use Thelia\Model\PriceListItem;
use Thelia\Model\PriceListItemQuery;
use Thelia\Model\ProductQuery;
use Thelia\Model\ProductSaleElementsQuery;

/**
 * Writes one tier on every sale element of a product in one go: a line per sale element, copied
 * from the same input. It never updates a line: when one sale element of the product already has a
 * tier from this quantity, the whole write is refused. All or nothing: one transaction, and a
 * refusal writes no line. A sale element created later does not inherit the lines.
 */
final readonly class PriceListProductLines
{
    public function __construct(private PriceListLineRules $rules)
    {
    }

    /**
     * @param string|null $price           the price without taxes, a comma or a point as separator; empty when the line is a discount
     * @param string|null $discountPercent the discount, more than 0 and 100 at most; empty when the line is a price
     *
     * @throws PriceListProductLinesException
     */
    public function apply(PriceList $priceList, int $productId, int $minimumQuantity, ?string $price, ?string $discountPercent): PriceListProductLinesResult
    {
        if ($minimumQuantity < 1) {
            throw new PriceListProductLinesException(PriceListProductLinesException::INVALID_MINIMUM_QUANTITY, 'The minimum quantity is a whole number, 1 or more.');
        }

        [$price, $discountPercent] = $this->amounts($price, $discountPercent);

        if (!ProductQuery::create()->filterById($productId)->exists()) {
            throw new PriceListProductLinesException(PriceListProductLinesException::UNKNOWN_PRODUCT, 'The product does not exist.');
        }

        /** @var list<int> $saleElementIds */
        $saleElementIds = array_map(intval(...), ProductSaleElementsQuery::create()->filterByProductId($productId)->orderById()->select('Id')->find()->toArray());

        if ([] === $saleElementIds) {
            throw new PriceListProductLinesException(PriceListProductLinesException::PRODUCT_WITHOUT_SALE_ELEMENT, 'The product has no sale element.');
        }

        $connection = Propel::getWriteConnection(DatabaseConfiguration::THELIA_CONNECTION_NAME);
        $connection->beginTransaction();

        try {
            $alreadyTiered = PriceListItemQuery::create()
                ->filterByPriceListId($priceList->getId())
                ->filterByMinQuantity($minimumQuantity)
                ->filterByProductSaleElementsId($saleElementIds, Criteria::IN)
                ->exists($connection);

            if ($alreadyTiered) {
                throw new PriceListProductLinesException(PriceListProductLinesException::TIER_ALREADY_EXISTS, 'A tier from this quantity already exists for a combination of the product.');
            }

            foreach ($saleElementIds as $saleElementId) {
                (new PriceListItem())
                    ->setPriceListId($priceList->getId())
                    ->setProductSaleElementsId($saleElementId)
                    ->setMinQuantity($minimumQuantity)
                    ->setPrice($price)
                    ->setDiscountPercent($discountPercent)
                    ->save($connection);
            }

            $connection->commit();
        } catch (\Throwable $failure) {
            $connection->rollBack();

            throw $failure;
        }

        return new PriceListProductLinesResult(\count($saleElementIds));
    }

    /**
     * @return array{0: ?string, 1: ?string} the price and the discount, one of them set
     */
    private function amounts(?string $price, ?string $discountPercent): array
    {
        $price = null === $price || '' === trim($price) ? null : $price;
        $discountPercent = null === $discountPercent || '' === trim($discountPercent) ? null : $discountPercent;

        if (null === $price && null === $discountPercent) {
            throw new PriceListProductLinesException(PriceListProductLinesException::PRICE_OR_DISCOUNT_REQUIRED, 'A line needs a price or a discount percentage.');
        }

        if (null !== $price && null !== $discountPercent) {
            throw new PriceListProductLinesException(PriceListProductLinesException::PRICE_AND_DISCOUNT, 'A line is a price or a discount percentage, not both.');
        }

        if (null !== $price) {
            $decimal = $this->rules->decimal($price);

            if (null === $decimal) {
                throw new PriceListProductLinesException(PriceListProductLinesException::INVALID_AMOUNT, 'An amount is a positive number with six decimals at most.');
            }

            return [$decimal, null];
        }

        if (null === $this->rules->decimal((string) $discountPercent)) {
            throw new PriceListProductLinesException(PriceListProductLinesException::INVALID_AMOUNT, 'An amount is a positive number with six decimals at most.');
        }

        $discount = $this->rules->discount((string) $discountPercent);

        if (null === $discount) {
            throw new PriceListProductLinesException(PriceListProductLinesException::INVALID_DISCOUNT, 'The discount is more than 0 and 100 at most.');
        }

        return [null, $discount];
    }
}
