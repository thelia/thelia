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

namespace Thelia\Domain\Catalog\Quantity;

use Thelia\Model\ConfigQuery;
use Thelia\Model\Customer;
use Thelia\Model\ProductSaleElements;

final readonly class QuantityJudge
{
    public function __construct(
        private QuantityRuleResolver $quantityRuleResolver,
        private QuantityPolicy $quantityPolicy = new QuantityPolicy(),
    ) {
    }

    /**
     * @throws InvalidQuantityRuleException
     * @throws NotPositiveQuantityException
     * @throws QuantityRefusedException
     * @throws UnreadableQuantityException
     */
    public function decide(float $quantity, ProductSaleElements $productSaleElements, ?Customer $customer, ?float $held = null): QuantityDecision
    {
        return $this->quantityPolicy->decide($quantity, $this->ruleFor($productSaleElements, $customer), self::mode(), $held);
    }

    /**
     * @throws InvalidQuantityRuleException
     */
    public function ruleFor(ProductSaleElements $productSaleElements, ?Customer $customer): QuantityRule
    {
        return $this->quantityRuleResolver->ruleFor($productSaleElements, $customer);
    }

    public static function mode(): QuantityRuleMode
    {
        return QuantityRuleMode::fromConfig(ConfigQuery::read(QuantityRuleMode::CONFIG_KEY, QuantityRuleMode::Refuse->value));
    }
}
