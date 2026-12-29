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

use Propel\Runtime\Propel;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Thelia\Domain\Purchasing\Enum\SupplierOrderState;
use Thelia\Domain\Purchasing\Event\SupplierOrderCreatedEvent;
use Thelia\Domain\Purchasing\Event\SupplierOrderSentEvent;
use Thelia\Domain\Purchasing\Event\SupplierOrderStateChangedEvent;
use Thelia\Domain\Purchasing\Replenishment\ReplenishmentSettings;
use Thelia\Domain\Purchasing\SupplierOrder\Exception\SupplierOrderRefusedException;
use Thelia\Domain\Purchasing\SupplierOrder\ExpectedQuantityReader;
use Thelia\Domain\Purchasing\SupplierOrder\SupplierAcknowledgement;
use Thelia\Domain\Purchasing\SupplierOrder\SupplierOrderDocumentContext;
use Thelia\Domain\Purchasing\SupplierOrder\SupplierOrderService;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Currency;
use Thelia\Model\Map\SupplierOrderLineTableMap;
use Thelia\Model\Map\SupplierOrderTableMap;
use Thelia\Model\SupplierOrder;
use Thelia\Model\SupplierOrderLineQuery;
use Thelia\Test\FixtureFactory;
use Thelia\Test\IntegrationTestCase;

final class SupplierOrderServiceTest extends IntegrationTestCase
{
    use PurchasingFixtures;
    use SupplierOrderFixtures;

    private FixtureFactory $factory;

    private SupplierOrderService $service;

    private ExpectedQuantityReader $expected;

    protected function setUp(): void
    {
        parent::setUp();
        $this->factory = $this->createFixtureFactory();
        $this->service = $this->getService(SupplierOrderService::class);
        $this->expected = $this->getService(ExpectedQuantityReader::class);
    }

    protected function tearDown(): void
    {
        ConfigQuery::resetCache();

        parent::tearDown();
    }

    public function testADraftIsNumberedInTheShopFormatAndTakesTheCurrencyOfTheSupplier(): void
    {
        $currency = $this->factory->currency(['code' => 'USD', 'rate' => 1.1]);
        $supplier = $this->supplier(['currencyId' => $currency->getId()]);
        $created = [];
        $listener = static function (SupplierOrderCreatedEvent $event) use (&$created): void {
            $created[] = $event->getSupplierOrder()->getId();
        };
        $dispatcher = $this->getService(EventDispatcherInterface::class);
        $dispatcher->addListener(SupplierOrderCreatedEvent::class, $listener);

        try {
            $first = $this->service->createDraft($supplier->getId());
            $second = $this->service->createDraft($supplier->getId());
        } finally {
            $dispatcher->removeListener(SupplierOrderCreatedEvent::class, $listener);
        }

        self::assertMatchesRegularExpression('/^PO\d{8}$/', (string) $first->getRef());
        self::assertSame((int) substr((string) $first->getRef(), 2) + 1, (int) substr((string) $second->getRef(), 2), 'the sequence has no gap');
        self::assertSame(SupplierOrderState::Draft->value, $first->getState());
        self::assertSame($currency->getId(), $first->getCurrencyId());
        self::assertSame([$first->getId(), $second->getId()], $created);
    }

    public function testTheShopSetsTheFormatOfTheReferenceAndATypoFallsBackOnTheDefault(): void
    {
        $supplier = $this->supplier();

        ConfigQuery::write('supplier_order_ref_format', 'ACH-%06d');
        self::assertMatchesRegularExpression('/^ACH-\d{6}$/', (string) $this->service->createDraft($supplier->getId())->getRef());

        ConfigQuery::write('supplier_order_ref_format', 'ACH-%s');
        self::assertMatchesRegularExpression('/^PO\d{8}$/', (string) $this->service->createDraft($supplier->getId())->getRef());
    }

    public function testAnUnknownSupplierIsRefused(): void
    {
        $this->expectExceptionObject(SupplierOrderRefusedException::supplierNotFound(999999));

        $this->service->createDraft(999999);
    }

    public function testALineTakesTheReferenceAndThePriceOfTheSupplierAndIsRoundedUpToThePack(): void
    {
        [$saleElements] = $this->saleElements($this->factory);
        $supplier = $this->supplier();
        $link = $this->link($supplier, $saleElements, ['price' => '4.5']);
        $link->setSupplierRef('TS-BLK-M')->setPackQuantity(6.0)->save($this->getPropelConnection());
        $order = $this->service->createDraft($supplier->getId());

        $line = $this->service->addLine($order->getId(), $saleElements->getId(), 5.0, 'en_US');

        self::assertSame(6.0, $line->getQuantity(), 'a quantity of 5 on an article sold by 6 becomes 6');
        self::assertSame('TS-BLK-M', $line->getSupplierRef());
        self::assertSame('4.500000', $line->getUnitPrice());
        self::assertSame($saleElements->getRef(), $line->getProductSaleElementsRef());
        self::assertNotSame('', $line->getTitle());

        $again = $this->service->addLine($order->getId(), $saleElements->getId(), 1.0, 'en_US');

        self::assertSame($line->getId(), $again->getId(), 'the same article adds to its line');
        self::assertSame(12.0, $this->freshLine($line)->getQuantity());
    }

    public function testAChangedQuantityIsRaisedToTheMinimumThenRoundedUpToThePackAsWhenAdded(): void
    {
        [$saleElements] = $this->saleElements($this->factory);
        $supplier = $this->supplier();
        $link = $this->link($supplier, $saleElements, ['price' => '4.5']);
        $link->setMinimumQuantity(10.0)->setPackQuantity(6.0)->save($this->getPropelConnection());
        $order = $this->service->createDraft($supplier->getId());
        $line = $this->service->addLine($order->getId(), $saleElements->getId(), null, 'en_US');

        self::assertSame(18.0, $this->service->updateLine($line->getId(), 13.0, null)->getQuantity(), '13 on packs of 6 becomes 18');
        self::assertSame(12.0, $this->service->updateLine($line->getId(), 2.0, null)->getQuantity(), 'under the minimum of 10: 10, then 12');
        self::assertSame(12.0, (float) $this->freshLine($line)->getQuantity());
    }

    public function testTheQuantityIsRaisedToTheMinimumBeforeThePack(): void
    {
        self::assertSame(12.0, SupplierOrderService::orderedQuantity(2.0, 10.0, 6.0));
        self::assertSame(6.0, SupplierOrderService::orderedQuantity(6.0, null, 6.0));
        self::assertSame(0.75, SupplierOrderService::orderedQuantity(0.6, null, 0.25), 'a pack of a quarter, sold by weight');
        self::assertSame(2.5, SupplierOrderService::orderedQuantity(2.5, 1.0, null));
    }

    public function testAnArticleTheSupplierIsNotLinkedToIsAddedWithoutReferenceNorPrice(): void
    {
        [$saleElements] = $this->saleElements($this->factory);
        $order = $this->service->createDraft($this->supplier()->getId());

        $line = $this->service->addLine($order->getId(), $saleElements->getId(), null, 'en_US');

        self::assertSame(1.0, $line->getQuantity());
        self::assertNull($line->getSupplierRef());
        self::assertNull($line->getUnitPrice());
    }

    public function testThePriceOfALinkInAnotherCurrencyThanTheOrderIsNotCopied(): void
    {
        [$saleElements] = $this->saleElements($this->factory);
        $supplier = $this->supplier();
        $this->link($supplier, $saleElements, ['price' => '4.5']);
        $order = $this->service->createDraft($supplier->getId());
        $other = $this->factory->currency(['code' => 'GBP', 'rate' => 0.9]);
        $supplier->setCurrencyId($other->getId())->save($this->getPropelConnection());

        self::assertNull($this->service->addLine($order->getId(), $saleElements->getId(), 1.0, 'en_US')->getUnitPrice());
    }

    public function testSendingDatesEachLineFromItsLeadTimeAndTheOrderExpectsTheLatest(): void
    {
        [$fast, $slow] = $this->saleElements($this->factory, 2);
        $supplier = $this->supplier(['leadTimeDays' => 10]);
        $this->link($supplier, $fast, ['leadTimeDays' => 3]);
        $this->closure($supplier, '2026-12-05', '2026-12-08');
        $order = $this->service->createDraft($supplier->getId());
        $fastLine = $this->service->addLine($order->getId(), $fast->getId(), 1.0, 'en_US');
        $slowLine = $this->service->addLine($order->getId(), $slow->getId(), 1.0, 'en_US');
        $changes = $this->recordStateChanges();

        $sent = $this->service->markSent($order->getId(), new \DateTimeImmutable('2026-12-01 15:30:00'));

        self::assertSame(SupplierOrderState::Sent->value, $sent->getState());
        self::assertSame('2026-12-04', $this->freshLine($fastLine)->getExpectedOn()?->format('Y-m-d'), 'its own lead time of 3 days');
        // 10 days from the 1st, the 4 days of closure skipped.
        self::assertSame('2026-12-15', $this->freshLine($slowLine)->getExpectedOn()?->format('Y-m-d'), 'the lead time of the supplier');
        self::assertSame('2026-12-15', $this->freshOrder($order)->getExpectedOn()?->format('Y-m-d'));
        self::assertSame([['draft', 'sent']], $changes());
    }

    public function testSendingDatesALineWithNoLeadTimeAnywhereFromTheDefaultOfTheShop(): void
    {
        [$saleElements] = $this->saleElements($this->factory);
        $supplier = $this->supplier();
        $this->link($supplier, $saleElements);
        $this->closure($supplier, '2026-12-05', '2026-12-08');
        ConfigQuery::write(ReplenishmentSettings::DEFAULT_LEAD_TIME_DAYS, '7');
        $order = $this->service->createDraft($supplier->getId());
        $line = $this->service->addLine($order->getId(), $saleElements->getId(), 1.0, 'en_US');

        $this->service->markSent($order->getId(), new \DateTimeImmutable('2026-12-01 15:30:00'));

        // 7 days from the 1st, the 4 days of closure skipped.
        self::assertSame('2026-12-12', $this->freshLine($line)->getExpectedOn()?->format('Y-m-d'));
        self::assertSame('2026-12-12', $this->freshOrder($order)->getExpectedOn()?->format('Y-m-d'));
    }

    public function testSendingWithADefaultLeadTimeOfZeroDatesALineWithNoLeadTimeTheDayItIsSent(): void
    {
        [$saleElements] = $this->saleElements($this->factory);
        $supplier = $this->supplier();
        $this->link($supplier, $saleElements);
        ConfigQuery::write(ReplenishmentSettings::DEFAULT_LEAD_TIME_DAYS, '0');
        $order = $this->service->createDraft($supplier->getId());
        $line = $this->service->addLine($order->getId(), $saleElements->getId(), 1.0, 'en_US');

        $this->service->markSent($order->getId(), new \DateTimeImmutable('2026-12-01 15:30:00'));

        self::assertSame('2026-12-01', $this->freshLine($line)->getExpectedOn()?->format('Y-m-d'), 'as before');
    }

    public function testAnEmptyOrderIsNotSent(): void
    {
        $order = $this->service->createDraft($this->supplier()->getId());

        $this->expectExceptionObject(SupplierOrderRefusedException::emptyOrder($order->getId()));

        $this->service->markSent($order->getId(), new \DateTimeImmutable());
    }

    public function testAChangeAfterSendingOffersToSendAgainAndSendingAgainClearsIt(): void
    {
        [$first, $second] = $this->saleElements($this->factory, 2);
        $order = $this->service->createDraft($this->supplier()->getId());
        $line = $this->service->addLine($order->getId(), $first->getId(), 2.0, 'en_US');

        self::assertSame(0, $this->freshOrder($order)->getResendNeeded(), 'a draft is not sent');

        $this->service->markSent($order->getId(), new \DateTimeImmutable('2026-12-01'));
        self::assertSame(0, $this->freshOrder($order)->getResendNeeded());

        $this->service->updateLine($line->getId(), 3.0, '2.5');
        self::assertSame(1, $this->freshOrder($order)->getResendNeeded());

        $sentEvents = [];
        $listener = static function (SupplierOrderSentEvent $event) use (&$sentEvents): void {
            $sentEvents[] = $event->isEmailed();
        };
        $dispatcher = $this->getService(EventDispatcherInterface::class);
        $dispatcher->addListener(SupplierOrderSentEvent::class, $listener);

        try {
            $this->service->addLine($order->getId(), $second->getId(), 1.0, 'en_US');
            $resent = $this->service->markSent($order->getId(), new \DateTimeImmutable('2026-12-03'));
        } finally {
            $dispatcher->removeListener(SupplierOrderSentEvent::class, $listener);
        }

        self::assertSame(0, $resent->getResendNeeded());
        self::assertSame(SupplierOrderState::Sent->value, $resent->getState());
        self::assertSame('2026-12-01', $resent->getSentAt()?->format('Y-m-d'), 'the first sending date stays');
        self::assertSame([false], $sentEvents);
    }

    public function testEachTransitionIsAllowedOrRefusedByTheService(): void
    {
        [$saleElements] = $this->saleElements($this->factory);
        $supplier = $this->supplier();

        $draft = $this->service->createDraft($supplier->getId());
        self::assertSame(SupplierOrderState::Cancelled->value, $this->service->cancel($draft->getId())->getState(), 'a draft is cancelled');

        $sent = $this->sentOrder($supplier->getId(), $saleElements->getId());
        self::assertSame(SupplierOrderState::Cancelled->value, $this->service->cancel($sent->getId())->getState(), 'a sent order is cancelled');

        $cancelled = $this->freshOrder($sent);

        try {
            $this->service->close($cancelled->getId());
            self::fail('A cancelled order is never closed.');
        } catch (SupplierOrderRefusedException $refused) {
            self::assertSame(SupplierOrderRefusedException::TRANSITION_REFUSED, $refused->getReason());
        }

        try {
            $this->service->addLine($cancelled->getId(), $saleElements->getId(), 1.0, 'en_US');
            self::fail('A cancelled order takes no line.');
        } catch (SupplierOrderRefusedException $refused) {
            self::assertSame(SupplierOrderRefusedException::NOT_EDITABLE, $refused->getReason());
        }

        $draft = $this->service->createDraft($supplier->getId());

        try {
            $this->service->close($draft->getId());
            self::fail('A draft is never closed.');
        } catch (SupplierOrderRefusedException $refused) {
            self::assertSame(SupplierOrderRefusedException::TRANSITION_REFUSED, $refused->getReason());
        }
    }

    public function testTheAcknowledgementReplacesWhatWasOrderedAndExpected(): void
    {
        [$saleElements] = $this->saleElements($this->factory);
        $supplier = $this->supplier(['leadTimeDays' => 5]);
        $order = $this->sentOrder($supplier->getId(), $saleElements->getId(), 6.0, '2026-12-01');
        $line = SupplierOrderLineQuery::create()->findOneBySupplierOrderId($order->getId());

        self::assertSame(6.0, $this->expected->forSaleElement($saleElements->getId())->total);

        $this->service->confirm($order->getId(), new SupplierAcknowledgement(
            new \DateTimeImmutable('2026-12-02'),
            ' AR-778 ',
            [$line->getId() => ['quantity' => 4.0, 'date' => new \DateTimeImmutable('2026-12-20')]],
        ));

        $confirmed = $this->freshLine($line);
        self::assertSame(4.0, $confirmed->getConfirmedQuantity());
        self::assertSame(6.0, $confirmed->getQuantity(), 'what was ordered stays, the gap shows');
        self::assertSame('2026-12-20', $confirmed->getConfirmedOn()?->format('Y-m-d'));
        self::assertSame('2026-12-06', $confirmed->getExpectedOn()?->format('Y-m-d'));
        self::assertSame('AR-778', $this->freshOrder($order)->getAcknowledgementRef());
        self::assertSame('2026-12-02', $this->freshOrder($order)->getAcknowledgedOn()?->format('Y-m-d'));

        $expected = $this->expected->forSaleElement($saleElements->getId());
        self::assertSame(4.0, $expected->total);
        self::assertSame('2026-12-20', $expected->nearestSentDate?->format('Y-m-d'));
    }

    public function testAddingMoreOfAConfirmedLineDropsWhatTheSupplierConfirmed(): void
    {
        [$saleElements] = $this->saleElements($this->factory);
        $order = $this->sentOrder($this->supplier(['leadTimeDays' => 5])->getId(), $saleElements->getId(), 6.0, '2026-12-01');
        $line = SupplierOrderLineQuery::create()->findOneBySupplierOrderId($order->getId());
        $this->service->confirm($order->getId(), new SupplierAcknowledgement(
            new \DateTimeImmutable('2026-12-02'),
            'AR-779',
            [$line->getId() => ['quantity' => 4.0, 'date' => new \DateTimeImmutable('2026-12-20')]],
        ));

        $this->service->addLine($order->getId(), $saleElements->getId(), 5.0, 'en_US');

        $raised = $this->freshLine($line);
        self::assertSame(11.0, $raised->getQuantity());
        self::assertNull($raised->getConfirmedQuantity());
        self::assertNull($raised->getConfirmedOn());
        self::assertSame(11.0, $this->expected->forSaleElement($saleElements->getId())->total);
    }

    public function testAnOrderWithoutConfirmationExpectsWhatWasOrderedAtTheComputedDate(): void
    {
        [$saleElements] = $this->saleElements($this->factory);
        $order = $this->sentOrder($this->supplier(['leadTimeDays' => 5])->getId(), $saleElements->getId(), 6.0, '2026-12-01');
        $line = SupplierOrderLineQuery::create()->findOneBySupplierOrderId($order->getId());

        self::assertNull($line->getConfirmedQuantity());
        self::assertNull($line->getConfirmedOn());
        $expected = $this->expected->forSaleElement($saleElements->getId());
        self::assertSame(6.0, $expected->total);
        self::assertSame(0.0, $expected->inDraft);
        self::assertSame('2026-12-06', $expected->nearestSentDate?->format('Y-m-d'));
    }

    public function testWhatIsExpectedInEachState(): void
    {
        [$saleElements] = $this->saleElements($this->factory);
        $supplier = $this->supplier(['leadTimeDays' => 5]);

        $draft = $this->service->createDraft($supplier->getId());
        $this->service->addLine($draft->getId(), $saleElements->getId(), 2.0, 'en_US');
        $sent = $this->sentOrder($supplier->getId(), $saleElements->getId(), 3.0, '2026-12-01');
        $cancelled = $this->sentOrder($supplier->getId(), $saleElements->getId(), 100.0, '2026-12-01');
        $this->service->cancel($cancelled->getId());

        $expected = $this->expected->forSaleElement($saleElements->getId());
        self::assertSame(5.0, $expected->total, 'the draft and the sent order, never the cancelled one');
        self::assertSame(2.0, $expected->inDraft, 'the draft is flagged');
        self::assertSame('2026-12-06', $expected->nearestSentDate?->format('Y-m-d'), 'the date comes from the sent order only');

        [$other] = $this->saleElements($this->factory);
        self::assertSame(0.0, $this->expected->forSaleElements([$other->getId()])[$other->getId()]->total, 'nothing ordered, nothing expected');
        self::assertNotNull($sent->getId());
    }

    public function testTheRestockDateIsTheNearestOfTheSentOrdersThenComesBackToTheEnteredOne(): void
    {
        [$saleElements] = $this->saleElements($this->factory);
        $this->preorderable($saleElements, '2027-03-01');
        $supplier = $this->supplier();
        $this->link($supplier, $saleElements, ['leadTimeDays' => 20]);
        self::assertSame('2027-03-01', $this->restockDateOf($saleElements));

        $draft = $this->service->createDraft($supplier->getId());
        $this->service->addLine($draft->getId(), $saleElements->getId(), 1.0, 'en_US');
        self::assertSame('2027-03-01', $this->restockDateOf($saleElements), 'a draft sets no date');

        $later = $this->sentOrder($supplier->getId(), $saleElements->getId(), 1.0, '2026-12-10');
        self::assertSame('2026-12-30', $this->restockDateOf($saleElements), 'the date of the sent order');

        $nearest = $this->sentOrder($supplier->getId(), $saleElements->getId(), 1.0, '2026-12-01');
        self::assertSame('2026-12-21', $this->restockDateOf($saleElements), 'the nearest of two sent orders');

        $this->service->cancel($nearest->getId());
        self::assertSame('2026-12-30', $this->restockDateOf($saleElements), 'cancelling the nearest falls back on the other');

        $this->service->cancel($later->getId());
        self::assertSame('2027-03-01', $this->restockDateOf($saleElements), 'back to the date the merchant entered');
        self::assertSame('2027-03-01', $this->enteredRestockDateOf($saleElements), 'which was never overwritten');
    }

    public function testAConfirmedDateMovesTheRestockDate(): void
    {
        [$saleElements] = $this->saleElements($this->factory);
        $this->preorderable($saleElements, null);
        $order = $this->sentOrder($this->supplier(['leadTimeDays' => 5])->getId(), $saleElements->getId(), 6.0, '2026-12-01');
        $line = SupplierOrderLineQuery::create()->findOneBySupplierOrderId($order->getId());
        self::assertSame('2026-12-06', $this->restockDateOf($saleElements));

        $this->service->confirm($order->getId(), new SupplierAcknowledgement(null, null, [$line->getId() => ['quantity' => 4.0, 'date' => new \DateTimeImmutable('2026-12-24')]]));

        self::assertSame('2026-12-24', $this->restockDateOf($saleElements));
    }

    public function testAnOrderThatDoesNotUpdateTheRestockDateAndASaleElementThatRefusesToSellBelowZeroAreLeftAlone(): void
    {
        [$preorderable, $refusing] = $this->saleElements($this->factory, 2);
        $this->preorderable($preorderable, '2027-03-01');
        $refusing->setRestockDate('2027-04-01')->save($this->getPropelConnection());
        $supplier = $this->supplier(['leadTimeDays' => 5]);

        $order = $this->service->createDraft($supplier->getId());
        $this->service->addLine($order->getId(), $preorderable->getId(), 1.0, 'en_US');
        $this->service->addLine($order->getId(), $refusing->getId(), 1.0, 'en_US');
        $this->service->setUpdatesRestockDate($order->getId(), false);
        $this->service->markSent($order->getId(), new \DateTimeImmutable('2026-12-01'));

        self::assertSame('2027-03-01', $this->restockDateOf($preorderable), 'the box of the order was unticked');
        self::assertSame('2027-04-01', $this->restockDateOf($refusing));

        $this->service->setUpdatesRestockDate($order->getId(), true);

        self::assertSame('2026-12-06', $this->restockDateOf($preorderable));
        self::assertSame('2027-04-01', $this->restockDateOf($refusing), 'a sale element that is never sold below zero shows no computed date');
    }

    public function testTheMerchantEntersADateWhileAnOrderIsExpected(): void
    {
        [$saleElements] = $this->saleElements($this->factory);
        $this->preorderable($saleElements, '2027-03-01');
        $order = $this->sentOrder($this->supplier(['leadTimeDays' => 5])->getId(), $saleElements->getId(), 1.0, '2026-12-01');
        self::assertSame('2026-12-06', $this->restockDateOf($saleElements));

        // The back office posts the date it shows with each save of the stock settings: the same date is not an entry.
        $this->freshSaleElements($saleElements)->setRestockDate('2026-12-06')->setPreorderLimit(50.0)->save($this->getPropelConnection());
        self::assertSame('2027-03-01', $this->enteredRestockDateOf($saleElements));

        $this->freshSaleElements($saleElements)->setRestockDate('2027-05-01')->save($this->getPropelConnection());
        self::assertSame('2027-05-01', $this->enteredRestockDateOf($saleElements), 'a new date is an entry');

        $this->service->cancel($order->getId());
        self::assertSame('2027-05-01', $this->restockDateOf($saleElements));
    }

    public function testTheLineOfADeletedArticleKeepsItsReferenceAndTitle(): void
    {
        [$kept, $deleted] = $this->saleElements($this->factory, 2);
        $order = $this->service->createDraft($this->supplier()->getId());
        $this->service->addLine($order->getId(), $kept->getId(), 1.0, 'en_US');
        $line = $this->service->addLine($order->getId(), $deleted->getId(), 1.0, 'en_US');
        $title = $line->getTitle();

        $deleted->delete($this->getPropelConnection());

        $orphan = $this->freshLine($line);
        self::assertNull($orphan->getProductSaleElementsId());
        self::assertSame($deleted->getRef(), $orphan->getProductSaleElementsRef());
        self::assertSame($title, $orphan->getTitle());
    }

    public function testALineIsFoundByTheEanCodeOfItsArticle(): void
    {
        $product = $this->factory->product($this->factory->category(), $this->factory->taxRule(), Currency::getDefaultCurrency());
        $withCode = $this->factory->productSaleElement($product, ['eanCode' => '4006381333931']);
        $order = $this->service->createDraft($this->supplier()->getId());
        $this->service->addLine($order->getId(), $product->getDefaultSaleElements()->getId(), 1.0, 'en_US');
        $line = $this->service->addLine($order->getId(), $withCode->getId(), 1.0, 'en_US');

        self::assertSame($line->getId(), $this->service->findOrderLineByEan($order->getId(), ' 4006381333931 ')?->getId());
        self::assertNull($this->service->findOrderLineByEan($order->getId(), '0000000000000'));
        self::assertNull($this->service->findOrderLineByEan($order->getId(), ''));
    }

    public function testALineReceivedCannotBeRemoved(): void
    {
        [$saleElements] = $this->saleElements($this->factory);
        $order = $this->sentOrder($this->supplier()->getId(), $saleElements->getId(), 4.0, '2026-12-01');
        $line = SupplierOrderLineQuery::create()->findOneBySupplierOrderId($order->getId());
        $line->setReceivedQuantity(1.0)->save($this->getPropelConnection());

        $this->expectExceptionObject(SupplierOrderRefusedException::lineReceived($line->getId()));

        $this->service->removeLine($line->getId());
    }

    public function testTheConfirmedDatesMoveTheDateTheOrderIsExpected(): void
    {
        [$first, $second] = $this->saleElements($this->factory, 2);
        $supplier = $this->supplier(['leadTimeDays' => 5]);
        $order = $this->service->createDraft($supplier->getId());
        $firstLine = $this->service->addLine($order->getId(), $first->getId(), 1.0, 'en_US');
        $this->service->addLine($order->getId(), $second->getId(), 1.0, 'en_US');
        $this->service->markSent($order->getId(), new \DateTimeImmutable('2026-12-01'));
        self::assertSame('2026-12-06', $this->freshOrder($order)->getExpectedOn()?->format('Y-m-d'));

        $this->service->confirm($order->getId(), new SupplierAcknowledgement(null, null, [$firstLine->getId() => ['date' => new \DateTimeImmutable('2026-12-20')]]));
        self::assertSame('2026-12-20', $this->freshOrder($order)->getExpectedOn()?->format('Y-m-d'), 'the latest confirmed date');

        $this->service->confirm($order->getId(), new SupplierAcknowledgement(null, null, [$firstLine->getId() => ['date' => new \DateTimeImmutable('2026-12-03')]]));
        self::assertSame('2026-12-06', $this->freshOrder($order)->getExpectedOn()?->format('Y-m-d'), 'earlier than computed: the other line is the latest');
    }

    public function testWhatTheSupplierReadsIsTheOrderSentAndDated(): void
    {
        [$first, $second] = $this->saleElements($this->factory, 2);
        $supplier = $this->supplier(['leadTimeDays' => 5]);
        $order = $this->service->createDraft($supplier->getId());
        $this->service->addLine($order->getId(), $first->getId(), 1.0, 'en_US');
        $context = $this->getService(SupplierOrderDocumentContext::class);
        $read = [];

        $this->service->markSent($order->getId(), new \DateTimeImmutable('2026-12-01'), true, null, static function (SupplierOrder $held) use ($context, &$read): void {
            $read[] = $context->build($held, 'en_US');
        });

        self::assertSame('sent', $read[0]['supplier_order']['state']);
        self::assertSame('2026-12-01', $read[0]['supplier_order']['sent_at']);
        self::assertSame('2026-12-06', $read[0]['supplier_order']['expected_on']);
        self::assertSame(['2026-12-06'], array_column($read[0]['lines'], 'expected_on'));

        // A line added after sending is dated before the order is sent again.
        $this->service->addLine($order->getId(), $second->getId(), 1.0, 'en_US');
        $this->service->markSent($order->getId(), new \DateTimeImmutable('2026-12-03'), true, null, static function (SupplierOrder $held) use ($context, &$read): void {
            $read[] = $context->build($held, 'en_US');
        });

        self::assertSame('2026-12-01', $read[1]['supplier_order']['sent_at'], 'sent first on the 1st');
        self::assertSame(['2026-12-06', '2026-12-08'], array_column($read[1]['lines'], 'expected_on'));
    }

    public function testASentOrderThatDidNotChangeIsNotEmailedTwice(): void
    {
        [$saleElements] = $this->saleElements($this->factory);
        $order = $this->service->createDraft($this->supplier()->getId());
        $line = $this->service->addLine($order->getId(), $saleElements->getId(), 1.0, 'en_US');
        $deliveries = 0;
        $deliver = static function () use (&$deliveries): void {
            ++$deliveries;
        };

        $this->service->markSent($order->getId(), new \DateTimeImmutable('2026-12-01'), true, null, $deliver);

        try {
            $this->service->markSent($order->getId(), new \DateTimeImmutable('2026-12-01'), true, null, $deliver);
            self::fail('A second click sends nothing.');
        } catch (SupplierOrderRefusedException $refused) {
            self::assertSame(SupplierOrderRefusedException::ALREADY_SENT, $refused->getReason());
        }

        self::assertSame(1, $deliveries);

        $this->service->updateLine($line->getId(), 2.0, null);
        $this->service->markSent($order->getId(), new \DateTimeImmutable('2026-12-02'), true, null, $deliver);
        self::assertSame(2, $deliveries, 'changed since: it is sent again');
    }

    public function testAWriteHeldOnTheOrderReadsWhatAnotherRequestChanged(): void
    {
        [$saleElements] = $this->saleElements($this->factory);
        // The tests read without the memory of Propel; a request has it, as here.
        Propel::enableInstancePooling();

        try {
            $order = $this->sentOrder($this->supplier()->getId(), $saleElements->getId(), 4.0, '2026-12-01');
            $line = SupplierOrderLineQuery::create()->findOneBySupplierOrderId($order->getId());
            self::assertNotNull($line);

            // Another request received a unit, behind the objects this one already has in memory.
            $this->getPropelConnection()->exec('UPDATE `supplier_order_line` SET `received_quantity` = 1 WHERE `id` = '.(int) $line->getId());

            try {
                $this->service->removeLine($line->getId());
                self::fail('The line was received meanwhile.');
            } catch (SupplierOrderRefusedException $refused) {
                self::assertSame(SupplierOrderRefusedException::LINE_RECEIVED, $refused->getReason());
            }

            $this->getPropelConnection()->exec("UPDATE `supplier_order` SET `state` = 'cancelled' WHERE `id` = ".(int) $order->getId());

            try {
                $this->service->updateLine($line->getId(), 5.0, null);
                self::fail('The order was cancelled meanwhile.');
            } catch (SupplierOrderRefusedException $refused) {
                self::assertSame(SupplierOrderRefusedException::NOT_EDITABLE, $refused->getReason());
            }
        } finally {
            SupplierOrderTableMap::clearInstancePool();
            SupplierOrderLineTableMap::clearInstancePool();
            Propel::disableInstancePooling();
        }
    }

    public function testAMovedExpectedDateMovesTheLinesTheSupplierDidNotDateAndTheirRestockDate(): void
    {
        [$confirmed, $awaited] = $this->saleElements($this->factory, 2);
        $this->preorderable($confirmed, null);
        $this->preorderable($awaited, null);
        $order = $this->service->createDraft($this->supplier(['leadTimeDays' => 5])->getId());
        $confirmedLine = $this->service->addLine($order->getId(), $confirmed->getId(), 1.0, 'en_US');
        $awaitedLine = $this->service->addLine($order->getId(), $awaited->getId(), 1.0, 'en_US');
        $this->service->markSent($order->getId(), new \DateTimeImmutable('2027-01-04'));
        $this->service->setUpdatesRestockDate($order->getId(), true);
        $this->service->confirm($order->getId(), new SupplierAcknowledgement(null, null, [$confirmedLine->getId() => ['date' => new \DateTimeImmutable('2027-01-15')]]));

        $this->service->setExpectedOn($order->getId(), new \DateTimeImmutable('2027-02-20'));

        self::assertSame('2027-02-20', $this->freshLine($awaitedLine)->getExpectedOn()?->format('Y-m-d'));
        self::assertSame('2027-02-20', $this->restockDateOf($awaited));
        self::assertSame('2027-01-15', $this->restockDateOf($confirmed), 'the supplier gave this date');

        // An acknowledgement that dates nothing keeps the date entered.
        $this->service->confirm($order->getId(), new SupplierAcknowledgement(new \DateTimeImmutable('2027-01-06'), 'AR-1'));
        self::assertSame('2027-02-20', $this->freshOrder($order)->getExpectedOn()?->format('Y-m-d'));
    }

    public function testAnOrderSentByEmailDatesTheRestockOfItsArticles(): void
    {
        [$saleElements] = $this->saleElements($this->factory);
        $this->preorderable($saleElements, null);
        $order = $this->service->createDraft($this->supplier(['leadTimeDays' => 5])->getId());
        $this->service->addLine($order->getId(), $saleElements->getId(), 1.0, 'en_US');
        $this->service->setUpdatesRestockDate($order->getId(), true);

        $this->service->markSent($order->getId(), new \DateTimeImmutable('2027-01-04'), true, 'Hello', static function (): void {
        });

        self::assertSame('2027-01-09', $this->restockDateOf($saleElements));
    }

    public function testTheSameExpectedDateSavedAgainLeavesEachLineItsOwnDate(): void
    {
        [$fast, $slow] = $this->saleElements($this->factory, 2);
        $supplier = $this->supplier(['leadTimeDays' => 10]);
        $this->link($supplier, $fast, ['leadTimeDays' => 3]);
        $order = $this->service->createDraft($supplier->getId());
        $fastLine = $this->service->addLine($order->getId(), $fast->getId(), 1.0, 'en_US');
        $this->service->addLine($order->getId(), $slow->getId(), 1.0, 'en_US');
        $this->service->markSent($order->getId(), new \DateTimeImmutable('2027-01-04'));

        // The back office posts the date with the restock checkbox, changed or not.
        $this->service->setExpectedOn($order->getId(), new \DateTimeImmutable('2027-01-14'));

        self::assertSame('2027-01-07', $this->freshLine($fastLine)->getExpectedOn()?->format('Y-m-d'));
    }

    public function testTheDateEnteredOnADraftIsKeptWhenItIsSent(): void
    {
        [$saleElements] = $this->saleElements($this->factory);
        $order = $this->service->createDraft($this->supplier(['leadTimeDays' => 5])->getId());
        $line = $this->service->addLine($order->getId(), $saleElements->getId(), 1.0, 'en_US');
        $this->service->setExpectedOn($order->getId(), new \DateTimeImmutable('2027-02-20'));

        $this->service->markSent($order->getId(), new \DateTimeImmutable('2027-01-04'));

        self::assertSame('2027-02-20', $this->freshOrder($order)->getExpectedOn()?->format('Y-m-d'));
        self::assertSame('2027-02-20', $this->freshLine($line)->getExpectedOn()?->format('Y-m-d'));
    }

    public function testThePriceOfALineIsCorrectedWithoutTouchingItsQuantity(): void
    {
        [$saleElements] = $this->saleElements($this->factory);
        $supplier = $this->supplier();
        $link = $this->link($supplier, $saleElements, ['price' => '4.5']);
        $order = $this->sentOrder($supplier->getId(), $saleElements->getId(), 10.0);
        $line = SupplierOrderLineQuery::create()->findOneBySupplierOrderId($order->getId());

        $link->setPackQuantity(12.0)->save($this->getPropelConnection());
        self::assertSame(10.0, $this->service->updateLine($line->getId(), 10.0, '4.20')->getQuantity(), 'the pack changed since: what was ordered stays');

        $this->freshLine($line)->setReceivedQuantity(12.0)->save($this->getPropelConnection());
        self::assertSame('4.100000', $this->service->updateLine($line->getId(), 10.0, '4.10')->getUnitPrice(), 'two more than ordered were received');
    }

    public function testAPackIsNotOrderedFromASupplier(): void
    {
        [$pack, $article] = [$this->saleElements($this->factory)[0], $this->saleElements($this->factory)[0]];
        $pack->getProduct()->setIsBundle(1)->save($this->getPropelConnection());
        $supplier = $this->supplier();
        $order = $this->service->createDraft($supplier->getId());

        foreach ([
            fn () => $this->service->addLine($order->getId(), $pack->getId(), 5.0, 'en_US'),
            fn () => $this->service->createDrafts([$supplier->getId() => [$article->getId() => 1.0, $pack->getId() => 5.0]], 'en_US'),
        ] as $ordering) {
            try {
                $ordering();
                self::fail('The stock of a pack is the one of its components.');
            } catch (SupplierOrderRefusedException $refused) {
                self::assertSame('bundle_not_ordered', $refused->getReason());
            }
        }

        self::assertSame(0, SupplierOrderLineQuery::create()->filterByProductSaleElementsId([$pack->getId(), $article->getId()])->count());
    }

    public function testARefusedQuantityOfALotOfDraftsNamesItsArticle(): void
    {
        [$sound, $refusedOne] = $this->saleElements($this->factory, 2);

        try {
            $this->service->createDrafts([$this->supplier()->getId() => [$sound->getId() => 3.0, $refusedOne->getId() => 7.5]], 'en_US');
            self::fail('Half a piece is not ordered.');
        } catch (SupplierOrderRefusedException $refused) {
            self::assertStringStartsWith($refusedOne->getRef().': ', $refused->getMessage());
        }
    }

    private function sentOrder(int $supplierId, int $productSaleElementsId, float $quantity = 1.0, string $sentOn = '2026-12-01'): SupplierOrder
    {
        $order = $this->service->createDraft($supplierId);
        $this->service->addLine($order->getId(), $productSaleElementsId, $quantity, 'en_US');

        return $this->service->markSent($order->getId(), new \DateTimeImmutable($sentOn));
    }

    /**
     * @return \Closure(): list<array{0: string, 1: string}> the changes of state seen so far, listening stopped
     */
    private function recordStateChanges(): \Closure
    {
        $changes = [];
        $listener = static function (SupplierOrderStateChangedEvent $event) use (&$changes): void {
            $changes[] = [$event->getFrom()->value, $event->getTo()->value];
        };
        $dispatcher = $this->getService(EventDispatcherInterface::class);
        $dispatcher->addListener(SupplierOrderStateChangedEvent::class, $listener);

        return static function () use ($dispatcher, $listener, &$changes): array {
            $dispatcher->removeListener(SupplierOrderStateChangedEvent::class, $listener);

            return $changes;
        };
    }

    public function testHalfAPieceIsNeitherOrderedNorConfirmed(): void
    {
        [$saleElements, $byMeasure] = $this->saleElements($this->factory, 2);
        $byMeasure->setQuantityDecimals(1)->save($this->getPropelConnection());
        $supplier = $this->supplier();
        $order = $this->service->createDraft($supplier->getId());
        $line = $this->service->addLine($order->getId(), $saleElements->getId(), 4.0, 'en_US');
        $measured = $this->service->addLine($order->getId(), $byMeasure->getId(), 2.5, 'en_US');
        self::assertSame(2.5, $measured->getQuantity(), 'sold by measure');

        $this->assertDecimalsRefused(fn () => $this->service->addLine($order->getId(), $saleElements->getId(), 2.5, 'en_US'), 'a line added');
        $this->assertDecimalsRefused(fn () => $this->service->updateLine($line->getId(), 2.5, null), 'a line changed');
        $this->assertDecimalsRefused(fn () => $this->service->createDrafts([$supplier->getId() => [$saleElements->getId() => 2.5]], 'en_US'), 'the drafts of the replenishment');

        $this->service->markSent($order->getId(), new \DateTimeImmutable('2026-12-01'));
        $this->assertDecimalsRefused(fn () => $this->service->confirm($order->getId(), new SupplierAcknowledgement(null, null, [$line->getId() => ['quantity' => 2.5]])), 'a line confirmed');

        self::assertSame(4.0, $this->freshLine($line)->getQuantity());
        self::assertNull($this->freshLine($line)->getConfirmedQuantity());
    }

    public function testAnOlderLineOfTwoAndAHalfKeepsItsQuantityWhenItsPriceChanges(): void
    {
        [$saleElements] = $this->saleElements($this->factory);
        $order = $this->service->createDraft($this->supplier()->getId());
        $line = $this->service->addLine($order->getId(), $saleElements->getId(), 3.0, 'en_US');
        $this->freshLine($line)->setQuantity(2.5)->save($this->getPropelConnection());

        $this->service->updateLine($line->getId(), 2.5, '4');
        $this->service->markSent($order->getId(), new \DateTimeImmutable('2026-12-01'));
        $this->service->confirm($order->getId(), new SupplierAcknowledgement(null, null, [$line->getId() => ['quantity' => 2.5]]));

        self::assertSame(2.5, $this->freshLine($line)->getConfirmedQuantity());
    }

    private function assertDecimalsRefused(callable $gesture, string $case): void
    {
        try {
            $gesture();
            self::fail($case.': half a piece was accepted.');
        } catch (SupplierOrderRefusedException $refused) {
            self::assertSame(SupplierOrderRefusedException::TOO_MANY_DECIMALS, $refused->getReason(), $case);
        }
    }
}
