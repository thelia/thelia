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

use Thelia\Core\Event\Cart\CartEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Domain\Pricing\PriceList\ApplicablePriceLists;
use Thelia\Domain\Pricing\PriceList\PriceListResolverInterface;
use Thelia\Model\Cart;
use Thelia\Model\CartItem;
use Thelia\Model\CartItemQuery;
use Thelia\Model\Currency;
use Thelia\Model\Customer;
use Thelia\Model\CustomerGroup;
use Thelia\Model\ProductSaleElements;
use Thelia\Test\ActionIntegrationTestCase;

/**
 * A price list open to everyone prices every buyer, besides the lists assigned to them.
 *
 * List A (open to everyone, rank 100) holds PSE 10 -> 85 and PSE2 10 -> 40; list B (assigned to
 * the group Pro, rank 50) holds PSE 10 -> 80.
 */
final class PriceListForEveryoneTest extends ActionIntegrationTestCase
{
    use PriceListFixtures;

    private PriceListResolverInterface $resolver;

    private Currency $currency;

    private ProductSaleElements $pse;

    private ProductSaleElements $pse2;

    private CustomerGroup $proGroup;

    protected function setUp(): void
    {
        parent::setUp();

        $this->currency = Currency::getDefaultCurrency();
        $product = $this->pricedProduct(100.0);
        $this->pse = $product->getDefaultSaleElements();
        $this->pse2 = $this->factory->productSaleElement($product);
        $this->proGroup = $this->factory->customerGroup();
        $this->forgetRequestMemos();
        $this->resolver = $this->getService(PriceListResolverInterface::class);
    }

    protected function tearDown(): void
    {
        $this->forgetRequestMemos();

        parent::tearDown();
    }

    public function testAVisitorIsPricedByTheListOpenToEveryone(): void
    {
        $this->listsOfTheRule();

        self::assertSame(['85.000000', '40.000000'], $this->pricesFor(null));
    }

    public function testAGuestIsPricedByTheListOpenToEveryone(): void
    {
        $this->listsOfTheRule();
        $guest = $this->factory->customer($this->factory->customerTitle());
        $guest->setIsGuest(1)->save($this->getPropelConnection());

        self::assertSame(['85.000000', '40.000000'], $this->pricesFor($guest));
    }

    public function testACustomerOfTheDefaultGroupIsPricedByTheListOpenToEveryone(): void
    {
        $this->listsOfTheRule();

        self::assertSame(['85.000000', '40.000000'], $this->pricesFor($this->factory->customer($this->factory->customerTitle())));
    }

    public function testACustomerOfAnotherGroupIsPricedByTheListOpenToEveryone(): void
    {
        $this->listsOfTheRule();

        self::assertSame(['85.000000', '40.000000'], $this->pricesFor($this->memberOf($this->factory->customerGroup())));
    }

    public function testAGroupCreatedAfterTheListIsCoveredWithoutAnyAssignment(): void
    {
        $this->listsOfTheRule();
        $later = $this->factory->customerGroup();

        self::assertSame(['85.000000', '40.000000'], $this->pricesFor($this->memberOf($later)));
    }

    public function testTheListAssignedToTheGroupWinsByPriorityAndTheListOpenToEveryoneKeepsTheRest(): void
    {
        $this->listsOfTheRule();

        self::assertSame(['80.000000', '40.000000'], $this->pricesFor($this->memberOf($this->proGroup)));
    }

    public function testAListOpenToEveryoneIsIgnoredInAnotherCurrency(): void
    {
        $this->listsOfTheRule();
        $dollar = $this->factory->currency(['code' => 'USD', 'symbol' => '$', 'rate' => 1.1]);

        self::assertSame([], $this->resolver->resolve([$this->pse->getId(), $this->pse2->getId()], $dollar, null, [$this->pse->getId() => 10, $this->pse2->getId() => 10]));
    }

    public function testAnInactiveListOpenToEveryoneIsIgnored(): void
    {
        $this->openList(active: false);

        self::assertSame([null, null], $this->pricesFor(null));
    }

    public function testAListOpenToEveryoneOutsideItsPeriodIsIgnored(): void
    {
        $this->openList(startsAt: new \DateTimeImmutable('+1 day'));
        self::assertSame([null, null], $this->pricesFor(null));

        $this->forgetRequestMemos();
        $this->openList(startsAt: new \DateTimeImmutable('-3 days'), endsAt: new \DateTimeImmutable('-1 day'));
        self::assertSame([null, null], $this->pricesFor(null));
    }

    public function testAnExclusiveListOpenToEveryoneClosesTheSaleElementsItDoesNotHold(): void
    {
        $exclusive = $this->priceList('EXCL', $this->currency, exclusive: true, forEveryone: true);
        $this->priceListItem($exclusive, $this->pse, '85', 10);
        $lower = $this->priceList('LOWER', $this->currency, priority: 200, forEveryone: true);
        $this->priceListItem($lower, $this->pse2, '40', 10);

        self::assertSame(['85.000000', null], $this->pricesFor(null), 'the second sale element is closed to everyone: the list of lower rank does not open it again');
    }

    public function testAListOpenToEveryoneAndAssignedToACustomerTiesAsAssigned(): void
    {
        $customer = $this->memberOf($this->proGroup);
        $open = $this->priceList('OPEN', $this->currency, forEveryone: true);
        $assigned = $this->priceList('ASSIGNED', $this->currency);
        $this->assignToCustomer($assigned, $customer);
        $this->priceListItem($open, $this->pse, '85', 10);
        $this->priceListItem($assigned, $this->pse, '70', 10);

        self::assertSame('ASSIGNED', $this->resolver->resolve([$this->pse->getId()], $this->currency, $customer, [$this->pse->getId() => 10])[$this->pse->getId()]->priceListCode);
    }

    public function testAVisitorsCartIsPricedAgainWhenOnlyAListOpenToEveryoneExists(): void
    {
        $this->listsOfTheRule();
        $cart = $this->factory->cart(null, ['currency' => $this->currency]);

        $line = $this->addToCart($cart, 10);
        self::assertSame('85.000000', CartItemQuery::create()->findPk($line->getId())->getPrice());

        $event = new CartEvent($cart);
        $event->setCartItemId($line->getId())->setQuantity(9);
        $this->dispatch($event, TheliaEvents::CART_UPDATEITEM);
        self::assertSame(100.0, (float) CartItemQuery::create()->findPk($line->getId())->getPrice(), 'below the tier the line goes back to the catalog price');
    }

    public function testTheReaderAnswersForAVisitorWhenOnlyAListOpenToEveryoneExists(): void
    {
        $this->openList();

        self::assertTrue($this->getService(ApplicablePriceLists::class)->anyFor(null, $this->currency));
    }

    private function listsOfTheRule(): void
    {
        $open = $this->priceList('A', $this->currency, forEveryone: true);
        $this->priceListItem($open, $this->pse, '85', 10);
        $this->priceListItem($open, $this->pse2, '40', 10);
        $pro = $this->priceList('B', $this->currency, priority: 50);
        $this->assignToGroup($pro, $this->proGroup);
        $this->priceListItem($pro, $this->pse, '80', 10);
    }

    private function openList(bool $active = true, ?\DateTimeInterface $startsAt = null, ?\DateTimeInterface $endsAt = null): void
    {
        $list = $this->priceList(null, $this->currency, startsAt: $startsAt, endsAt: $endsAt, active: $active, forEveryone: true);
        $this->priceListItem($list, $this->pse, '85', 10);
        $this->priceListItem($list, $this->pse2, '40', 10);
    }

    /**
     * @return list<?string> the untaxed prices of the two sale elements at ten units, null where no list prices
     */
    private function pricesFor(?Customer $customer): array
    {
        $ids = [$this->pse->getId(), $this->pse2->getId()];
        $matches = $this->resolver->resolve($ids, $this->currency, $customer, [$ids[0] => 10, $ids[1] => 10]);

        return array_map(static fn (int $id): ?string => ($matches[$id] ?? null)?->untaxedPrice, $ids);
    }

    private function addToCart(Cart $cart, int $quantity): CartItem
    {
        $event = new CartEvent($cart);
        $event
            ->setProductId($this->pse->getProductId())
            ->setProductSaleElementsId($this->pse->getId())
            ->setQuantity($quantity)
            ->setNewness(true)
            ->setAppend(true);
        $this->dispatch($event, TheliaEvents::CART_ADDITEM);

        return $event->getCartItem() ?? self::fail('The line was not added.');
    }
}
