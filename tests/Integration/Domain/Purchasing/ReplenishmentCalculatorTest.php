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

namespace Thelia\Tests\Integration\Domain\Purchasing;

use Thelia\Domain\Catalog\Stock\OutOfStockPolicy;
use Thelia\Domain\Purchasing\Enum\SalesForecastMode;
use Thelia\Domain\Purchasing\Enum\SupplierOrderState;
use Thelia\Domain\Purchasing\Event\SupplierOrderCreatedEvent;
use Thelia\Domain\Purchasing\Forecast\SeasonalSalesForecast;
use Thelia\Domain\Purchasing\Replenishment\ReplenishmentCalculator;
use Thelia\Domain\Purchasing\Replenishment\ReplenishmentCandidateReader;
use Thelia\Domain\Purchasing\Replenishment\ReplenishmentDraftCreator;
use Thelia\Domain\Purchasing\Replenishment\ReplenishmentItem;
use Thelia\Domain\Purchasing\Replenishment\ReplenishmentPlan;
use Thelia\Domain\Purchasing\Replenishment\ReplenishmentPlanCache;
use Thelia\Domain\Purchasing\Replenishment\ReplenishmentSettings;
use Thelia\Domain\Purchasing\Supplier\OrderingSupplierResolver;
use Thelia\Domain\Purchasing\Supplier\SupplierService;
use Thelia\Domain\Purchasing\SupplierOrder\Exception\SupplierOrderRefusedException;
use Thelia\Domain\Purchasing\SupplierOrder\SupplierOrderReceiver;
use Thelia\Domain\Purchasing\SupplierOrder\SupplierOrderRefAllocator;
use Thelia\Domain\Purchasing\SupplierOrder\SupplierOrderService;
use Thelia\Domain\Sequence\GaplessSequenceGenerator;
use Thelia\Model\ConfigQuery;
use Thelia\Model\OrderProduct;
use Thelia\Model\OrderStatus;
use Thelia\Model\ProductSaleElements;
use Thelia\Model\Supplier;
use Thelia\Model\SupplierOrder;
use Thelia\Model\SupplierOrderLineQuery;
use Thelia\Model\SupplierOrderQuery;
use Thelia\Test\FixtureFactory;
use Thelia\Test\IntegrationTestCase;
use Thelia\Test\Trait\RecordsSqlQueries;

final class ReplenishmentCalculatorTest extends IntegrationTestCase
{
    use PurchasingFixtures;
    use RecordsSqlQueries;

    private FixtureFactory $factory;

    private ReplenishmentCalculator $calculator;

    private \DateTimeImmutable $today;

    protected function setUp(): void
    {
        parent::setUp();
        $this->factory = $this->createFixtureFactory();
        $this->calculator = $this->getService(ReplenishmentCalculator::class);
        $this->today = new \DateTimeImmutable('today');
        ConfigQuery::write('low_stock_threshold', '5');
        ConfigQuery::write('replenishment_forecast_days', '90');
        ConfigQuery::write('replenishment_coverage_days', '30');
    }

    protected function tearDown(): void
    {
        ConfigQuery::resetCache();

        parent::tearDown();
    }

    public function testAPackRecordedWithDecimalsTheStockNoLongerCountsIsProposedInWholeUnits(): void
    {
        self::assertSame(10.0, ReplenishmentCalculator::proposedQuantity(0.0, 0.0, 0.0, 5.0, null, 2.5, 0), 'three packs of 2.5 make half a piece: four');
        self::assertSame(5.0, ReplenishmentCalculator::proposedQuantity(5.0, 0.0, 0.0, 0.0, null, 2.5, 0));
        self::assertSame(3.0, ReplenishmentCalculator::proposedQuantity(2.0, 0.0, 0.0, 0.0, null, 0.333, 0), 'no reasonable number of packs is whole');
    }

    public function testAnItemAtItsThresholdIsToOrderUntilWhatIsExpectedCoversIt(): void
    {
        $item = $this->stocked(3.0);
        $supplier = $this->supplier();
        $this->link($supplier, $item, ['isMain' => 1]);

        self::assertSame(3.0, $this->proposed($item)?->proposedQuantity, 'stock 3, threshold 5: back above the threshold');

        $service = $this->getService(SupplierOrderService::class);
        $order = $service->createDraft($supplier->getId());
        $service->addLine($order->getId(), $item->getId(), 10.0, 'en_US');
        $service->markSent($order->getId(), $this->today);

        self::assertNull($this->proposed($item), 'with 10 expected, nothing more to order');
    }

    public function testADraftOfSixAndNothingOrderedIsShownAsInDraftOnAnUncoveredNeed(): void
    {
        $item = $this->stocked(3.0);
        $supplier = $this->supplier();
        $this->link($supplier, $item, ['isMain' => 1]);
        $service = $this->getService(SupplierOrderService::class);
        $draft = $service->createDraft($supplier->getId());
        $service->addLine($draft->getId(), $item->getId(), 6.0, 'en_US');

        $proposed = $this->proposed($item);

        self::assertNotNull($proposed, 'a draft covers no need: the item is still listed');
        self::assertSame(6.0, $proposed->expected->inDraft, '6 in draft');
        self::assertSame(0.0, $proposed->expected->ordered(), 'nothing ordered');
    }

    public function testTheProposedQuantityDoesNotAskAgainWhatTheDraftHolds(): void
    {
        $item = $this->stocked(30.0);
        $supplier = $this->supplier(['leadTimeDays' => 20]);
        $this->link($supplier, $item, ['isMain' => 1]);
        $this->sold($item, 180.0);

        self::assertSame(70.0, $this->proposed($item)?->proposedQuantity, 'need of 100 less 30 in stock');

        $service = $this->getService(SupplierOrderService::class);
        $draft = $service->createDraft($supplier->getId());
        $service->addLine($draft->getId(), $item->getId(), 6.0, 'en_US');

        self::assertSame(64.0, $this->proposed($item)?->proposedQuantity, 'the 6 of the draft are not asked again');
    }

    public function testAThresholdOfZeroIsAThresholdNotTheOneOfTheShop(): void
    {
        $atZero = $this->stocked(0.0, ['threshold' => 0.0]);
        $aboveZero = $this->stocked(1.0, ['threshold' => 0.0]);

        self::assertNotNull($this->proposed($atZero), 'at its threshold of zero');
        self::assertNull($this->proposed($aboveZero), 'above its own threshold of zero, under the 5 of the shop');
    }

    public function testAnItemThatSellsIsToOrderAboveItsThresholdAndComesByThePack(): void
    {
        $item = $this->stocked(30.0);
        $supplier = $this->supplier(['leadTimeDays' => 20]);
        $link = $this->link($supplier, $item, ['isMain' => 1]);
        $link->setPackQuantity(6.0)->save($this->getPropelConnection());
        $this->sold($item, 180.0);

        $proposed = $this->proposed($item);

        self::assertNotNull($proposed, '2 a day for 20 days is more than the 30 in stock');
        self::assertEqualsWithDelta(2.0, $proposed->forecast->perDay, 0.000001);
        // 2 a day over 20 days to the arrival and 30 days after it: 100, less 30 in stock.
        self::assertEqualsWithDelta(100.0, $proposed->need, 0.000001);
        self::assertSame(72.0, $proposed->proposedQuantity, '70 rounded up to the pack of 6');
    }

    public function testTheMinimumComesBeforeThePack(): void
    {
        self::assertSame(12.0, ReplenishmentCalculator::proposedQuantity(4.0, 0.0, 0.0, -1.0, 10.0, 6.0));

        $item = $this->stocked(3.0);
        $link = $this->link($this->supplier(), $item, ['isMain' => 1]);
        $link->setMinimumQuantity(10.0)->setPackQuantity(6.0)->save($this->getPropelConnection());

        self::assertSame(12.0, $this->proposed($item)?->proposedQuantity, 'a need of 3 raised to 10, then to 12');
    }

    public function testADecimalNeedIsNotRoundedBeforeThePack(): void
    {
        // A need of 2.6 kg over 0.3 kg in stock leaves 2.3: 2.5 by packs of a quarter. Rounding the
        // need to 3 first would have given 2.75.
        self::assertSame(2.5, ReplenishmentCalculator::proposedQuantity(2.6, 0.3, 0.0, 0.0, null, 0.25, 3));
        self::assertSame(2.3, ReplenishmentCalculator::proposedQuantity(2.6, 0.3, 0.0, 0.0, null, null, 3));
        self::assertSame(3.0, ReplenishmentCalculator::proposedQuantity(2.6, 0.3, 0.0, 0.0, null, null, 0), 'a stock sold by the piece');
    }

    public function testAClosureOfTheSupplierRaisesTheQuantityAndGivesTheDayToOrderBefore(): void
    {
        $open = $this->stocked(30.0);
        $closed = $this->stocked(30.0);
        $openSupplier = $this->supplier(['leadTimeDays' => 20]);
        $closedSupplier = $this->supplier(['leadTimeDays' => 20]);
        $this->link($openSupplier, $open, ['isMain' => 1]);
        $this->link($closedSupplier, $closed, ['isMain' => 1]);
        $this->sold($open, 180.0);
        $this->sold($closed, 180.0);
        $startsOn = $this->today->modify('+10 days');
        $this->closure($closedSupplier, $startsOn->format('Y-m-d'), $startsOn->modify('+20 days')->format('Y-m-d'));

        $plan = $this->plan();

        self::assertSame(70.0, $plan->item($open->getId())?->proposedQuantity);
        // The 21 days of closure push the arrival back: 2 a day for 21 more days.
        self::assertSame(112.0, $plan->item($closed->getId())?->proposedQuantity);
        self::assertSame($startsOn->modify('-1 day')->format('Y-m-d'), $plan->group($closedSupplier->getId())?->orderBefore?->format('Y-m-d'));
        self::assertSame($startsOn->format('Y-m-d'), $plan->group($closedSupplier->getId())?->closure?->startsOn->format('Y-m-d'));
        self::assertNull($plan->group($openSupplier->getId())?->orderBefore);
    }

    public function testCreatingTheOrdersGivesOneDraftPerSupplierAndTheItemsStayWithTheirDraft(): void
    {
        $first = $this->stocked(3.0);
        $second = $this->stocked(2.0);
        $firstSupplier = $this->supplier();
        $secondSupplier = $this->supplier();
        $this->link($firstSupplier, $first, ['isMain' => 1]);
        $this->link($secondSupplier, $second, ['isMain' => 1]);

        $drafts = $this->getService(ReplenishmentDraftCreator::class)->createDrafts([
            $firstSupplier->getId() => [$first->getId() => 3.0],
            $secondSupplier->getId() => [$second->getId() => 4.0],
        ], 'en_US');

        self::assertCount(2, $drafts);
        self::assertSame([$firstSupplier->getId(), $secondSupplier->getId()], array_map(static fn ($draft): int => $draft->getSupplierId(), $drafts));
        self::assertSame(4.0, SupplierOrderLineQuery::create()->filterBySupplierOrderId($drafts[1]->getId())->findOne()?->getQuantity());

        $plan = $this->plan();

        self::assertSame(3.0, $plan->item($first->getId())?->expected->inDraft, 'still listed, its draft shown');
        self::assertSame(0.0, $plan->item($first->getId())?->proposedQuantity, 'the draft holds what is to order');
        self::assertSame(4.0, $plan->item($second->getId())?->expected->inDraft);
    }

    public function testAnArticleIsOnlyOrderedFromASupplierTheScreenOffers(): void
    {
        $item = $this->stocked(0.0);
        $offered = $this->supplier();
        $this->link($offered, $item, ['isMain' => 1]);
        $inactive = $this->supplier(['active' => 0]);
        $this->link($inactive, $item, ['position' => 1]);
        $notAgain = $this->supplier();
        $this->link($notAgain, $item, ['position' => 2, 'doNotReorder' => 1]);
        $virtual = $this->stocked(0.0);
        $virtual->getProduct()?->setVirtual(1)->save($this->getPropelConnection());
        $this->link($offered, $virtual, ['isMain' => 1]);
        $creator = $this->getService(ReplenishmentDraftCreator::class);
        $before = SupplierOrderQuery::create()->count();

        foreach ([
            'not linked' => [$this->supplier()->getId(), $item->getId()],
            'inactive' => [$inactive->getId(), $item->getId()],
            'not ordered from again' => [$notAgain->getId(), $item->getId()],
            'a virtual article' => [$offered->getId(), $virtual->getId()],
        ] as $case => [$supplierId, $itemId]) {
            try {
                // The valid supplier comes first: a refusal further down writes nothing either.
                $creator->createDrafts([$offered->getId() => [$item->getId() => 1.0], $supplierId => [$itemId => 1.0]], 'en_US');
                self::fail($case.': refused');
            } catch (SupplierOrderRefusedException $refusal) {
                self::assertSame(SupplierOrderRefusedException::NOT_ORDERED_FROM, $refusal->getReason(), $case);
            }
        }

        self::assertSame($before, SupplierOrderQuery::create()->count(), 'no draft written');
    }

    public function testTheDraftsAreCreatedAllAtOnceOrNone(): void
    {
        $first = $this->stocked(0.0);
        $second = $this->stocked(0.0);
        $firstSupplier = $this->supplier();
        $secondSupplier = $this->supplier();
        $this->link($firstSupplier, $first, ['isMain' => 1]);
        $this->link($secondSupplier, $second, ['isMain' => 1]);
        // The first draft gets PO00001001; every reference the second one could take is taken.
        $this->getService(GaplessSequenceGenerator::class)->set(SupplierOrderRefAllocator::SEQUENCE_NAME, 1000, $this->getPropelConnection());
        ConfigQuery::write(SupplierOrderRefAllocator::CONFIG_FORMAT, SupplierOrderRefAllocator::DEFAULT_FORMAT);

        foreach (range(1002, 1006) as $number) {
            (new SupplierOrder())
                ->setRef(\sprintf(SupplierOrderRefAllocator::DEFAULT_FORMAT, $number))
                ->setSupplierId($firstSupplier->getId())
                ->setCurrencyId($firstSupplier->getCurrencyId())
                ->setState(SupplierOrderState::Draft->value)
                ->save($this->getPropelConnection());
        }

        $created = [];
        $this->getService('event_dispatcher')->addListener(SupplierOrderCreatedEvent::class, static function (SupplierOrderCreatedEvent $event) use (&$created): void {
            $created[] = $event;
        });

        try {
            $this->getService(ReplenishmentDraftCreator::class)->createDrafts([
                $firstSupplier->getId() => [$first->getId() => 3.0],
                $secondSupplier->getId() => [$second->getId() => 4.0],
            ], 'en_US');
            self::fail('the second draft cannot be numbered');
        } catch (\LogicException) {
        }

        // The test runs in a transaction of its own, so a nested rollback leaves the rows in sight:
        // what shows the first draft was not committed apart is that nothing was announced.
        self::assertSame([], $created, 'one transaction for the lot: no draft committed on its own');
        self::assertFalse($this->getPropelConnection()->isCommitable(), 'the whole lot rolled back');
    }

    public function testThePlanKeptIsForgottenWhenADraftIsCreatedOrAnOrderReceived(): void
    {
        $cache = $this->getService(ReplenishmentPlanCache::class);
        $cache->clear();
        $item = $this->stocked(0.0);
        $supplier = $this->supplier();
        $this->link($supplier, $item, ['isMain' => 1]);
        $other = $this->stocked(0.0);
        $this->link($supplier, $other, ['isMain' => 1]);

        self::assertNotNull($cache->plan($this->today)->item($item->getId()));

        $item->setQuantity(100.0)->save($this->getPropelConnection());
        self::assertNotNull($cache->plan($this->today)->item($item->getId()), 'kept: a stock moved by hand shows within the lifetime');

        [$draft] = $this->getService(ReplenishmentDraftCreator::class)->createDrafts([$supplier->getId() => [$other->getId() => 1.0]], 'en_US');
        self::assertNull($cache->plan($this->today)->item($item->getId()), 'a draft created: computed again');

        $item->setQuantity(0.0)->save($this->getPropelConnection());
        self::assertNull($cache->plan($this->today)->item($item->getId()), 'kept again');

        $this->getService(SupplierOrderService::class)->markSent($draft->getId(), $this->today);
        $line = SupplierOrderLineQuery::create()->filterBySupplierOrderId($draft->getId())->findOne();
        $item->setQuantity(100.0)->save($this->getPropelConnection());
        $cache->refresh($this->today);
        $item->setQuantity(0.0)->save($this->getPropelConnection());
        $this->getService(SupplierOrderReceiver::class)->receive($draft->getId(), [$line?->getId() => 1.0], null);
        self::assertNotNull($cache->plan($this->today)->item($item->getId()), 'a reception: computed again');
        $cache->clear();
    }

    public function testThePlanKeptIsForgottenWhenASupplierOrTheLinesOfADraftChange(): void
    {
        $cache = $this->getService(ReplenishmentPlanCache::class);
        $cache->clear();
        $item = $this->stocked(0.0);
        $supplier = $this->supplier(['leadTimeDays' => 5]);
        $this->link($supplier, $item, ['isMain' => 1]);
        $other = $this->stocked(0.0);
        $this->link($supplier, $other, ['isMain' => 1]);

        self::assertSame($this->today->modify('+5 days')->format('Y-m-d'), $cache->plan($this->today)->item($item->getId())?->arrivalOn->format('Y-m-d'));

        $this->getService(SupplierService::class)->addClosure($supplier->getId(), $this->today, $this->today->modify('+10 days'), null);
        self::assertSame($this->today->modify('+15 days')->format('Y-m-d'), $cache->plan($this->today)->item($item->getId())?->arrivalOn->format('Y-m-d'), 'a closure added: computed again');

        $draft = $this->getService(SupplierOrderService::class)->createDraft($supplier->getId());
        self::assertSame(0.0, $cache->plan($this->today)->item($item->getId())?->expected->inDraft);
        $this->getService(SupplierOrderService::class)->addLine($draft->getId(), $item->getId(), 3.0, 'en_US');
        self::assertSame(3.0, $cache->plan($this->today)->item($item->getId())?->expected->inDraft, 'a line added to a draft: computed again');
        $cache->clear();
    }

    public function testCancelledAndUnpaidOrdersAreNotSales(): void
    {
        $item = $this->stocked(30.0);
        $this->link($this->supplier(['leadTimeDays' => 20]), $item, ['isMain' => 1]);
        $this->sold($item, 180.0, OrderStatus::CODE_CANCELED);
        $this->sold($item, 180.0, OrderStatus::CODE_NOT_PAID);

        self::assertNull($this->proposed($item), 'no sale counted, 30 in stock is above the threshold');
    }

    public function testTheOwnLeadTimeOfTheLinkWinsAndAnEmptyOneTakesTheDefaultOfTheShop(): void
    {
        $own = $this->stocked(3.0);
        $none = $this->stocked(3.0);
        $supplier = $this->supplier(['leadTimeDays' => 20]);
        $this->link($supplier, $own, ['isMain' => 1, 'leadTimeDays' => 4]);
        $unknown = $this->supplier();
        $this->link($unknown, $none, ['isMain' => 1]);

        $plan = $this->plan();

        self::assertSame(4, $plan->item($own->getId())?->leadTime->days);
        self::assertTrue($plan->item($own->getId())?->leadTime->known);
        self::assertSame($this->today->modify('+4 days')->format('Y-m-d'), $plan->item($own->getId())?->arrivalOn->format('Y-m-d'));
        self::assertSame(7, $plan->item($none->getId())?->leadTime->days, 'the default of the shop');
        self::assertFalse($plan->item($none->getId())?->leadTime->known);
        self::assertTrue($plan->item($none->getId())?->leadTime->isEstimated(), 'shown as an estimated lead time');
        self::assertSame($this->today->modify('+7 days')->format('Y-m-d'), $plan->item($none->getId())?->arrivalOn->format('Y-m-d'));
    }

    public function testWithNoLeadTimeAnywhereTheDefaultBringsTheForecastOfItsDaysIn(): void
    {
        // 180 sold over the 90 days of the forecast: 2 a day. 10 in stock, above the threshold of 5.
        $item = $this->stocked(10.0);
        $this->link($this->supplier(), $item, ['isMain' => 1]);
        $this->sold($item, 180.0);

        $proposed = $this->proposed($item);
        self::assertNotNull($proposed, 'the 14 sold over the 7 days of the default exceed the stock of 10');
        self::assertSame(7, $proposed->leadTime->days);
        self::assertSame(64.0, $proposed->proposedQuantity, '2 a day over the 7 days to the arrival and the 30 days covered, less the stock of 10');

        ConfigQuery::write(ReplenishmentSettings::DEFAULT_LEAD_TIME_DAYS, '0');
        self::assertNull($this->proposed($item), 'a default of zero: a delivery the same day, above the threshold nothing is to order, as before');
    }

    public function testTheLeadTimeOfTheSupplierWinsOverTheDefault(): void
    {
        $item = $this->stocked(10.0);
        $this->link($this->supplier(['leadTimeDays' => 3]), $item, ['isMain' => 1]);
        $this->sold($item, 180.0);
        ConfigQuery::write(ReplenishmentSettings::DEFAULT_LEAD_TIME_DAYS, '30');

        self::assertNull($this->proposed($item), 'the 6 sold over the 3 days of the supplier stay under the stock of 10; the 60 of the default are not counted');
    }

    public function testAnItemWithoutASupplierCountsTheDefaultToo(): void
    {
        $item = $this->stocked(10.0);
        $this->sold($item, 180.0);

        $plan = $this->plan();
        self::assertContains($item->getId(), $this->idsOf($plan, null), 'in the group without a supplier');
        self::assertSame(7, $plan->item($item->getId())?->leadTime->days);
        self::assertTrue($plan->item($item->getId())?->leadTime->isEstimated());
        self::assertSame($this->today->modify('+7 days')->format('Y-m-d'), $plan->item($item->getId())?->arrivalOn->format('Y-m-d'), 'calendar days, no closure to skip');

        ConfigQuery::write(ReplenishmentSettings::DEFAULT_LEAD_TIME_DAYS, '0');
        self::assertNotContains($item->getId(), $this->idsOf($this->plan(), null), 'a default of zero: as before');
    }

    public function testThePlanKeptIsComputedAgainWhenTheDefaultLeadTimeChanges(): void
    {
        $cache = $this->getService(ReplenishmentPlanCache::class);
        $cache->clear();
        $item = $this->stocked(0.0);
        $this->link($this->supplier(), $item, ['isMain' => 1]);

        self::assertSame(7, $cache->plan($this->today)->item($item->getId())?->leadTime->days);

        ConfigQuery::write(ReplenishmentSettings::DEFAULT_LEAD_TIME_DAYS, '12');
        self::assertSame(12, $cache->plan($this->today)->item($item->getId())?->leadTime->days, 'kept for another default: computed again');
        $cache->clear();
    }

    public function testAnInactiveMainSupplierGivesWayToTheNextOneThenToNoSupplier(): void
    {
        $item = $this->stocked(3.0);
        $main = $this->supplier(['active' => 0]);
        $next = $this->supplier();
        $this->link($main, $item, ['isMain' => 1]);
        $this->link($next, $item, ['position' => 1]);
        $alone = $this->stocked(3.0);
        $this->link($this->supplier(['active' => 0]), $alone, ['isMain' => 1]);

        $plan = $this->plan();

        self::assertContains($item->getId(), $this->idsOf($plan, $next->getId()));
        self::assertSame([$next->getId()], array_keys($plan->item($item->getId())->linkedSuppliers ?? []));
        self::assertContains($alone->getId(), $this->idsOf($plan, null), 'no active supplier: the group without a supplier');
        self::assertNull($plan->group(null)?->supplierName);
    }

    public function testTheItemsNotToReplenishAreLeftOut(): void
    {
        $offline = $this->stocked(0.0);
        $offline->getProduct()?->setVisible(0)->save($this->getPropelConnection());
        $atEachSale = $this->stocked(-4.0);
        $atEachSale->setOutOfStockPolicy(OutOfStockPolicy::OrderFromSupplier->value)->save($this->getPropelConnection());
        $this->link($this->supplier(), $atEachSale, ['isMain' => 1]);
        $notAgain = $this->stocked(0.0);
        $this->link($this->supplier(), $notAgain, ['isMain' => 1, 'doNotReorder' => 1]);
        $inactiveThenNotAgain = $this->stocked(0.0);
        $this->link($this->supplier(['active' => 0]), $inactiveThenNotAgain, ['isMain' => 1]);
        $this->link($this->supplier(), $inactiveThenNotAgain, ['position' => 1, 'doNotReorder' => 1]);
        $kept = $this->stocked(0.0);
        $hidden = $this->stocked(0.0);
        $hidden->setVisible(0)->save($this->getPropelConnection());

        $plan = $this->plan();

        self::assertNull($plan->item($offline->getId()), 'a product off line');
        self::assertNull($plan->item($hidden->getId()), 'a combination hidden from the shop');
        self::assertNull($plan->item($atEachSale->getId()), 'ordered at each sale: its stock below zero is expected');
        self::assertNull($plan->item($notAgain->getId()), 'its only supplier is not ordered from again');
        self::assertContains($inactiveThenNotAgain->getId(), $this->idsOf($plan, null), 'an inactive main supplier and the other one not ordered from again: listed without a supplier');
        self::assertNotNull($plan->item($kept->getId()), 'no supplier at all: listed without one');
    }

    public function testACombinationOrderedAtEachSaleLeftWithNoSupplierIsListedWithWhatItLacks(): void
    {
        $sold = $this->stocked(-3.0);
        $sold->setOutOfStockPolicy(OutOfStockPolicy::OrderFromSupplier->value)->save($this->getPropelConnection());
        $nothingShort = $this->stocked(0.0);
        $nothingShort->setOutOfStockPolicy(OutOfStockPolicy::OrderFromSupplier->value)->save($this->getPropelConnection());

        $plan = $this->plan();

        self::assertContains($sold->getId(), $this->idsOf($plan, null), 'no supplier order can be created at its sales: the merchant is told here');
        self::assertSame(3.0, $plan->item($sold->getId())?->proposedQuantity);
        self::assertNull($plan->item($nothingShort->getId()), 'nothing is short');

        ConfigQuery::write(ReplenishmentSettings::SAFETY_DAYS, '3');
        ConfigQuery::resetCache();
        $item = $this->plan()->item($sold->getId());
        self::assertSame([3.0, 0], [$item?->proposedQuantity, $item?->safetyDays], 'the safety days of the shop do not count there');
    }

    public function testOnlyTheItemsOfTheSupplierAsked(): void
    {
        $mine = $this->stocked(0.0);
        $other = $this->stocked(0.0);
        $supplier = $this->supplier();
        $this->link($supplier, $mine, ['isMain' => 1]);
        $this->link($this->supplier(), $other, ['isMain' => 1]);

        $plan = $this->calculator->compute($this->today, $supplier->getId());

        self::assertNotNull($plan->item($mine->getId()));
        self::assertNull($plan->item($other->getId()));
        self::assertCount(1, $plan->groups);
    }

    public function testTheNumberOfQueriesDoesNotGrowWithTheNumberOfSuppliers(): void
    {
        $queries = [];
        // What a first computation reads once for the whole process is not counted.
        $this->stocked(0.0);
        $this->plan();

        foreach ([1, 4] as $suppliers) {
            for ($i = 0; $i < $suppliers; ++$i) {
                $this->link($this->supplier(), $this->stocked(0.0), ['isMain' => 1]);
            }

            $queries[$suppliers] = \count($this->recordSqlQueries(fn (): ReplenishmentPlan => $this->plan()));
        }

        self::assertSame($queries[1], $queries[4]);
    }

    public function testAGroupAddsUpItsLinesAndWhatIsLeftForFreeShipping(): void
    {
        $item = $this->stocked(3.0);
        $supplier = $this->supplier();
        $supplier->setFreeShippingAmount('100')->save($this->getPropelConnection());
        $this->link($supplier, $item, ['isMain' => 1, 'price' => '4.5']);

        $group = $this->plan()->group($supplier->getId());

        self::assertSame('13.500000', $group?->total(), '3 at 4.5');
        self::assertSame('86.500000', $group?->remainingForFreeShipping());
    }

    public function testTheSupplierToOrderFromIsTheOneTheResolverChooses(): void
    {
        $items = $this->saleElements($this->factory, 5);
        $inactive = $this->supplier(['active' => 0]);
        [$first, $second, $third] = [$this->supplier(), $this->supplier(), $this->supplier()];
        // Main inactive: the next by position.
        $this->link($inactive, $items[0], ['isMain' => 1]);
        $this->link($third, $items[0], ['position' => 2]);
        $this->link($second, $items[0], ['position' => 1]);
        // Main not ordered again: the next one.
        $this->link($first, $items[1], ['isMain' => 1, 'doNotReorder' => 1]);
        $this->link($second, $items[1]);
        // Same position: the first link created.
        $this->link($third, $items[2]);
        $this->link($first, $items[2]);
        // The main one wins over a better position.
        $this->link($first, $items[3], ['position' => 0]);
        $this->link($second, $items[3], ['isMain' => 1, 'position' => 5]);
        // Nothing to order from.
        $this->link($inactive, $items[4], ['isMain' => 1]);

        $ids = array_map(static fn (ProductSaleElements $item): int => $item->getId(), $items);
        $resolved = array_map(static fn ($link): int => $link->getSupplierId(), $this->getService(OrderingSupplierResolver::class)->forSaleElements($ids));
        $read = [];

        foreach ($this->getService(ReplenishmentCandidateReader::class)->candidates($ids) as $candidate) {
            if (null !== $candidate->supplierId) {
                $read[$candidate->productSaleElementsId] = $candidate->supplierId;
            }
        }

        ksort($resolved);
        ksort($read);
        self::assertSame([$ids[0] => $second->getId(), $ids[1] => $second->getId(), $ids[2] => $third->getId(), $ids[3] => $second->getId()], $read);
        self::assertSame($resolved, $read);
    }

    public function testSafetyDaysOfTheShopProposeAnItemEarlierAndCountInItsQuantity(): void
    {
        $item = $this->sellingOneADay(7.0);
        $this->shopSafetyDays(3);

        $proposed = $this->proposed($item);

        self::assertNotNull($proposed, '7 in stock do not cover the 8 days to the arrival and of safety');
        self::assertEqualsWithDelta(38.0, $proposed->need, 0.000001, '1 a day over 5 + 3 + 30 days');
        self::assertSame(31.0, $proposed->proposedQuantity);
    }

    public function testWithNoSafetyDaysAnItemCoveredUntilItsArrivalIsNotProposed(): void
    {
        $item = $this->sellingOneADay(7.0);
        $this->shopSafetyDays(0);

        self::assertNull($this->proposed($item));
    }

    public function testAStockCoveringTheLeadTimeAndTheSafetyDaysIsNotProposed(): void
    {
        $item = $this->sellingOneADay(8.0);
        $this->shopSafetyDays(3);

        self::assertNull($this->proposed($item));
    }

    public function testSafetyDaysOfTheSupplierWinOverThoseOfTheShop(): void
    {
        $this->shopSafetyDays(3);
        $far = $this->stocked(7.0);
        $near = $this->stocked(7.0);
        $farSupplier = $this->supplier(['leadTimeDays' => 5]);
        $this->supplierSafetyDays($farSupplier, 10);
        $this->link($farSupplier, $far, ['isMain' => 1]);
        $this->link($this->supplier(['leadTimeDays' => 5]), $near, ['isMain' => 1]);
        $this->sold($far, 90.0);
        $this->sold($near, 90.0);

        $plan = $this->plan();

        self::assertSame(38.0, $plan->item($far->getId())?->proposedQuantity, 'a need of 45: 10 days of the supplier');
        self::assertSame(31.0, $plan->item($near->getId())?->proposedQuantity, 'a need of 38: 3 days of the shop');
    }

    public function testASupplierWithZeroSafetyDaysAppliesNone(): void
    {
        $this->shopSafetyDays(3);
        $item = $this->stocked(7.0);
        $supplier = $this->supplier(['leadTimeDays' => 5]);
        $this->supplierSafetyDays($supplier, 0);
        $this->link($supplier, $item, ['isMain' => 1]);
        $this->sold($item, 90.0);

        self::assertNull($this->proposed($item));
    }

    public function testSafetyDaysCountInTheSeasonalSalesForecast(): void
    {
        $item = $this->sellingBySeason(7.0, [1 => 35.0, 36 => 30.0]);
        $this->shopSafetyDays(3);

        $proposed = $this->proposed($item);

        self::assertNotNull($proposed);
        self::assertSame(SalesForecastMode::Seasonal, $proposed->forecast->method);
        self::assertEqualsWithDelta(65.0, $proposed->need, 0.000001, 'the 30 sold last year during the safety days count');
        self::assertEqualsWithDelta(65.0 / 38, $proposed->forecast->perDay, 0.000001);
        self::assertSame(58.0, $proposed->proposedQuantity);
    }

    public function testASeasonalItemWithNoSalesBeforeTheSafetyDaysIsOrderedWithoutThem(): void
    {
        $item = $this->sellingBySeason(4.0, [36 => 2.0]);
        $this->shopSafetyDays(0);

        $proposed = $this->proposed($item);

        self::assertEqualsWithDelta(35.0, $proposed?->need, 0.000001);
        self::assertSame(31.0, $proposed?->proposedQuantity);
    }

    public function testASmallerSeasonalForecastOverTheSafetyDaysDoesNotLowerTheQuantity(): void
    {
        // With the safety days the season gives a need of 2, without them the simple forecast gives 35.
        $item = $this->sellingBySeason(4.0, [36 => 2.0]);
        $this->shopSafetyDays(3);

        $proposed = $this->proposed($item);

        self::assertEqualsWithDelta(35.0, $proposed?->need, 0.000001);
        self::assertSame(31.0, $proposed?->proposedQuantity);
        self::assertSame(SalesForecastMode::Simple, $proposed?->forecast->method, 'the forecast which gave the need');
    }

    public function testSafetyDaysChangedAreSeenOnTheNextReadOfThePlanKept(): void
    {
        $cache = $this->getService(ReplenishmentPlanCache::class);
        $cache->clear();
        $item = $this->sellingOneADay(7.0);
        $this->shopSafetyDays(0);
        self::assertNull($cache->plan($this->today)->item($item->getId()));

        $this->shopSafetyDays(3);

        self::assertNotNull($cache->plan($this->today)->item($item->getId()), 'kept for other safety days: computed again');
        $cache->clear();
    }

    public function testSafetyDaysOfTheShopApplyToAnItemWithoutASupplier(): void
    {
        $item = $this->stocked(9.0);
        $this->sold($item, 90.0);
        $this->shopSafetyDays(3);

        $proposed = $this->proposed($item);

        self::assertNotNull($proposed, '9 in stock do not cover the 7 days of the default lead time and the 3 of safety');
        self::assertSame(31.0, $proposed->proposedQuantity, 'a need of 40');
    }

    public function testSafetyDaysRetainedAreCarriedByTheItemAndThoseOfTheShopByThePlan(): void
    {
        $this->shopSafetyDays(3);
        $item = $this->stocked(0.0);
        $supplier = $this->supplier();
        $this->supplierSafetyDays($supplier, 10);
        $this->link($supplier, $item, ['isMain' => 1]);

        self::assertTrue(property_exists(ReplenishmentItem::class, 'safetyDays'), 'ReplenishmentItem::$safetyDays');
        self::assertTrue(property_exists(ReplenishmentPlan::class, 'safetyDays'), 'ReplenishmentPlan::$safetyDays');

        $plan = $this->plan();

        self::assertSame(10, $plan->item($item->getId())?->safetyDays);
        self::assertSame(3, $plan->safetyDays);
    }

    public function testWithSafetyDaysAtZeroTheQuantityIsTheOneOfBefore(): void
    {
        $item = $this->sellingOneADay(4.0);
        $this->shopSafetyDays(0);

        $proposed = $this->proposed($item);

        self::assertEqualsWithDelta(35.0, $proposed?->need, 0.000001);
        self::assertSame(31.0, $proposed?->proposedQuantity);
    }

    private function plan(): ReplenishmentPlan
    {
        return $this->calculator->compute($this->today);
    }

    private function proposed(ProductSaleElements $item): ?ReplenishmentItem
    {
        return $this->plan()->item($item->getId());
    }

    /**
     * @return list<int>
     */
    private function idsOf(ReplenishmentPlan $plan, ?int $supplierId): array
    {
        return array_map(static fn (ReplenishmentItem $item): int => $item->productSaleElementsId, $plan->group($supplierId)->items ?? []);
    }

    /**
     * @param array{threshold?: float} $values
     */
    private function stocked(float $stock, array $values = []): ProductSaleElements
    {
        [$item] = $this->saleElements($this->factory);
        $item
            ->setQuantity($stock)
            ->setLowStockThreshold($values['threshold'] ?? null)
            ->setOutOfStockPolicy(OutOfStockPolicy::Refuse->value)
            ->save($this->getPropelConnection());

        return $item;
    }

    private function shopSafetyDays(int $days): void
    {
        ConfigQuery::write(ReplenishmentSettings::SAFETY_DAYS, (string) $days);
    }

    private function supplierSafetyDays(Supplier $supplier, int $days): void
    {
        self::assertTrue(method_exists($supplier, 'setSafetyDays'), 'Supplier::setSafetyDays()');
        $supplier->setSafetyDays($days)->save($this->getPropelConnection());
    }

    /** 1 sale a day, a lead time of 5 days. */
    private function sellingOneADay(float $stock): ProductSaleElements
    {
        $item = $this->stocked($stock);
        $this->link($this->supplier(['leadTimeDays' => 5]), $item, ['isMain' => 1]);
        $this->sold($item, 90.0);

        return $item;
    }

    /**
     * As sellingOneADay(), forecast by season with a trend of 1.
     *
     * @param array<int, float> $lastYear the quantities sold, by day of the same period a year earlier
     */
    private function sellingBySeason(float $stock, array $lastYear): ProductSaleElements
    {
        ConfigQuery::write(ReplenishmentSettings::FORECAST_MODE, SalesForecastMode::Seasonal->value);
        $item = $this->sellingOneADay($stock);
        $item->getProduct()?->setCreatedAt($this->today->modify('-3 years'))->save($this->getPropelConnection());
        $yearAgo = $this->today->modify(\sprintf('-%d days', SeasonalSalesForecast::daysInTheYearBefore($this->today)));
        $this->sold($item, 90.0, on: $yearAgo->modify('-10 days'));

        foreach ($lastYear as $day => $quantity) {
            $this->sold($item, $quantity, on: $yearAgo->modify(\sprintf('+%d days', $day)));
        }

        return $item;
    }

    private function sold(ProductSaleElements $item, float $quantity, string $status = OrderStatus::CODE_PAID, ?\DateTimeImmutable $on = null): void
    {
        $order = $this->factory->order(null, ['statusCode' => $status]);
        $order->setCreatedAt($on ?? $this->today->modify('-10 days'))->save($this->getPropelConnection());
        $this->factory->orderProduct($order, ['productSaleElementsId' => $item->getId(), 'quantity' => $quantity, 'lineType' => OrderProduct::LINE_TYPE_PRODUCT]);
    }
}
