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

/**
 * A write of the lines of a product that is refused: its message is written for the merchant and
 * shown as it is. Nothing was written.
 */
final class PriceListProductLinesException extends \InvalidArgumentException
{
    public const string INVALID_MINIMUM_QUANTITY = 'invalid_minimum_quantity';
    public const string UNKNOWN_PRODUCT = 'unknown_product';
    public const string PRODUCT_WITHOUT_SALE_ELEMENT = 'product_without_sale_element';
    public const string PRICE_OR_DISCOUNT_REQUIRED = 'price_or_discount_required';
    public const string PRICE_AND_DISCOUNT = 'price_and_discount';
    public const string INVALID_AMOUNT = 'invalid_amount';
    public const string INVALID_DISCOUNT = 'invalid_discount';
    public const string TIER_ALREADY_EXISTS = 'tier_already_exists';

    public function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }
}
