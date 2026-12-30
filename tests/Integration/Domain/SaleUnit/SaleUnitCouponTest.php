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

namespace Thelia\Tests\Integration\Domain\SaleUnit;

use Thelia\Condition\ConditionCollection;
use Thelia\Condition\ConditionFactory;
use Thelia\Condition\Implementation\MatchForEveryone;
use Thelia\Core\Event\Cart\CartSaleUnitSwitchedEvent;
use Thelia\Core\Event\Coupon\CouponCreateOrUpdateEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Core\HttpFoundation\Request;
use Thelia\Domain\Catalog\Quantity\QuantityRule;
use Thelia\Domain\Promotion\Coupon\Exception\CouponCodeAlreadyUsedException;
use Thelia\Domain\Promotion\Coupon\Service\CouponManager;
use Thelia\Domain\Promotion\Coupon\Type\CouponAbstract;
use Thelia\Domain\Promotion\Coupon\Type\CouponInterface;
use Thelia\Domain\SaleUnit\Exception\SaleUnitHoldsPromotionsException;
use Thelia\Domain\SaleUnit\SaleUnitActivityChecker;
use Thelia\Domain\SaleUnit\SaleUnitContext;
use Thelia\Model\Cart;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Coupon;
use Thelia\Model\CouponQuery;
use Thelia\Model\SaleUnit;
use Thelia\Test\Trait\RecordsSqlQueries;
use Thelia\Tests\Integration\Domain\Promotion\ActionIntegrationPromotionTestCase;

/**
 * A promotion belongs to a sale unit, or to none: a national promotion. A code
 * names the promotion of the unit the cart is priced for when the unit has one,
 * the national one otherwise, so two units can give the same code two promotions
 * with their own dates, conditions and effects. A cart that moves to another unit
 * has its codes read again there, and a single shop reads no sale unit for it.
 */
final class SaleUnitCouponTest extends ActionIntegrationPromotionTestCase
{
    use RecordsSqlQueries;

    private SaleUnit $first;

    private SaleUnit $second;

    private CouponManager $couponManager;

    /** @var list<CartSaleUnitSwitchedEvent> */
    private array $switches = [];

    private ?\Closure $listener = null;

    private bool $wasAdminEnv = false;

    protected function setUp(): void
    {
        parent::setUp();

        $this->wasAdminEnv = Request::$isAdminEnv;
        Request::$isAdminEnv = false;

        $this->first = $this->factory->saleUnit();
        $this->second = $this->factory->saleUnit();
        $this->couponManager = $this->getService(CouponManager::class);

        // After Action\Coupon (10), which reads the codes again on the new unit.
        $this->listener = function (CartSaleUnitSwitchedEvent $event): void {
            $this->switches[] = $event;
        };
        $this->dispatcher->addListener(TheliaEvents::CART_SALE_UNIT_SWITCHED, $this->listener, -10);
    }

    protected function tearDown(): void
    {
        $this->dispatcher->removeListener(TheliaEvents::CART_SALE_UNIT_SWITCHED, $this->listener);
        $this->session()->setConsumedCoupons([]);
        $this->session()->getFlashBag()->clear();
        $this->couponManager->invalidateCurrentCoupons();
        $this->getService(SaleUnitContext::class)->reset();
        $this->getService(SaleUnitActivityChecker::class)->reset();
        ConfigQuery::resetCache();
        Request::$isAdminEnv = $this->wasAdminEnv;

        parent::tearDown();
    }

    public function testACodeNamesThePromotionOfTheUnitAndTheNationalOneElsewhere(): void
    {
        $code = 'WELCOME-'.uniqid();
        $national = $this->coupon($code, null, 5.0);
        $ofTheFirst = $this->coupon($code, $this->first, 7.0);

        $this->cartOn($this->first);
        self::assertSame([$ofTheFirst->getId()], $this->typed($code), 'The unit has a promotion of that code: it is the one.');
        self::assertEqualsWithDelta(7.0, $this->couponManager->getDiscount(), 0.000001);

        $this->cartOn($this->second);
        self::assertSame([$national->getId()], $this->typed($code), 'The unit has none: the national promotion stands.');
        self::assertEqualsWithDelta(5.0, $this->couponManager->getDiscount(), 0.000001);

        $this->cartOn(null);
        self::assertSame([$national->getId()], $this->typed($code), 'A national cart never reads the promotion of a unit.');
    }

    public function testTheCodeOfAnotherUnitIsUnknown(): void
    {
        $code = 'ELSEWHERE-'.uniqid();
        $this->coupon($code, $this->second, 7.0);

        $this->cartOn($this->first);

        self::assertSame([], $this->typed($code));
        self::assertSame([], array_values($this->session()->getConsumedCoupons()), 'A code that names nothing here leaves the cart.');
    }

    public function testTheCodesAreReadAgainWhenTheCartMovesToAnotherUnit(): void
    {
        $onlyOnTheFirst = 'FIRST-'.uniqid();
        $onBoth = 'BOTH-'.uniqid();
        $nationalCode = 'NATIONAL-'.uniqid();
        $this->coupon($onlyOnTheFirst, $this->first, 1.0);
        $this->coupon($onBoth, $this->first, 2.0);
        $ofTheSecond = $this->coupon($onBoth, $this->second, 3.0);
        $national = $this->coupon($nationalCode, null, 4.0);

        $this->cartOn($this->first);
        $this->session()->setConsumedCoupons([$onlyOnTheFirst, $onBoth, $nationalCode]);
        $this->couponManager->invalidateCurrentCoupons();
        self::assertCount(3, $this->couponManager->getCurrentCoupons());

        $this->buyFrom($this->second);
        $cart = $this->session()->getSessionCart($this->dispatcher);

        self::assertSame($this->second->getId(), $cart->getSaleUnitId());
        self::assertSame([$onBoth, $nationalCode], array_values($this->session()->getConsumedCoupons()));
        self::assertEqualsCanonicalizing([$ofTheSecond->getId(), $national->getId()], $this->currentCouponIds());

        self::assertCount(1, $this->switches);
        self::assertSame([$onlyOnTheFirst], $this->switches[0]->getRemovedCouponCodes());

        $summary = $this->session()->getFlashBag()->get(CartSaleUnitSwitchedEvent::FLASH_KEY);
        self::assertCount(1, $summary, 'A code left the cart: the theme is told, though no line changed.');
        self::assertSame([$onlyOnTheFirst], $summary[0]['removed_coupons']);
    }

    public function testACodeTheOtherUnitSpellsInAnotherCaseStaysInTheCart(): void
    {
        $code = 'BOTH-'.uniqid();
        $this->coupon($code, $this->first, 2.0);
        $ofTheSecond = $this->coupon(strtolower($code), $this->second, 3.0);
        $onlyOnTheFirst = 'FIRST-'.uniqid();
        $this->coupon($onlyOnTheFirst, $this->first, 1.0);

        $this->cartOn($this->first);
        $this->session()->setConsumedCoupons([$code, $onlyOnTheFirst]);
        $this->couponManager->invalidateCurrentCoupons();
        self::assertCount(2, $this->couponManager->getCurrentCoupons());

        $this->buyFrom($this->second);
        $this->session()->getSessionCart($this->dispatcher);

        self::assertSame([$ofTheSecond->getId()], $this->currentCouponIds());
        self::assertSame([$onlyOnTheFirst], $this->switches[0]->getRemovedCouponCodes());
    }

    public function testANationalPromotionStandsBehindTheOneOfTheUnitWhateverTheCaseOfItsCode(): void
    {
        $code = 'AUTO-'.uniqid();
        $ofTheUnit = $this->automatic($this->first, strtolower($code));
        $national = $this->automatic(null, $code);

        $this->cartOn($this->first);
        $ids = $this->currentCouponIds();

        self::assertContains($ofTheUnit->getId(), $ids);
        self::assertNotContains($national->getId(), $ids);
    }

    public function testACodeThatLeavesWhileALineIsBroughtBackToItsRulesIsToldToo(): void
    {
        ConfigQuery::write('check-available-stock', '1');
        $onlyOnTheFirst = 'FIRST-'.uniqid();
        $this->coupon($onlyOnTheFirst, $this->first, 1.0);
        $bySix = $this->product();
        $saleElements = $this->defaultPseFor($bySix);
        (new QuantityRule(minQuantity: 6.0, step: 6.0))->applyTo($saleElements);
        $saleElements->save($this->getPropelConnection());

        $cart = $this->cartOn($this->first);
        $this->addItem($cart, $bySix, 12);
        $this->factory->saleUnitProductSaleElements($this->second, $saleElements, 7.0);
        $this->session()->setConsumedCoupons([$onlyOnTheFirst]);
        $this->couponManager->invalidateCurrentCoupons();
        self::assertCount(1, $this->couponManager->getCurrentCoupons());

        $this->buyFrom($this->second);
        $this->session()->getSessionCart($this->dispatcher);

        self::assertCount(1, $this->switches);
        self::assertCount(1, $this->switches[0]->getReducedLines(), 'The stock of the unit cuts the line to 7, its rules to 6: an adjustment is told before the move.');
        self::assertSame([], array_values($this->session()->getConsumedCoupons()));
        self::assertSame([$onlyOnTheFirst], $this->switches[0]->getRemovedCouponCodes(), 'The adjustment prices the discount before the move is told: the code it dropped is told all the same.');

        $summary = $this->session()->getFlashBag()->get(CartSaleUnitSwitchedEvent::FLASH_KEY);
        self::assertCount(1, $summary);
        self::assertSame([$onlyOnTheFirst], $summary[0]['removed_coupons']);
    }

    public function testAnAutomaticPromotionAppliesOnItsUnitOnly(): void
    {
        $national = $this->automatic(null);
        $ofTheFirst = $this->automatic($this->first);
        $ofTheSecond = $this->automatic($this->second);

        $this->cartOn($this->first);
        $onTheFirst = $this->currentCouponIds();
        self::assertContains($national->getId(), $onTheFirst);
        self::assertContains($ofTheFirst->getId(), $onTheFirst);
        self::assertNotContains($ofTheSecond->getId(), $onTheFirst);

        $this->cartOn(null);
        $nationally = $this->currentCouponIds();
        self::assertContains($national->getId(), $nationally);
        self::assertNotContains($ofTheFirst->getId(), $nationally);
        self::assertNotContains($ofTheSecond->getId(), $nationally);
    }

    public function testACodeIsUniqueWithinAUnitAndWithinTheNationalScope(): void
    {
        $code = 'UNIQUE-'.uniqid();

        $national = $this->create($code, null);
        $ofTheFirst = $this->create($code, $this->first->getId());
        $this->create($code, $this->second->getId());

        self::assertNull($national->getSaleUnitId());
        self::assertSame($this->first->getId(), $ofTheFirst->getSaleUnitId());
        self::assertSame(3, CouponQuery::create()->filterByCode($code)->count());

        // Saving a promotion again does not collide with itself, and leaves its unit alone.
        $event = $this->event($code);
        $event->setCouponModel($ofTheFirst);
        $this->dispatch($event, TheliaEvents::COUPON_UPDATE);
        self::assertSame($this->first->getId(), $event->getCouponModel()->getSaleUnitId());

        try {
            $this->create($code, null);
            self::fail('A second national promotion of the same code is refused.');
        } catch (CouponCodeAlreadyUsedException $exception) {
            self::assertNull($exception->getSaleUnitId());
        }

        try {
            $this->create($code, $this->first->getId());
            self::fail('A second promotion of the same code on the same unit is refused.');
        } catch (CouponCodeAlreadyUsedException $exception) {
            self::assertSame($this->first->getId(), $exception->getSaleUnitId());
        }

        self::assertSame(3, CouponQuery::create()->filterByCode($code)->count());
    }

    public function testAUnitThatHoldsPromotionsIsNotDeleted(): void
    {
        $this->coupon('HELD-'.uniqid(), $this->first, 1.0);

        $this->expectException(SaleUnitHoldsPromotionsException::class);

        $this->first->delete($this->getPropelConnection());
    }

    public function testASingleShopReadsNoSaleUnitForItsCoupons(): void
    {
        $this->first->setActive(false)->save($this->getPropelConnection());
        $this->second->setActive(false)->save($this->getPropelConnection());
        $this->getService(SaleUnitActivityChecker::class)->reset();

        $code = 'SINGLE-'.uniqid();
        $coupon = $this->coupon($code, null, 5.0);
        $this->automatic(null);
        $this->cartOn(null);
        $this->session()->setConsumedCoupons([$code]);
        $this->couponManager->invalidateCurrentCoupons();

        $statements = $this->recordSqlQueries(function () use ($coupon): void {
            self::assertContains($coupon->getId(), $this->currentCouponIds());
            // The typed code and the automatic promotion, 5 each.
            self::assertEqualsWithDelta(10.0, $this->couponManager->getDiscount(), 0.000001);
        });

        self::assertSame(
            [],
            array_values(array_filter($statements, static fn (string $statement): bool => 1 === preg_match('/(FROM|JOIN) `sale_unit(_\w+)?`/', $statement))),
            'Pricing the coupons of a single shop reads no sale unit table.',
        );
    }

    private function coupon(string $code, ?SaleUnit $saleUnit, float $amount): Coupon
    {
        return $this->factory->coupon([
            'code' => $code,
            'saleUnitId' => $saleUnit?->getId(),
            'effects' => ['amount' => $amount],
            'isCumulative' => true,
            'conditions' => $this->alwaysMatching(),
        ]);
    }

    private function automatic(?SaleUnit $saleUnit, ?string $code = null): Coupon
    {
        return $this->factory->coupon([
            'code' => $code,
            'triggerMode' => Coupon::TRIGGER_MODE_AUTOMATIC,
            'saleUnitId' => $saleUnit?->getId(),
            'isCumulative' => true,
            'conditions' => $this->alwaysMatching(),
        ]);
    }

    private function create(string $code, ?int $saleUnitId): Coupon
    {
        $event = $this->event($code)->setSaleUnitId($saleUnitId);
        $this->dispatch($event, TheliaEvents::COUPON_CREATE);

        return $event->getCouponModel();
    }

    private function event(string $code): CouponCreateOrUpdateEvent
    {
        return new CouponCreateOrUpdateEvent(
            code: $code,
            serviceId: 'thelia.coupon.type.remove_x_amount',
            title: 'Welcome',
            effects: ['amount' => 10.0],
            shortDescription: '',
            description: '',
            isEnabled: true,
            expirationDate: new \DateTime('+1 month'),
            isAvailableOnSpecialOffers: false,
            isCumulative: false,
            isRemovingPostage: false,
            maxUsage: Coupon::UNLIMITED_COUPON_USE,
            locale: 'en_US',
            freeShippingForCountries: [],
            freeShippingForMethods: [],
            perCustomerUsageCount: false,
        );
    }

    /**
     * A cart of the session with one line of 10, filled on the given unit, or nationally.
     */
    private function cartOn(?SaleUnit $saleUnit): Cart
    {
        $this->buyFrom($saleUnit);
        $cart = $this->newEmptyCart();
        $this->addItem($cart, $this->product());
        $this->session()->setConsumedCoupons([]);
        $this->couponManager->invalidateCurrentCoupons();

        self::assertSame($saleUnit?->getId(), $cart->getSaleUnitId());

        return $cart;
    }

    private function buyFrom(?SaleUnit $saleUnit): void
    {
        $this->getService(SaleUnitContext::class)->setSaleUnit($saleUnit);
    }

    /**
     * @return list<int> the promotions the typed code brings to the cart
     */
    private function typed(string $code): array
    {
        $this->session()->setConsumedCoupons([$code]);
        $this->couponManager->invalidateCurrentCoupons();

        return $this->currentCouponIds();
    }

    /**
     * @return list<int>
     */
    private function currentCouponIds(): array
    {
        return array_values(array_map(
            static fn (CouponInterface $coupon): ?int => $coupon instanceof CouponAbstract ? $coupon->getCouponModelId() : null,
            $this->couponManager->getCurrentCoupons(),
        ));
    }

    private function alwaysMatching(): string
    {
        $conditions = new ConditionCollection();
        $conditions[] = $this->getService(MatchForEveryone::class);

        return $this->getService(ConditionFactory::class)->serializeConditionCollection($conditions);
    }
}
