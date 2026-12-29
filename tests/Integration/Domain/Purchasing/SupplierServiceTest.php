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

use Symfony\Component\EventDispatcher\EventDispatcher;
use Thelia\Domain\Pricing\CurrencyConverter;
use Thelia\Domain\Purchasing\Cost\ReferenceCostProvider;
use Thelia\Domain\Purchasing\Enum\SupplierSendingMode;
use Thelia\Domain\Purchasing\Event\SupplierCreatedEvent;
use Thelia\Domain\Purchasing\Event\SupplierDeletedEvent;
use Thelia\Domain\Purchasing\Event\SupplierLinksChangedEvent;
use Thelia\Domain\Purchasing\Event\SupplierUpdatedEvent;
use Thelia\Domain\Purchasing\Exception\InvalidSupplierDataException;
use Thelia\Domain\Purchasing\Exception\SupplierHasOrdersException;
use Thelia\Domain\Purchasing\Supplier\OrderingSupplierResolver;
use Thelia\Domain\Purchasing\Supplier\SupplierContactData;
use Thelia\Domain\Purchasing\Supplier\SupplierData;
use Thelia\Domain\Purchasing\Supplier\SupplierService;
use Thelia\Model\Currency;
use Thelia\Model\Map\ProductSaleElementsSupplierTableMap;
use Thelia\Model\Map\SupplierTableMap;
use Thelia\Model\ProductSaleElementsSupplierQuery;
use Thelia\Model\SupplierClosureQuery;
use Thelia\Model\SupplierContactQuery;
use Thelia\Model\SupplierOrder;
use Thelia\Model\SupplierQuery;
use Thelia\Test\IntegrationTestCase;

final class SupplierServiceTest extends IntegrationTestCase
{
    use PurchasingFixtures;

    private SupplierService $service;

    /** @var list<object> */
    private array $events = [];

    protected function setUp(): void
    {
        parent::setUp();

        $dispatcher = new EventDispatcher();

        foreach ([SupplierCreatedEvent::class, SupplierUpdatedEvent::class, SupplierDeletedEvent::class, SupplierLinksChangedEvent::class] as $eventName) {
            $dispatcher->addListener($eventName, function (object $event): void {
                $this->events[] = $event;
            });
        }

        $this->service = new SupplierService($dispatcher);
    }

    public function testASupplierIsCreatedWithItsNameAloneInTheDefaultCurrency(): void
    {
        $supplier = $this->service->create(new SupplierData(name: '  Textiles Martin '));

        $stored = SupplierQuery::create()->findPk($supplier->getId());
        self::assertNotNull($stored);
        self::assertSame('Textiles Martin', $stored->getName());
        self::assertSame(1, (int) $stored->getActive());
        self::assertSame((int) Currency::getDefaultCurrency()->getId(), (int) $stored->getCurrencyId());
        self::assertNull($stored->getLeadTimeDays());
        self::assertNull($stored->getMinimumOrderAmount());
        self::assertSame(SupplierSendingMode::Manual->value, $stored->getSendingMode());
        self::assertInstanceOf(SupplierCreatedEvent::class, $this->events[0]);
    }

    public function testANameIsRequired(): void
    {
        $this->expectException(InvalidSupplierDataException::class);

        $this->service->create(new SupplierData(name: '   '));
    }

    public function testAnInvalidOrderEmailIsRefused(): void
    {
        try {
            $this->service->create(new SupplierData(name: 'Martin', orderEmail: 'not an address'));
            self::fail('The address should be refused.');
        } catch (InvalidSupplierDataException $exception) {
            self::assertSame('orderEmail', $exception->getField());
        }
    }

    public function testALeadTimeLongerThanTenYearsIsRefused(): void
    {
        self::assertSame(3650, (int) $this->service->create(new SupplierData(name: 'Slow', leadTimeDays: 3650))->getLeadTimeDays());

        try {
            $this->service->create(new SupplierData(name: 'Never', leadTimeDays: 3651));
            self::fail('The lead time should be refused.');
        } catch (InvalidSupplierDataException $exception) {
            self::assertSame('leadTimeDays', $exception->getField());
        }
    }

    public function testEveryFieldIsWrittenAndAmountsAreDecimals(): void
    {
        $supplier = $this->service->create(new SupplierData(
            name: 'Martin',
            orderEmail: 'achats@martin.example',
            city: 'Marseille',
            leadTimeDays: 10,
            minimumOrderAmount: '150,5',
            freeShippingAmount: '300',
            paymentTerms: '30 days',
            note: 'Call before noon',
            sendingMode: SupplierSendingMode::Automatic,
        ));

        $stored = SupplierQuery::create()->findPk($supplier->getId());
        self::assertSame('achats@martin.example', $stored?->getOrderEmail());
        self::assertSame(10, (int) $stored?->getLeadTimeDays());
        self::assertSame('150.500000', $stored?->getMinimumOrderAmount());
        self::assertSame('300.000000', $stored?->getFreeShippingAmount());
        self::assertSame('automatic', $stored?->getSendingMode());
    }

    public function testChangingTheCurrencyKeepsThePricesAsTheyAre(): void
    {
        [$saleElements] = $this->saleElements($this->createFixtureFactory());
        $supplier = $this->service->create(new SupplierData(name: 'Martin'));
        $this->link($supplier, $saleElements, ['price' => '12.000000', 'isMain' => 1]);
        $other = $this->createFixtureFactory()->currency(['code' => 'QQQ', 'symbol' => 'Q', 'rate' => 2.0, 'byDefault' => 0]);

        $this->service->update($supplier->getId(), new SupplierData(name: 'Martin', currencyId: $other->getId()));

        self::assertSame((int) $other->getId(), (int) SupplierQuery::create()->findPk($supplier->getId())?->getCurrencyId());
        self::assertSame('12.000000', ProductSaleElementsSupplierQuery::create()->findOneBySupplierId($supplier->getId())?->getPrice());
    }

    public function testADeactivatedSupplierKeepsItsLinksButIsNoLongerOrderedFrom(): void
    {
        [$saleElements] = $this->saleElements($this->createFixtureFactory());
        $supplier = $this->service->create(new SupplierData(name: 'Martin'));
        $next = $this->service->create(new SupplierData(name: 'Dupont'));
        $this->link($supplier, $saleElements, ['isMain' => 1, 'position' => 0]);
        $nextLink = $this->link($next, $saleElements, ['position' => 1]);

        $this->service->setActive($supplier->getId(), false);

        self::assertSame(2, ProductSaleElementsSupplierQuery::create()->filterByProductSaleElementsId($saleElements->getId())->count());
        self::assertSame($nextLink->getId(), (new OrderingSupplierResolver())->forSaleElement($saleElements->getId())?->getId());
        $changed = array_values(array_filter($this->events, static fn (object $event): bool => $event instanceof SupplierLinksChangedEvent));
        self::assertSame([$saleElements->getId()], $changed[0]->getProductSaleElementsIds());
    }

    public function testDeletingASupplierTakesItsContactsClosuresAndLinks(): void
    {
        [$saleElements] = $this->saleElements($this->createFixtureFactory());
        $supplier = $this->service->create(new SupplierData(name: 'Martin'));
        $this->link($supplier, $saleElements, ['isMain' => 1]);
        $this->service->saveContact($supplier->getId(), null, new SupplierContactData(name: 'Anne'));
        $this->service->addClosure($supplier->getId(), new \DateTimeImmutable('2026-08-01'), new \DateTimeImmutable('2026-08-21'), 'Summer');

        $this->service->delete($supplier->getId());

        self::assertNull(SupplierQuery::create()->findPk($supplier->getId()));
        self::assertSame(0, ProductSaleElementsSupplierQuery::create()->filterBySupplierId($supplier->getId())->count());
        self::assertSame(0, SupplierContactQuery::create()->filterBySupplierId($supplier->getId())->count());
        self::assertSame(0, SupplierClosureQuery::create()->filterBySupplierId($supplier->getId())->count());
        self::assertContainsOnlyInstancesOf(SupplierDeletedEvent::class, array_filter($this->events, static fn (object $event): bool => $event instanceof SupplierDeletedEvent));
    }

    public function testASupplierThatWasOrderedFromIsNotDeleted(): void
    {
        $supplier = $this->service->create(new SupplierData(name: 'Martin'));
        $order = new SupplierOrder();
        $order
            ->setRef('PO-DELETE-GUARD')
            ->setSupplierId($supplier->getId())
            ->setCurrencyId(Currency::getDefaultCurrency()->getId())
            ->setState('cancelled')
            ->save($this->getPropelConnection());

        try {
            $this->service->delete($supplier->getId());
            self::fail('A supplier with orders is deactivated, not deleted.');
        } catch (SupplierHasOrdersException $refused) {
            self::assertStringContainsString((string) $supplier->getId(), $refused->getMessage());
        }

        self::assertNotNull(SupplierQuery::create()->findPk($supplier->getId()));
        self::assertSame([], array_filter($this->events, static fn (object $event): bool => $event instanceof SupplierDeletedEvent));
    }

    public function testDeletingTheMainSupplierHandsTheCombinationOverToTheNextLink(): void
    {
        [$saleElements, $alone] = $this->saleElements($this->createFixtureFactory(), 2);
        $main = $this->service->create(new SupplierData(name: 'Main'));
        $third = $this->link($this->service->create(new SupplierData(name: 'Third')), $saleElements, ['position' => 2]);
        $second = $this->link($this->service->create(new SupplierData(name: 'Second')), $saleElements, ['position' => 1, 'price' => '5.000000']);
        $this->link($main, $saleElements, ['isMain' => 1, 'position' => 0]);
        $this->link($main, $alone, ['isMain' => 1]);

        $this->service->delete((int) $main->getId());

        ProductSaleElementsSupplierTableMap::clearInstancePool();
        self::assertSame(1, (int) ProductSaleElementsSupplierQuery::create()->findPk($second->getId())?->getIsMain());
        self::assertSame(0, (int) ProductSaleElementsSupplierQuery::create()->findPk($third->getId())?->getIsMain());
        self::assertSame('5.000000', (new ReferenceCostProvider(new CurrencyConverter()))->forSaleElement((int) $saleElements->getId()), 'The reference cost follows the new main supplier.');
        self::assertSame(0, ProductSaleElementsSupplierQuery::create()->filterByProductSaleElementsId($alone->getId())->count());
    }

    public function testDeletingTheOnlySupplierNamesTheCombinationOrderedAtEachSaleThatIsLeftWithNone(): void
    {
        [$atEachSale] = $this->saleElements($this->createFixtureFactory());
        $atEachSale->setOutOfStockPolicy(\Thelia\Domain\Catalog\Stock\OutOfStockPolicy::OrderFromSupplier->value)->save($this->getPropelConnection());
        $supplier = $this->supplier();
        $this->link($supplier, $atEachSale, ['isMain' => 1]);

        self::assertSame([(string) $atEachSale->getRef()], $this->service->delete($supplier->getId()));
    }

    public function testAnAmountTheColumnCannotHoldIsRefused(): void
    {
        $this->service->create(new SupplierData(name: 'Rich', minimumOrderAmount: '9999999999.99'));

        try {
            $this->service->create(new SupplierData(name: 'Too rich', freeShippingAmount: '10000000000'));
            self::fail('The amount should be refused.');
        } catch (InvalidSupplierDataException $refusal) {
            self::assertSame('freeShippingAmount', $refusal->getField());
        }

        self::assertNull(SupplierQuery::create()->findOneByName('Too rich'));
    }

    public function testSafetyDaysAreKeptWhenTheCallerDoesNotSendThem(): void
    {
        $this->assertSafetyDaysAreSupported();
        $id = (int) $this->service->create(new SupplierData(name: 'Martin', safetyDays: 10))->getId();

        $this->service->update($id, new SupplierData(name: 'Martin'));
        self::assertSame(10, $this->storedSafetyDays($id));

        $this->service->update($id, new SupplierData(name: 'Martin', safetyDays: \constant(SupplierData::class.'::SAFETY_DAYS_UNCHANGED')));
        self::assertSame(10, $this->storedSafetyDays($id));
    }

    public function testSafetyDaysSetToNullLeaveTheShopSettingApply(): void
    {
        $this->assertSafetyDaysAreSupported();
        $id = (int) $this->service->create(new SupplierData(name: 'Martin', safetyDays: 10))->getId();

        $this->service->update($id, new SupplierData(name: 'Martin', safetyDays: null));

        self::assertNull($this->storedSafetyDays($id));
    }

    public function testSafetyDaysAtZeroAreAValueOfTheirOwn(): void
    {
        $this->assertSafetyDaysAreSupported();
        $id = (int) $this->service->create(new SupplierData(name: 'Martin', safetyDays: 10))->getId();

        $this->service->update($id, new SupplierData(name: 'Martin', safetyDays: 0));

        self::assertSame(0, $this->storedSafetyDays($id));
    }

    public function testSafetyDaysOutOfRangeAreRefusedAndNothingIsWritten(): void
    {
        $this->assertSafetyDaysAreSupported();
        $id = (int) $this->service->create(new SupplierData(name: 'Martin', safetyDays: 10))->getId();

        foreach ([-1, 3651] as $refused) {
            try {
                $this->service->update($id, new SupplierData(name: 'Renamed', safetyDays: $refused));
                self::fail(\sprintf('%d safety days should be refused.', $refused));
            } catch (InvalidSupplierDataException $refusal) {
                self::assertSame('safetyDays', $refusal->getField());
            }

            try {
                $this->service->create(new SupplierData(name: 'Refused', safetyDays: $refused));
                self::fail(\sprintf('%d safety days should be refused.', $refused));
            } catch (InvalidSupplierDataException $refusal) {
                self::assertSame('safetyDays', $refusal->getField());
            }
        }

        SupplierTableMap::clearInstancePool();
        self::assertSame('Martin', SupplierQuery::create()->findPk($id)?->getName());
        self::assertSame(10, $this->storedSafetyDays($id));
        self::assertNull(SupplierQuery::create()->findOneByName('Refused'));
    }

    private function assertSafetyDaysAreSupported(): void
    {
        self::assertTrue(\defined(SupplierData::class.'::SAFETY_DAYS_UNCHANGED'), 'SupplierData does not carry safety days yet.');
    }

    private function storedSafetyDays(int $supplierId): ?int
    {
        SupplierTableMap::clearInstancePool();

        return SupplierQuery::create()->findPk($supplierId)?->getSafetyDays();
    }

    public function testAClosureCannotEndBeforeItStarts(): void
    {
        $supplier = $this->service->create(new SupplierData(name: 'Martin'));

        $this->expectException(InvalidSupplierDataException::class);

        $this->service->addClosure($supplier->getId(), new \DateTimeImmutable('2026-08-21'), new \DateTimeImmutable('2026-08-01'), null);
    }

    public function testAContactIsSavedThenUpdatedThenRemoved(): void
    {
        $supplier = $this->service->create(new SupplierData(name: 'Martin'));

        $contact = $this->service->saveContact($supplier->getId(), null, new SupplierContactData(name: 'Anne', role: 'Sales', email: 'anne@martin.example'));
        $this->service->saveContact($supplier->getId(), $contact->getId(), new SupplierContactData(name: 'Anne Martin', role: 'Sales'));

        $stored = SupplierContactQuery::create()->findPk($contact->getId());
        self::assertSame('Anne Martin', $stored?->getName());
        self::assertNull($stored?->getEmail());

        $this->service->removeContact($contact->getId());

        self::assertNull(SupplierContactQuery::create()->findPk($contact->getId()));
    }
}
