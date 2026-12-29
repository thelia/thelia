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

namespace Thelia\Domain\Promotion\Coupon\Type;

use Thelia\Domain\Catalog\Quantity\InvalidQuantityRuleException;
use Thelia\Domain\Catalog\Quantity\QuantityRule;
use Thelia\Model\CartItem;
use Thelia\Model\ProductSaleElements;

/**
 * A trait to manage a coupon which removes a constant amount from the order total.
 * Should be used on coupons classes which implements AmountAndPercentageCouponInterface.
 *
 * Class AmountCouponTrait
 *
 * @author Franck Allimant <franck@cqfdev.fr>
 */
trait AmountCouponTrait
{
    /**
     * Should return the amount field name, defined in the parent class.
     */
    abstract protected function getAmountFieldName(): string;

    public function setFieldsValue(array $effects): void
    {
        $this->amount = (float) self::withADecimalPoint($effects[$this->getAmountFieldName()]);
    }

    /**
     * The amount comes off every unit of a line sold by the piece, and once off a line
     * sold by measure: 1.25 kg is one article, not one and a quarter. Rules that cannot
     * decide a quantity (written around the validation of the combination) say nothing of
     * how the line is sold: it is taken as sold by the piece, as before the rules existed.
     */
    public function getCartItemDiscount(CartItem $cartItem): float
    {
        $amount = $this->amountInTheCurrencyOfTheCart($this->amount);
        $productSaleElements = $cartItem->getProductSaleElements();

        if (null !== $productSaleElements && self::isSoldByMeasure($productSaleElements)) {
            return $amount;
        }

        return $cartItem->getQuantity() * $amount;
    }

    private static function isSoldByMeasure(ProductSaleElements $productSaleElements): bool
    {
        try {
            return QuantityRule::fromProductSaleElements($productSaleElements)->isSoldByMeasure();
        } catch (InvalidQuantityRuleException) {
            return false;
        }
    }

    public function callDrawBackOfficeInputs($templateName): string
    {
        return $this->drawBaseBackOfficeInputs($templateName, [
            'amount_field_name' => $this->makeCouponFieldName($this->getAmountFieldName()),
            'amount_value' => $this->amount,
        ]);
    }

    protected function getFieldList(): array
    {
        return $this->getBaseFieldList([$this->getAmountFieldName()]);
    }

    protected function checkCouponFieldValue(string $fieldName, string $fieldValue): string
    {
        $this->checkBaseCouponFieldValue($fieldName, $fieldValue);

        if ($fieldName !== $this->getAmountFieldName()) {
            return $fieldValue;
        }

        $amount = self::withADecimalPoint($fieldValue);

        // No amount at all is one of zero: the coupon may only offer the delivery.
        if ('' !== $amount && (!is_numeric($amount) || (float) $amount < 0)) {
            throw new \InvalidArgumentException($this->translator->trans('Value %val for Discount Amount is invalid. Please enter a positive value.', ['%val' => $fieldValue]));
        }

        return $amount;
    }
}
