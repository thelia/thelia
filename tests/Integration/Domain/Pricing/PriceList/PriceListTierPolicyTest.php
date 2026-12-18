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

namespace Thelia\Tests\Integration\Domain\Pricing\PriceList;

use PHPUnit\Framework\Attributes\DataProvider;
use Thelia\Core\Event\Cart\CartEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Domain\Pricing\CustomerPrice\CustomerPriceContextInterface;
use Thelia\Domain\Pricing\CustomerPrice\ResolvedPrice;
use Thelia\Domain\Pricing\PriceList\PriceListTierPolicy;
use Thelia\Domain\Pricing\PriceVisibility\PriceTierPublisher;
use Thelia\Domain\SaleUnit\SaleUnitContext;
use Thelia\Model\Cart;
use Thelia\Model\CartItem;
use Thelia\Model\CartItemQuery;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Currency;
use Thelia\Model\Customer;
use Thelia\Model\CustomerGroup;
use Thelia\Model\CustomerGroupProductPrice;
use Thelia\Model\PriceList;
use Thelia\Model\Product;
use Thelia\Model\ProductPriceQuery;
use Thelia\Model\ProductSaleElements;
use Thelia\Test\ActionIntegrationTestCase;

/**
 * How a tier of a price list combines with the promotion and the discount of the customer.
 *
 * Catalog price 100 untaxed, promotion 70, discount of the customer 10 %; the list prices 5 units
 * at 90 and 10 units at -15 % of the catalog price (85).
 */
final class PriceListTierPolicyTest extends ActionIntegrationTestCase
{
    use PriceListFixtures;

    private Currency $currency;

    private CustomerGroup $group;

    private Customer $member;

    private Product $product;

    private ProductSaleElements $pse;

    private PriceList $list;

    protected function setUp(): void
    {
        parent::setUp();

        $this->currency = Currency::getDefaultCurrency();
        $this->group = $this->factory->customerGroup('pro');
        $this->member = $this->memberOf($this->group, 10.0);
        $this->product = $this->pricedProduct();
        $this->pse = $this->product->getDefaultSaleElements();
        $this->putOnPromotion($this->pse, '70');
        $this->list = $this->priceList('TIERS', $this->currency);
        $this->assignToGroup($this->list, $this->group);
        $this->priceListItem($this->list, $this->pse, '90', 5);
        $this->priceListItem($this->list, $this->pse, null, 10, '15');
        $this->forgetRequestMemos();
    }

    protected function tearDown(): void
    {
        $this->forgetRequestMemos();

        parent::tearDown();
    }

    public function testLowestKeepsTheChainPriceWhenThePromotionBeatsTheTier(): void
    {
        $price = $this->priceAt(10, PriceListTierPolicy::Lowest);

        self::assertEqualsWithDelta(63.0, $price->chargedPrice(), 0.000001, 'min(85, 70 less 10 %)');
        self::assertTrue($price->isPromo, 'the promotion has won');
        self::assertNotSame(ResolvedPrice::SOURCE_PRICE_LIST, $price->source);
        self::assertNull($price->pricedByPriceListId());
        self::assertTrue($price->purchasable);
    }

    public function testLowestRetainsTheTierWhenItBeatsTheChainAndIsNotAPromotion(): void
    {
        $this->putOnPromotion($this->pse, '95');

        $price = $this->priceAt(10, PriceListTierPolicy::Lowest);

        self::assertEqualsWithDelta(85.0, $price->chargedPrice(), 0.000001, 'min(85, 95 less 10 % = 85.50)');
        self::assertFalse($price->isPromo, 'a tier is never flagged as a promotion');
        self::assertSame(ResolvedPrice::SOURCE_PRICE_LIST, $price->source);
        self::assertSame((int) $this->list->getId(), $price->pricedByPriceListId());
    }

    public function testLowestGivesATieToTheChain(): void
    {
        $customer = $this->memberOf($this->group);
        $this->putOnPromotion($this->pse, '85');
        $this->priceListItem($this->list, $this->pse, '85', 20);
        $this->setPolicy(PriceListTierPolicy::Lowest);

        $price = $this->resolveAt(20, $customer);

        self::assertEqualsWithDelta(85.0, $price->chargedPrice(), 0.000001);
        self::assertTrue($price->isPromo, 'the promotion is the one that gives the price');
        self::assertNull($price->pricedByPriceListId());
    }

    public function testTierKeepsTheTierAsTheFinalPrice(): void
    {
        $price = $this->priceAt(10, PriceListTierPolicy::Tier);

        self::assertEqualsWithDelta(85.0, $price->chargedPrice(), 0.000001);
        self::assertFalse($price->isPromo);
        self::assertSame(ResolvedPrice::SOURCE_PRICE_LIST, $price->source);
    }

    public function testComposeTakesAPercentTierOffThePriceOfTheChainBeforeTheDiscountOfTheCustomer(): void
    {
        $price = $this->priceAt(10, PriceListTierPolicy::Compose);

        self::assertEqualsWithDelta(53.55, $price->chargedPrice(), 0.000001, '70 x 0.85 = 59.50, then less 10 %');
        self::assertFalse($price->isPromo);
        self::assertSame(ResolvedPrice::SOURCE_PRICE_LIST, $price->source);
        self::assertEqualsWithDelta(10.0, $price->customerDiscountRate, 0.000001);
    }

    public function testComposeReplacesTheCatalogPriceByATierInPriceAndTheDiscountOfTheCustomerApplies(): void
    {
        $price = $this->priceAt(5, PriceListTierPolicy::Compose);

        self::assertEqualsWithDelta(81.0, $price->chargedPrice(), 0.000001, '90 less 10 %, the promotion does not play');
        self::assertFalse($price->isPromo);
        self::assertSame(ResolvedPrice::SOURCE_PRICE_LIST, $price->source);
    }

    /**
     * @return iterable<string, array{PriceListTierPolicy}>
     */
    public static function policies(): iterable
    {
        foreach (PriceListTierPolicy::cases() as $policy) {
            yield $policy->value => [$policy];
        }
    }

    #[DataProvider('policies')]
    public function testWithoutPromotionNorDiscountEveryPolicyGivesTheTiers(PriceListTierPolicy $policy): void
    {
        $plain = $this->pricedProduct()->getDefaultSaleElements();
        $this->priceListItem($this->list, $plain, '90', 5);
        $this->priceListItem($this->list, $plain, null, 10, '15');
        $customer = $this->memberOf($this->group);
        $this->setPolicy($policy);

        foreach ([4 => 100.0, 5 => 90.0, 10 => 85.0, 3 => 100.0] as $quantity => $expected) {
            $this->forgetRequestMemos();
            $price = $this->getService(CustomerPriceContextInterface::class)->resolve([$plain->getId()], $this->currency, $customer, [(int) $plain->getId() => $quantity])[(int) $plain->getId()];

            self::assertEqualsWithDelta($expected, $price->chargedPrice(), 0.000001, \sprintf('%d units under "%s"', $quantity, $policy->value));
            self::assertFalse($price->isPromo, \sprintf('%d units under "%s"', $quantity, $policy->value));
        }
    }

    #[DataProvider('policies')]
    public function testAnExclusiveListStillClosesWhatItDoesNotHold(PriceListTierPolicy $policy): void
    {
        $held = $this->pricedProduct()->getDefaultSaleElements();
        $notHeld = $this->pricedProduct()->getDefaultSaleElements();
        $exclusiveGroup = $this->factory->customerGroup('exclusive');
        $exclusive = $this->priceList('EXCL', $this->currency, priority: 1, exclusive: true);
        $this->assignToGroup($exclusive, $exclusiveGroup);
        $this->priceListItem($exclusive, $held, '60', 5);
        $customer = $this->memberOf($exclusiveGroup);
        $this->setPolicy($policy);
        $this->forgetRequestMemos();

        $prices = $this->getService(CustomerPriceContextInterface::class)->resolve(
            [$held->getId(), $notHeld->getId()],
            $this->currency,
            $customer,
            [(int) $held->getId() => 5, (int) $notHeld->getId() => 5],
        );

        self::assertTrue($prices[(int) $held->getId()]->purchasable, $policy->value);
        self::assertEqualsWithDelta(60.0, $prices[(int) $held->getId()]->chargedPrice(), 0.000001, $policy->value);
        self::assertFalse($prices[(int) $notHeld->getId()]->purchasable, $policy->value);
        self::assertSame((int) $exclusive->getId(), $prices[(int) $notHeld->getId()]->priceListId);
    }

    public function testAMissingOrUnknownSettingIsTheTierAsFinalPrice(): void
    {
        ConfigQuery::create()->filterByName(PriceListTierPolicy::CONFIG_KEY)->delete();
        ConfigQuery::resetCache();
        self::assertSame(PriceListTierPolicy::Tier, PriceListTierPolicy::fromShopConfiguration());
        $this->forgetRequestMemos();
        self::assertEqualsWithDelta(85.0, $this->resolveAt(10)->chargedPrice(), 0.000001);

        ConfigQuery::write(PriceListTierPolicy::CONFIG_KEY, 'cheapest');
        $this->forgetRequestMemos();
        self::assertSame(PriceListTierPolicy::Tier, PriceListTierPolicy::fromShopConfiguration());
        self::assertEqualsWithDelta(85.0, $this->resolveAt(10)->chargedPrice(), 0.000001);
    }

    public function testACartLineFollowsTheQuantityAndOnlyFlagsAPromotionTheChainWon(): void
    {
        $customer = $this->memberOf($this->group);
        $this->putOnPromotion($this->pse, '88');
        $this->setPolicy(PriceListTierPolicy::Lowest);
        $this->forgetRequestMemos();
        $cart = $this->factory->cart($customer, ['currency' => $this->currency]);

        $line = $this->addToCart($cart, 4);
        self::assertSame('88.000000', $line->getPromoPrice(), '4 units: the promotion');
        self::assertSame(1, (int) $line->getPromo());
        self::assertNull($this->reloaded($line)->getPriceListId());

        $this->changeQuantity($cart, $line, 5);
        $line = $this->reloaded($line);
        self::assertSame('88.000000', $line->getPromoPrice(), '5 units: the tier at 90 does not lower the price');
        self::assertSame(1, (int) $line->getPromo());
        self::assertNull($line->getPriceListId());

        $this->changeQuantity($cart, $line, 10);
        $line = $this->reloaded($line);
        self::assertSame('85.000000', $line->getPrice(), '10 units: the tier');
        self::assertSame('85.000000', $line->getPromoPrice());
        self::assertSame(0, (int) $line->getPromo(), 'a tier is not a promotion');
        self::assertSame((int) $this->list->getId(), $line->getPriceListId());

        $this->changeQuantity($cart, $line, 3);
        $line = $this->reloaded($line);
        self::assertSame('88.000000', $line->getPromoPrice(), 'back to 3 units: the promotion');
        self::assertSame(1, (int) $line->getPromo());
        self::assertNull($line->getPriceListId());
    }

    public function testTheTiersPublishedAreWhatEachTierChargesUnderTheLowestPolicy(): void
    {
        $customer = $this->memberOf($this->group);
        $this->setPolicy(PriceListTierPolicy::Lowest);

        $this->putOnPromotion($this->pse, '70');
        self::assertSame(
            [],
            $this->published($customer)[$this->key()] ?? [],
            'promotion 70: the tiers at 5 (90) and 10 (85) charge what one unit charges, none changes the price',
        );

        $this->putOnPromotion($this->pse, '88');
        self::assertSame(
            [['minQuantity' => 10, 'price' => 85.0, 'promoPrice' => 85.0, 'taxedPrice' => null, 'taxedPromoPrice' => null]],
            $this->published($customer)[$this->key()],
            'promotion 88: the tier at 5 (90) is above the promotion, which is charged as one unit is; only the one at 10 (85) lowers it',
        );

        $this->putOnPromotion($this->pse, '60');
        $this->priceListItem($this->list, $this->pse, '55', 20);
        self::assertSame(
            [20 => 55.0],
            array_column($this->published($customer)[$this->key()], 'price', 'minQuantity'),
            'promotion 60: the promotion is charged up to 20 units, as one unit is, then the tier',
        );

        $this->pse->setPromo(0)->save($this->getPropelConnection());
        self::assertSame(
            [5 => 90.0, 10 => 85.0, 20 => 55.0],
            array_column($this->published($customer)[$this->key()], 'price', 'minQuantity'),
            'no promotion: every tier lowers the price of one unit',
        );
    }

    public function testAFirstTierAtOneUnitIsPublishedAtWhatItCharges(): void
    {
        $customer = $this->memberOf($this->group);
        $this->setPolicy(PriceListTierPolicy::Lowest);
        $beating = $this->pricedProduct()->getDefaultSaleElements();
        $notBeating = $this->pricedProduct()->getDefaultSaleElements();
        $this->putOnPromotion($beating, '95');
        $this->putOnPromotion($notBeating, '95');
        $this->priceListItem($this->list, $beating, '90', 1);
        $this->priceListItem($this->list, $notBeating, '105', 1);

        $published = $this->published($customer, [(int) $beating->getId(), (int) $notBeating->getId()]);

        self::assertSame([1 => 90.0], array_column($published[(int) $beating->getId()], 'price', 'minQuantity'));
        self::assertSame([1 => 95.0], array_column($published[(int) $notBeating->getId()], 'price', 'minQuantity'), 'the promotion is what one unit is charged');
    }

    /**
     * @return iterable<string, array{string, string|null, float, float, bool, bool}>
     */
    public static function referencePrices(): iterable
    {
        yield 'a list above the catalog, no promotion nor discount' => ['110', null, 0.0, 110.0, false, true];
        yield 'a list under the catalog, no promotion nor discount' => ['85', null, 0.0, 85.0, false, true];
        yield 'a promotion under the list' => ['85', '70', 0.0, 70.0, true, false];
        yield 'a promotion under a list above the catalog' => ['110', '95', 0.0, 95.0, true, false];
        yield 'a discount that leaves the chain above the list' => ['85', null, 10.0, 85.0, false, true];
        yield 'a discount under a list above the catalog' => ['110', null, 10.0, 90.0, false, false];
        yield 'a promotion and a discount' => ['85', '70', 10.0, 63.0, true, false];
        yield 'a tie goes to the chain' => ['85', '85', 0.0, 85.0, true, false];
    }

    #[DataProvider('referencePrices')]
    public function testLowestKeepsTheListAsTheReferenceAndYieldsOnlyToAPromotionOrADiscount(string $listPrice, ?string $promoPrice, float $discount, float $expectedPrice, bool $expectedPromo, bool $listRetained): void
    {
        $pse = $this->pricedProduct()->getDefaultSaleElements();

        if (null !== $promoPrice) {
            $this->putOnPromotion($pse, $promoPrice);
        }

        $this->priceListItem($this->list, $pse, $listPrice, 1);
        $customer = $this->memberOf($this->group, $discount);
        $this->setPolicy(PriceListTierPolicy::Lowest);

        $price = $this->getService(CustomerPriceContextInterface::class)->resolve([$pse->getId()], $this->currency, $customer, [(int) $pse->getId() => 1])[(int) $pse->getId()];

        self::assertEqualsWithDelta($expectedPrice, $price->chargedPrice(), 0.000001);
        self::assertSame($expectedPromo, $price->isPromo);
        self::assertSame($listRetained ? (int) $this->list->getId() : null, $price->pricedByPriceListId());
    }

    public function testLowestRetainsTheListOverThePriceTheGroupHasOfItsOwn(): void
    {
        $pse = $this->saleElementPricedByTheGroup('80', [[1, '85']]);
        $customer = $this->memberOf($this->group);
        $this->setPolicy(PriceListTierPolicy::Lowest);

        $price = $this->resolveSaleElementAt($pse, 1, $customer);

        self::assertEqualsWithDelta(85.0, $price->chargedPrice(), 0.000001, 'the price of the group is what it pays bare: the list does not compete with it');
        self::assertSame((int) $this->list->getId(), $price->pricedByPriceListId());
    }

    public function testLowestRemembersTheReferenceOfEachSaleUnitWithinOneRequest(): void
    {
        $pse = $this->saleElementPricedByTheGroup('80', [[1, '85']]);
        $customer = $this->memberOf($this->group);
        $this->setPolicy(PriceListTierPolicy::Lowest);
        $unitThatDoesNotPrice = $this->factory->saleUnit();
        $unitThatPrices = $this->factory->saleUnit();
        $this->factory->saleUnitProductPrice($unitThatPrices, $pse, $this->currency, 95.0);
        $saleUnitContext = $this->getService(SaleUnitContext::class);
        $context = $this->getService(CustomerPriceContextInterface::class);
        $id = (int) $pse->getId();
        $this->forgetRequestMemos();

        try {
            foreach ([$unitThatDoesNotPrice, $unitThatPrices, $unitThatDoesNotPrice] as $saleUnit) {
                $saleUnitContext->setSaleUnit($saleUnit);
                $price = $context->resolve([$id], $this->currency, $customer, [$id => 1])[$id];

                if ($saleUnit === $unitThatPrices) {
                    continue;
                }

                self::assertEqualsWithDelta(85.0, $price->chargedPrice(), 0.000001, 'a unit that does not price keeps the price of the group as the reference, whatever unit was read in between');
                self::assertSame((int) $this->list->getId(), $price->pricedByPriceListId());
            }
        } finally {
            $saleUnitContext->setSaleUnit(null);
        }
    }

    public function testLowestYieldsToThePriceOfTheGroupLessTheDiscountOfTheCustomer(): void
    {
        $pse = $this->saleElementPricedByTheGroup('80', [[1, '85']]);
        $customer = $this->memberOf($this->group, 10.0);
        $this->setPolicy(PriceListTierPolicy::Lowest);

        $price = $this->resolveSaleElementAt($pse, 1, $customer);

        self::assertEqualsWithDelta(72.0, $price->chargedPrice(), 0.000001, '80 less 10 % is under the list at 85');
        self::assertNull($price->pricedByPriceListId());
    }

    public function testLowestComparesToTheCatalogPriceWhereTheGroupHasNoPriceOfItsOwn(): void
    {
        $pse = $this->saleElementPricedByTheGroup(null, [[1, '85']]);
        $customer = $this->memberOf($this->group);
        $this->setPolicy(PriceListTierPolicy::Lowest);

        $price = $this->resolveSaleElementAt($pse, 1, $customer);

        self::assertEqualsWithDelta(85.0, $price->chargedPrice(), 0.000001);
        self::assertSame((int) $this->list->getId(), $price->pricedByPriceListId());
    }

    /**
     * @return iterable<string, array{float}>
     */
    public static function discountsOfTheCustomer(): iterable
    {
        yield 'no discount' => [0.0];
        yield 'a discount that brings the group price under the list' => [10.0];
    }

    #[DataProvider('discountsOfTheCustomer')]
    public function testTheTiersPublishedForAGroupWithAPriceOfItsOwnAreWhatTheCartCharges(float $discount): void
    {
        $pse = $this->saleElementPricedByTheGroup('80', [[1, '85'], [10, '78']]);
        $customer = $this->memberOf($this->group, $discount);
        $this->setPolicy(PriceListTierPolicy::Lowest);
        $id = (int) $pse->getId();
        $prices = array_column($this->published($customer, [$id])[$id] ?? [], 'price', 'minQuantity');

        self::assertSame(0.0 === $discount ? [1 => 85.0, 10 => 78.0] : [1 => 72.0], $prices, 'a tier from one unit is published; the one at 10 charges what the one before does under a discount');

        $oneUnit = $this->resolveSaleElementAt($pse, 1, $customer)->chargedPrice();
        $cart = $this->factory->cart($customer, ['currency' => $this->currency]);
        $line = null;

        foreach ([1, 5, 9, 10, 15] as $quantity) {
            self::assertEqualsWithDelta($this->resolveSaleElementAt($pse, $quantity, $customer)->chargedPrice(), $this->shownAt($quantity, $prices, $oneUnit), 0.000001, \sprintf('%d units resolved', $quantity));

            if (null === $line) {
                $line = $this->addToCart($cart, $quantity, $pse);
            } else {
                $this->changeQuantity($cart, $line, $quantity);
            }

            $charged = $this->reloaded($line);

            self::assertEqualsWithDelta($this->shownAt($quantity, $prices, $oneUnit), (float) (1 === (int) $charged->getPromo() ? $charged->getPromoPrice() : $charged->getPrice()), 0.000001, \sprintf('%d units in the cart', $quantity));
        }
    }

    public function testEveryTierOfALineHigherThanTheCatalogIsPublishedWhateverItDoesToThePrice(): void
    {
        $customer = $this->memberOf($this->group);
        $this->setPolicy(PriceListTierPolicy::Lowest);
        $pse = $this->pricedProduct()->getDefaultSaleElements();
        $this->priceListItem($this->list, $pse, '110', 1);
        $this->priceListItem($this->list, $pse, '100', 10);
        $this->priceListItem($this->list, $pse, '105', 20);

        $published = $this->published($customer, [(int) $pse->getId()])[(int) $pse->getId()];

        self::assertSame([1, 10, 20], array_column($published, 'minQuantity'), 'the tier at 20 raises the price the one at 10 gives: the cart charges it');
        self::assertSame([110.0, 100.0, 105.0], array_column($published, 'price'));
    }

    #[DataProvider('policies')]
    public function testATierThatChargesWhatThePreviousOneChargesIsNotPublished(PriceListTierPolicy $policy): void
    {
        $customer = $this->memberOf($this->group);
        $this->setPolicy($policy);
        $pse = $this->pricedProduct()->getDefaultSaleElements();
        $this->priceListItem($this->list, $pse, '90', 1);
        $this->priceListItem($this->list, $pse, '90', 5);
        $this->priceListItem($this->list, $pse, '80', 10);
        $this->priceListItem($this->list, $pse, '80', 20);

        $published = $this->published($customer, [(int) $pse->getId()])[(int) $pse->getId()];

        self::assertSame([1 => 90.0, 10 => 80.0], array_column($published, 'price', 'minQuantity'));
    }

    #[DataProvider('policies')]
    public function testAFirstTierThatChargesWhatOneUnitChargesIsNotPublished(PriceListTierPolicy $policy): void
    {
        $customer = $this->memberOf($this->group);
        $this->setPolicy($policy);
        $pse = $this->pricedProduct(90.0)->getDefaultSaleElements();
        $this->priceListItem($this->list, $pse, '90', 5);
        $this->priceListItem($this->list, $pse, '85', 10);

        $published = $this->published($customer, [(int) $pse->getId()])[(int) $pse->getId()];

        self::assertSame([10 => 85.0], array_column($published, 'price', 'minQuantity'), 'from 5 units the price stays what one unit is charged');
    }

    public function testAListUnderTheChainOfADiscountIsPublishedAndTheChainWhereItIsUnderTheList(): void
    {
        $customer = $this->memberOf($this->group, 10.0);
        $this->setPolicy(PriceListTierPolicy::Lowest);
        $pse = $this->pricedProduct()->getDefaultSaleElements();
        $this->priceListItem($this->list, $pse, '85', 1);
        $this->priceListItem($this->list, $pse, '95', 10);

        $published = $this->published($customer, [(int) $pse->getId()])[(int) $pse->getId()];

        self::assertSame([1 => 85.0, 10 => 90.0], array_column($published, 'price', 'minQuantity'), 'at 10 the chain (90) is under the tier (95): the cart charges it');
    }

    public function testTheTiersPublishedUnderTheComposePolicyAreWhatTheCartCharges(): void
    {
        $this->setPolicy(PriceListTierPolicy::Compose);

        $published = $this->published($this->member)[$this->key()];

        self::assertSame([5, 10], array_column($published, 'minQuantity'));
        self::assertEqualsWithDelta(81.0, $published[0]['price'], 0.000001, '90 less 10 %');
        self::assertEqualsWithDelta(53.55, $published[1]['price'], 0.000001);
        self::assertEqualsWithDelta(53.55, $published[1]['promoPrice'], 0.000001);
    }

    public function testTheTiersPublishedUnderTheTierPolicyAreTheTiersThatChangeThePrice(): void
    {
        $this->setPolicy(PriceListTierPolicy::Tier);
        $this->priceListItem($this->list, $this->pse, '95', 20);
        $this->priceListItem($this->list, $this->pse, '95', 30);

        $published = $this->published($this->member)[$this->key()];

        self::assertSame([5, 10, 20], array_column($published, 'minQuantity'), 'the tier is the price: a dearer tier is published, one that charges what the previous one charges is not');
        self::assertEqualsWithDelta(90.0, $published[0]['price'], 0.000001);
        self::assertEqualsWithDelta(85.0, $published[1]['price'], 0.000001);
    }

    /**
     * Catalog price 100. A line is [minimum quantity, price, discount in %]; the published tiers are
     * given as minimum quantity => price.
     *
     * @return iterable<string, array{PriceListTierPolicy, string|null, float, list<array{int, string|null, string|null}>, array<int, float>}>
     */
    public static function publishedAgainstTheCart(): iterable
    {
        $promotedChain = [[5, '90', null], [10, null, '15']];
        $risingLines = [[1, '110', null], [10, '100', null], [20, '105', null]];

        yield 'lowest, promotion and discount of the customer' => [PriceListTierPolicy::Lowest, '70', 10.0, $promotedChain, []];
        yield 'compose, promotion and discount of the customer' => [PriceListTierPolicy::Compose, '70', 10.0, $promotedChain, [5 => 81.0, 10 => 53.55]];
        yield 'tier, promotion and discount of the customer' => [PriceListTierPolicy::Tier, '70', 10.0, $promotedChain, [5 => 90.0, 10 => 85.0]];
        yield 'lowest, a discount between two lines' => [PriceListTierPolicy::Lowest, null, 10.0, [[1, '85', null], [10, '95', null]], [1 => 85.0, 10 => 90.0]];
        yield 'compose, a discount between two lines' => [PriceListTierPolicy::Compose, null, 10.0, [[1, '85', null], [10, '95', null]], [1 => 76.5, 10 => 85.5]];
        yield 'lowest, lines that rise again' => [PriceListTierPolicy::Lowest, null, 0.0, $risingLines, [1 => 110.0, 10 => 100.0, 20 => 105.0]];
        yield 'compose, lines that rise again' => [PriceListTierPolicy::Compose, null, 0.0, $risingLines, [1 => 110.0, 10 => 100.0, 20 => 105.0]];
        yield 'tier, lines that rise again' => [PriceListTierPolicy::Tier, null, 0.0, $risingLines, [1 => 110.0, 10 => 100.0, 20 => 105.0]];
        yield 'lowest, a promotion above the first line' => [PriceListTierPolicy::Lowest, '95', 0.0, [[1, '105', null], [5, '90', null], [10, '92', null]], [1 => 95.0, 5 => 90.0, 10 => 92.0]];
        yield 'lowest, a first line above one unit' => [PriceListTierPolicy::Lowest, '80', 0.0, [[5, '90', null], [10, '70', null], [15, '85', null]], [10 => 70.0, 15 => 80.0]];
        yield 'lowest, nothing to weigh' => [PriceListTierPolicy::Lowest, null, 0.0, $promotedChain, [5 => 90.0, 10 => 85.0]];
        yield 'compose, nothing to weigh' => [PriceListTierPolicy::Compose, null, 0.0, $promotedChain, [5 => 90.0, 10 => 85.0]];
        yield 'tier, nothing to weigh' => [PriceListTierPolicy::Tier, null, 0.0, $promotedChain, [5 => 90.0, 10 => 85.0]];
        yield 'compose, a percent line off a promotion' => [PriceListTierPolicy::Compose, '80', 0.0, [[1, null, '10'], [10, null, '25']], [1 => 72.0, 10 => 60.0]];
    }

    /**
     * @param list<array{int, string|null, string|null}> $lines
     * @param array<int, float>                          $expected
     */
    #[DataProvider('publishedAgainstTheCart')]
    public function testForEveryQuantityTheTiersPublishedGiveThePriceTheContextResolves(PriceListTierPolicy $policy, ?string $promoPrice, float $discount, array $lines, array $expected): void
    {
        [$customer, $pse] = $this->saleElementWithLines($policy, $promoPrice, $discount, $lines);
        $id = (int) $pse->getId();

        $prices = array_column($this->published($customer, [$id])[$id] ?? [], 'price', 'minQuantity');

        self::assertSame(array_keys($expected), array_keys($prices));

        foreach ($expected as $minimumQuantity => $price) {
            self::assertEqualsWithDelta($price, $prices[$minimumQuantity], 0.000001, \sprintf('published at %d', $minimumQuantity));
        }

        $oneUnit = $this->resolveSaleElementAt($pse, 1, $customer)->chargedPrice();

        for ($quantity = 1; $quantity <= 25; ++$quantity) {
            self::assertEqualsWithDelta($this->resolveSaleElementAt($pse, $quantity, $customer)->chargedPrice(), $this->shownAt($quantity, $prices, $oneUnit), 0.000001, \sprintf('%d units under "%s"', $quantity, $policy->value));
        }
    }

    /**
     * @param list<array{int, string|null, string|null}> $lines
     * @param array<int, float>                          $expected
     */
    #[DataProvider('publishedAgainstTheCart')]
    public function testForSomeQuantitiesTheTiersPublishedGiveThePriceOfARealCartLine(PriceListTierPolicy $policy, ?string $promoPrice, float $discount, array $lines, array $expected): void
    {
        [$customer, $pse] = $this->saleElementWithLines($policy, $promoPrice, $discount, $lines);
        $id = (int) $pse->getId();
        $prices = array_column($this->published($customer, [$id])[$id] ?? [], 'price', 'minQuantity');
        $oneUnit = $this->resolveSaleElementAt($pse, 1, $customer)->chargedPrice();
        $cart = $this->factory->cart($customer, ['currency' => $this->currency]);
        $line = null;

        foreach ([1, 4, 5, 9, 10, 14, 15, 19, 20, 25] as $quantity) {
            if (null === $line) {
                $line = $this->addToCart($cart, $quantity, $pse);
            } else {
                $this->changeQuantity($cart, $line, $quantity);
            }

            $charged = $this->reloaded($line);

            self::assertEqualsWithDelta($this->shownAt($quantity, $prices, $oneUnit), (float) (1 === (int) $charged->getPromo() ? $charged->getPromoPrice() : $charged->getPrice()), 0.000001, \sprintf('%d units in the cart under "%s"', $quantity, $policy->value));
        }
    }

    /**
     * What a page shows for a quantity: the price of the greatest tier published at or under it, the price of one unit otherwise.
     *
     * @param array<int, float> $publishedPrices by minimum quantity
     */
    private function shownAt(int $quantity, array $publishedPrices, float $oneUnit): float
    {
        $shown = $oneUnit;

        foreach ($publishedPrices as $minimumQuantity => $price) {
            if ($minimumQuantity <= $quantity) {
                $shown = $price;
            }
        }

        return $shown;
    }

    /**
     * @param list<array{int, string|null, string|null}> $lines
     *
     * @return array{Customer, ProductSaleElements}
     */
    private function saleElementWithLines(PriceListTierPolicy $policy, ?string $promoPrice, float $discount, array $lines): array
    {
        $pse = $this->pricedProduct()->getDefaultSaleElements();

        if (null !== $promoPrice) {
            $this->putOnPromotion($pse, $promoPrice);
        }

        foreach ($lines as [$minimumQuantity, $price, $discountPercent]) {
            $this->priceListItem($this->list, $pse, $price, $minimumQuantity, $discountPercent);
        }

        $this->setPolicy($policy);

        return [$this->memberOf($this->group, $discount), $pse];
    }

    /**
     * A sale element at 100 in the catalog, priced by the group $groupPrice of its own when given, and by
     * lines [minimum quantity, price] of the list of the group.
     *
     * @param list<array{int, string}> $lines
     */
    private function saleElementPricedByTheGroup(?string $groupPrice, array $lines): ProductSaleElements
    {
        $pse = $this->pricedProduct()->getDefaultSaleElements();

        if (null !== $groupPrice) {
            (new CustomerGroupProductPrice())
                ->setCustomerGroupId($this->group->getId())
                ->setProductSaleElementsId($pse->getId())
                ->setCurrencyId($this->currency->getId())
                ->setFromDefaultCurrency(0)
                ->setPrice($groupPrice)
                ->save($this->getPropelConnection());
        }

        foreach ($lines as [$minimumQuantity, $price]) {
            $this->priceListItem($this->list, $pse, $price, $minimumQuantity);
        }

        $this->forgetRequestMemos();

        return $pse;
    }

    private function resolveSaleElementAt(ProductSaleElements $pse, int $quantity, Customer $customer): ResolvedPrice
    {
        $this->forgetRequestMemos();

        return $this->getService(CustomerPriceContextInterface::class)->resolve([$pse->getId()], $this->currency, $customer, [(int) $pse->getId() => $quantity])[(int) $pse->getId()];
    }

    private function key(): int
    {
        return (int) $this->pse->getId();
    }

    /**
     * @param list<int>|null $ids
     *
     * @return array<int, list<array<string, mixed>>>
     */
    private function published(Customer $customer, ?array $ids = null): array
    {
        $this->forgetRequestMemos();

        return $this->getService(PriceTierPublisher::class)->forProduct(null, $ids ?? [$this->key()], $this->currency, $customer);
    }

    private function priceAt(int $quantity, PriceListTierPolicy $policy): ResolvedPrice
    {
        $this->setPolicy($policy);

        return $this->resolveAt($quantity);
    }

    private function resolveAt(int $quantity, ?Customer $customer = null): ResolvedPrice
    {
        $this->forgetRequestMemos();

        return $this->getService(CustomerPriceContextInterface::class)->resolve([$this->pse->getId()], $this->currency, $customer ?? $this->member, [$this->key() => $quantity])[$this->key()];
    }

    private function setPolicy(PriceListTierPolicy $policy): void
    {
        ConfigQuery::write(PriceListTierPolicy::CONFIG_KEY, $policy->value);
        $this->forgetRequestMemos();
    }

    private function putOnPromotion(ProductSaleElements $pse, string $promoPrice): void
    {
        $pse->setPromo(1)->save($this->getPropelConnection());
        ProductPriceQuery::create()->filterByProductSaleElementsId($pse->getId())->update(['PromoPrice' => $promoPrice]);
        $this->forgetRequestMemos();
    }

    private function addToCart(Cart $cart, int $quantity, ?ProductSaleElements $pse = null): CartItem
    {
        $pse ??= $this->pse;
        $event = new CartEvent($cart);
        $event
            ->setProductId($pse->getProductId())
            ->setProductSaleElementsId($pse->getId())
            ->setQuantity($quantity)
            ->setNewness(true)
            ->setAppend(true);
        $this->dispatch($event, TheliaEvents::CART_ADDITEM);

        return $event->getCartItem() ?? self::fail('The line was not added.');
    }

    private function changeQuantity(Cart $cart, CartItem $line, int $quantity): void
    {
        $event = new CartEvent($cart);
        $event->setCartItemId($line->getId())->setQuantity($quantity);
        $this->dispatch($event, TheliaEvents::CART_UPDATEITEM);
    }

    private function reloaded(CartItem $line): CartItem
    {
        return CartItemQuery::create()->findPk($line->getId()) ?? self::fail('The line is gone.');
    }
}
