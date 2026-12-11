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

namespace Thelia\Tests\Integration\Domain\Pricing\PriceVisibility;

use PHPUnit\Framework\Attributes\DataProvider;
use Thelia\Domain\Pricing\PriceList\PriceListTierPolicy;
use Thelia\Domain\Pricing\PriceVisibility\PriceTierPublisher;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Currency;
use Thelia\Model\Customer;
use Thelia\Model\Product;
use Thelia\Model\ProductPriceQuery;
use Thelia\Test\ActionIntegrationTestCase;
use Thelia\Test\Trait\RecordsSqlQueries;
use Thelia\Tests\Integration\Domain\Pricing\PriceList\PriceListFixtures;

/**
 * The cost of the tiers of a product: asked together they cost a few statements whatever the number of
 * sale elements, and the catalog price is read once per sale element however many tiers it holds.
 *
 * 30 sale elements on promotion, 3 tiers each, a customer with a discount.
 */
final class PriceTierPublisherQueryCountTest extends ActionIntegrationTestCase
{
    use PriceListFixtures;
    use RecordsSqlQueries;

    private const SALE_ELEMENTS = 30;

    private Currency $currency;

    private Customer $customer;

    private Product $product;

    /** @var list<int> */
    private array $saleElementsIds = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->currency = Currency::getDefaultCurrency();
        $group = $this->factory->customerGroup('pro');
        $this->customer = $this->memberOf($group, 10.0);
        $list = $this->priceList('TIERS', $this->currency);
        $this->assignToGroup($list, $group);
        $this->product = $this->pricedProduct();
        $saleElements = [$this->product->getDefaultSaleElements()];

        for ($index = 1; $index < self::SALE_ELEMENTS; ++$index) {
            $pse = $this->factory->productSaleElement($this->product);
            $this->factory->productPrice($pse, $this->currency, ['price' => '100.000000', 'promoPrice' => '100.000000']);
            $saleElements[] = $pse;
        }

        foreach ($saleElements as $pse) {
            $this->saleElementsIds[] = (int) $pse->getId();
            $pse->setPromo(1)->save($this->getPropelConnection());
            ProductPriceQuery::create()->filterByProductSaleElementsId($pse->getId())->update(['PromoPrice' => '70']);
            $this->priceListItem($list, $pse, '90', 5);
            $this->priceListItem($list, $pse, null, 10, '15');
            $this->priceListItem($list, $pse, '60', 20);
        }
    }

    /**
     * The statements measured, for the tiers asked together then asked one sale element at a time
     * (what the API resource does).
     *
     * @return iterable<string, array{PriceListTierPolicy, int, int}>
     */
    public static function policies(): iterable
    {
        yield 'lowest' => [PriceListTierPolicy::Lowest, 15, 160];
        yield 'compose' => [PriceListTierPolicy::Compose, 15, 160];
        yield 'tier' => [PriceListTierPolicy::Tier, 15, 160];
    }

    #[DataProvider('policies')]
    public function testTheTiersAskedTogetherCostAFewStatements(PriceListTierPolicy $policy, int $together): void
    {
        $this->shopPolicy($policy);
        $published = [];

        $statements = $this->recordSqlQueries(function () use (&$published): void {
            $published = $this->getService(PriceTierPublisher::class)->forProduct((int) $this->product->getId(), $this->saleElementsIds, $this->currency, $this->customer);
        });

        self::assertCount(self::SALE_ELEMENTS, $published);
        self::assertLessThanOrEqual($together, \count($statements), \sprintf('%s: %d statements', $policy->value, \count($statements)));
    }

    #[DataProvider('policies')]
    public function testTheTiersAskedOneSaleElementAtATimeCostWhatTheirOwnLinesAndPricesCost(PriceListTierPolicy $policy, int $together, int $oneByOne): void
    {
        $this->shopPolicy($policy);

        $statements = $this->recordSqlQueries(function (): void {
            foreach ($this->saleElementsIds as $id) {
                $this->getService(PriceTierPublisher::class)->forProduct((int) $this->product->getId(), [$id], $this->currency, $this->customer);
            }
        });

        self::assertLessThanOrEqual($oneByOne, \count($statements), \sprintf('%s: %d statements for %d calls', $policy->value, \count($statements), self::SALE_ELEMENTS));
    }

    private function shopPolicy(PriceListTierPolicy $policy): void
    {
        ConfigQuery::write(PriceListTierPolicy::CONFIG_KEY, $policy->value);
        $this->forgetRequestMemos();
    }
}
