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

namespace Thelia\Domain\Purchasing\Supplier;

use Propel\Runtime\Propel;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Thelia\Domain\Purchasing\Enum\SupplierSendingMode;
use Thelia\Domain\Purchasing\Event\SupplierCreatedEvent;
use Thelia\Domain\Purchasing\Event\SupplierDeletedEvent;
use Thelia\Domain\Purchasing\Event\SupplierLinksChangedEvent;
use Thelia\Domain\Purchasing\Event\SupplierUpdatedEvent;
use Thelia\Domain\Purchasing\Exception\InvalidSupplierDataException;
use Thelia\Domain\Purchasing\Exception\SupplierHasOrdersException;
use Thelia\Domain\Purchasing\Exception\SupplierNotFoundException;
use Thelia\Domain\Purchasing\Replenishment\ReplenishmentSettings;
use Thelia\Model\CountryQuery;
use Thelia\Model\Currency;
use Thelia\Model\CurrencyQuery;
use Thelia\Model\Map\SupplierTableMap;
use Thelia\Model\ProductSaleElementsSupplierQuery;
use Thelia\Model\Supplier;
use Thelia\Model\SupplierClosure;
use Thelia\Model\SupplierClosureQuery;
use Thelia\Model\SupplierContact;
use Thelia\Model\SupplierContactQuery;
use Thelia\Model\SupplierOrderQuery;
use Thelia\Model\SupplierQuery;

/**
 * The one way to write a supplier, its contacts and its closures: values are checked,
 * then written, then told to the listeners.
 */
final readonly class SupplierService
{
    public function __construct(
        private EventDispatcherInterface $dispatcher,
    ) {
    }

    public function create(SupplierData $data): Supplier
    {
        $supplier = new Supplier();
        $this->fill($supplier, $data);
        $supplier->save();

        $this->dispatcher->dispatch(new SupplierCreatedEvent($supplier));

        return $supplier;
    }

    /**
     * The prices of the links stay as they are when the currency changes: they are
     * read in the new currency from then on.
     */
    public function update(int $id, SupplierData $data): Supplier
    {
        $supplier = $this->find($id);
        $this->fill($supplier, $data);
        $supplier->save();

        $this->dispatcher->dispatch(new SupplierUpdatedEvent($supplier));

        return $supplier;
    }

    /**
     * An inactive supplier keeps its links but is offered nowhere: the sale elements
     * it supplied are ordered from the next linked supplier.
     */
    public function setActive(int $id, bool $active): Supplier
    {
        $supplier = $this->find($id);
        $supplier->setActive($active ? 1 : 0)->save();

        $this->dispatcher->dispatch(new SupplierUpdatedEvent($supplier));
        $this->dispatcher->dispatch(new SupplierLinksChangedEvent($this->linkedSaleElementsIds($id)));

        return $supplier;
    }

    /**
     * Deletes the supplier with its contacts, closures and links. A supplier that was
     * ordered from is refused by the supplier orders, which guard this method.
     *
     * @return list<string> the references of the sale elements ordered from their supplier at each sale that
     *                      no supplier is left for: nothing will be ordered for their sales
     */
    public function delete(int $id): array
    {
        $supplier = $this->find($id);
        $saleElementsIds = $this->linkedSaleElementsIds($id);

        $connection = Propel::getServiceContainer()->getWriteConnection(SupplierTableMap::DATABASE_NAME);
        $connection->beginTransaction();

        try {
            // Its orders keep their supplier: it is deactivated instead.
            if (SupplierOrderQuery::create()->filterBySupplierId($id)->exists($connection)) {
                throw SupplierHasOrdersException::withId($id);
            }

            // The combinations this supplier was the main one of: the next link by position takes over, as when a link is detached.
            $orphans = array_values(array_map(intval(...), ProductSaleElementsSupplierQuery::create()
                ->filterBySupplierId($id)
                ->filterByIsMain(1)
                ->select(['ProductSaleElementsId'])
                ->find($connection)
                ->getData()));

            $supplier->delete($connection);

            foreach ($orphans as $productSaleElementsId) {
                ProductSaleElementsSupplierQuery::create()
                    ->filterByProductSaleElementsId($productSaleElementsId)
                    ->orderByPosition()
                    ->orderById()
                    ->findOne($connection)
                    ?->setIsMain(1)
                    ->save($connection);
            }

            $connection->commit();
        } catch (\Throwable $exception) {
            $connection->rollBack();

            throw $exception;
        }

        $this->dispatcher->dispatch(new SupplierDeletedEvent($id));

        if ([] !== $saleElementsIds) {
            $this->dispatcher->dispatch(new SupplierLinksChangedEvent($saleElementsIds));
        }

        return SupplierLinkService::orderedAtEachSaleWithoutSupplier($saleElementsIds);
    }

    public function addClosure(int $supplierId, \DateTimeImmutable $startsOn, \DateTimeImmutable $endsOn, ?string $label): SupplierClosure
    {
        $supplier = $this->find($supplierId);

        if ($endsOn->format('Y-m-d') < $startsOn->format('Y-m-d')) {
            throw new InvalidSupplierDataException('A closure cannot end before it starts.', 'endsOn');
        }

        $closure = (new SupplierClosure())
            ->setSupplierId($supplierId)
            ->setStartsOn($startsOn->format('Y-m-d'))
            ->setEndsOn($endsOn->format('Y-m-d'))
            ->setLabel(self::text($label, 'label'));
        $closure->save();

        $this->dispatcher->dispatch(new SupplierUpdatedEvent($supplier));

        return $closure;
    }

    public function removeClosure(int $closureId): void
    {
        $closure = SupplierClosureQuery::create()->findPk($closureId)
            ?? throw new InvalidSupplierDataException(\sprintf('Closure %d not found.', $closureId), 'closure');
        $supplier = $this->find((int) $closure->getSupplierId());

        $closure->delete();

        $this->dispatcher->dispatch(new SupplierUpdatedEvent($supplier));
    }

    public function saveContact(int $supplierId, ?int $contactId, SupplierContactData $data): SupplierContact
    {
        $supplier = $this->find($supplierId);

        if (null === $contactId) {
            $contact = (new SupplierContact())->setSupplierId($supplierId);
            $contact->setPosition($data->position ?? SupplierContactQuery::create()->filterBySupplierId($supplierId)->count() + 1);
        } else {
            $contact = SupplierContactQuery::create()->filterBySupplierId($supplierId)->findPk($contactId)
                ?? throw new InvalidSupplierDataException(\sprintf('Contact %d not found.', $contactId), 'contact');

            if (null !== $data->position) {
                $contact->setPosition($data->position);
            }
        }

        $contact
            ->setName(self::name($data->name))
            ->setRole(self::text($data->role, 'role'))
            ->setEmail(self::email($data->email, 'email'))
            ->setPhone(self::text($data->phone, 'phone', 20));
        $contact->save();

        $this->dispatcher->dispatch(new SupplierUpdatedEvent($supplier));

        return $contact;
    }

    public function removeContact(int $id): void
    {
        $contact = SupplierContactQuery::create()->findPk($id)
            ?? throw new InvalidSupplierDataException(\sprintf('Contact %d not found.', $id), 'contact');
        $supplier = $this->find((int) $contact->getSupplierId());

        $contact->delete();

        $this->dispatcher->dispatch(new SupplierUpdatedEvent($supplier));
    }

    private function find(int $id): Supplier
    {
        return SupplierQuery::create()->findPk($id) ?? throw SupplierNotFoundException::withId($id);
    }

    private function fill(Supplier $supplier, SupplierData $data): void
    {
        if (null !== $data->countryId && !CountryQuery::create()->filterById($data->countryId)->exists()) {
            throw new InvalidSupplierDataException('This country does not exist.', 'countryId');
        }

        if (null !== $data->leadTimeDays && $data->leadTimeDays < 0) {
            throw new InvalidSupplierDataException('A lead time cannot be negative.', 'leadTimeDays');
        }

        // The arrivals are counted day by day: the bound of the default lead time of the shop.
        if (null !== $data->leadTimeDays && $data->leadTimeDays > ReplenishmentSettings::MAXIMUM_DAYS) {
            throw new InvalidSupplierDataException(\sprintf('A lead time cannot be longer than %d days.', ReplenishmentSettings::MAXIMUM_DAYS), 'leadTimeDays');
        }

        if (SupplierSendingMode::Automatic === $data->sendingMode && null === self::text($data->orderEmail, 'orderEmail')) {
            throw new InvalidSupplierDataException('Orders can be sent automatically only to a supplier with an order e-mail.', 'sendingMode');
        }

        $supplier
            ->setName(self::name($data->name))
            ->setActive($data->active ? 1 : 0)
            ->setOrderEmail(self::email($data->orderEmail, 'orderEmail'))
            ->setAddress1(self::text($data->address1, 'address1'))
            ->setAddress2(self::text($data->address2, 'address2'))
            ->setZipcode(self::text($data->zipcode, 'zipcode', 20))
            ->setCity(self::text($data->city, 'city'))
            ->setCountryId($data->countryId)
            ->setPhone(self::text($data->phone, 'phone', 20))
            ->setCurrencyId($this->currencyId($data->currencyId, $supplier))
            ->setLeadTimeDays($data->leadTimeDays)
            ->setMinimumOrderAmount(SupplierAmount::normalize($data->minimumOrderAmount, 'minimumOrderAmount'))
            ->setFreeShippingAmount(SupplierAmount::normalize($data->freeShippingAmount, 'freeShippingAmount'))
            ->setPaymentTerms(self::text($data->paymentTerms, 'paymentTerms'))
            ->setNote(self::text($data->note, 'note', null))
            ->setSendingMode($data->sendingMode->value);

        if (null !== $data->sendingTime) {
            $supplier->setSendingTime(self::sendingTime($data->sendingTime));
        }
    }

    /**
     * "17:00" or "17:00:00", as a time of the day.
     */
    private static function sendingTime(string $value): string
    {
        if (1 !== preg_match('/^([01]\d|2[0-3]):([0-5]\d)(?::[0-5]\d)?$/', trim($value), $parts)) {
            throw new InvalidSupplierDataException('A sending time is written as hours and minutes, such as 17:00.', 'sendingTime');
        }

        return $parts[1].':'.$parts[2].':00';
    }

    /**
     * A supplier created without a currency takes the default one of the shop; an
     * existing one keeps its own.
     */
    private function currencyId(?int $currencyId, Supplier $supplier): int
    {
        if (null === $currencyId) {
            return $supplier->isNew() || null === $supplier->getCurrencyId()
                ? (int) Currency::getDefaultCurrency()->getId()
                : (int) $supplier->getCurrencyId();
        }

        if (!CurrencyQuery::create()->filterById($currencyId)->exists()) {
            throw new InvalidSupplierDataException('This currency does not exist.', 'currencyId');
        }

        return $currencyId;
    }

    /**
     * @return list<int>
     */
    private function linkedSaleElementsIds(int $supplierId): array
    {
        return array_values(array_map(
            intval(...),
            ProductSaleElementsSupplierQuery::create()
                ->filterBySupplierId($supplierId)
                ->select(['ProductSaleElementsId'])
                ->find()
                ->getData(),
        ));
    }

    private static function name(string $name): string
    {
        $name = trim($name);

        if ('' === $name) {
            throw new InvalidSupplierDataException('A name is required.', 'name');
        }

        if (mb_strlen($name) > 255) {
            throw new InvalidSupplierDataException('The name is longer than 255 characters.', 'name');
        }

        return $name;
    }

    private static function text(?string $value, string $field, ?int $maximumLength = 255): ?string
    {
        $value = null === $value ? null : trim($value);

        if (null === $value || '' === $value) {
            return null;
        }

        if (null !== $maximumLength && mb_strlen($value) > $maximumLength) {
            throw new InvalidSupplierDataException(\sprintf('The value is longer than %d characters.', $maximumLength), $field);
        }

        return $value;
    }

    private static function email(?string $value, string $field): ?string
    {
        $value = self::text($value, $field);

        if (null !== $value && false === filter_var($value, \FILTER_VALIDATE_EMAIL)) {
            throw new InvalidSupplierDataException('This e-mail address is not valid.', $field);
        }

        return $value;
    }
}
