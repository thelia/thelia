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

namespace Thelia\Tests\Integration\Domain\Catalog\Product;

use Thelia\Api\EventListener\ProductPriceCurrencyListener;
use Thelia\Api\Service\API\ResourceMemoizer;
use Thelia\Api\Service\API\ResourceService;
use Thelia\Domain\Catalog\Product\ProductTaxedPriceResolver;
use Thelia\Model\Country;
use Thelia\Model\Currency;
use Thelia\Model\Product;
use Thelia\Model\TaxRuleCountry;
use Thelia\Test\IntegrationTestCase;
use Thelia\Tests\Support\Trait\ResetsPriceMemos;

/**
 * 0.6375 taxed at 20% is 0.7649999… as a float: unrounded, a theme formats it as 0.76 while the
 * cart charges 0.77 and the price facet files the product at 0.77.
 */
final class ProductTaxedPriceResolverRoundingTest extends IntegrationTestCase
{
    use ResetsPriceMemos;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        $factory = $this->createFixtureFactory();
        $taxRule = $factory->taxRule(['isDefault' => false]);
        $tax = $factory->tax(['requirements' => ['percent' => '20.000000'], 'title' => 'VAT 20']);

        (new TaxRuleCountry())
            ->setTaxRuleId($taxRule->getId())
            ->setCountryId(Country::getDefaultCountry()->getId())
            ->setTaxId($tax->getId())
            ->setPosition(1)
            ->save($this->getPropelConnection());

        $this->product = $factory->product($factory->category(), $taxRule, Currency::getDefaultCurrency(), ['basePrice' => 0.6375, 'baseQuantity' => 10]);
        $this->newRequest();
    }

    public function testTheTaxedPriceOfAProductIsPublishedToTheCent(): void
    {
        self::assertSame(0.77, $this->getService(ProductTaxedPriceResolver::class)->taxedPrice((int) $this->product->getId(), 0.6375));
    }

    public function testThePriceOfAProductWithoutTaxRuleIsPublishedToTheCent(): void
    {
        $this->product->setTaxRuleId(null)->save($this->getPropelConnection());
        $this->newRequest();

        self::assertSame(0.13, $this->getService(ProductTaxedPriceResolver::class)->taxedPrice((int) $this->product->getId(), 0.125));
    }

    public function testTheProductApiShowsTheTaxedPriceTheCartCharges(): void
    {
        $payload = $this->getService(ResourceService::class)->resources('/api/front/products/'.$this->product->getId(), [], 'jsonld');
        self::assertIsArray($payload);

        self::assertSame(0.77, $payload['productSaleElements'][0]['productPrices'][0]['taxedPrice']);
    }

    private function newRequest(): void
    {
        $this->getService(ResourceMemoizer::class)->clear();
        $this->getService(ProductTaxedPriceResolver::class)->reset();
        $this->getService(ProductPriceCurrencyListener::class)->forgetCurrentCurrency();
        $this->resetPriceMemos();
    }
}
