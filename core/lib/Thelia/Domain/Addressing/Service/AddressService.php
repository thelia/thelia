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

namespace Thelia\Domain\Addressing\Service;

use Propel\Runtime\Exception\PropelException;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request as HttpRequest;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Thelia\Core\Event\Address\AddressCreateOrUpdateEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Core\HttpFoundation\Request;
use Thelia\Core\HttpFoundation\Session\Session;
use Thelia\Core\Security\SecurityContext;
use Thelia\Domain\Addressing\Exception\AddressNotFoundException;
use Thelia\Domain\Customer\Exception\CustomerException;
use Thelia\Model\Address;
use Thelia\Model\AddressQuery;
use Thelia\Model\Customer;
use Thelia\Model\Event\AddressEvent;

readonly class AddressService
{
    public function __construct(
        private EventDispatcherInterface $dispatcher,
        private Session $session,
        private ?AddressAccess $addressAccess = null,
    ) {
    }

    public function mapModelToFormData(Address $address): array
    {
        return [
            'label' => $address->getLabel(),
            'firstname' => $address->getFirstname(),
            'lastname' => $address->getLastname(),
            'company' => $address->getCompany(),
            'siret' => $address->getSiret(),
            'vat_number' => $address->getVatNumber(),
            'address1' => $address->getAddress1(),
            'address2' => $address->getAddress2(),
            'address3' => $address->getAddress3(),
            'city' => $address->getCity(),
            'zipcode' => $address->getZipcode(),
            'country' => $address->getCountryId(),
            'state' => $address->getStateId(),
            'phone' => $address->getPhone(),
            'cellphone' => $address->getCellphone(),
            'is_default' => (bool) $address->getIsDefault(),
        ];
    }

    /**
     * @throws PropelException|AddressNotFoundException
     */
    public function updateOrCreateAddress(?int $addressId, FormInterface $form): void
    {
        if ($addressId) {
            $this->updateAddress($addressId, $form);

            return;
        }

        $this->createAddress($form);
    }

    /**
     * @throws AddressNotFoundException|CustomerException|PropelException
     */
    public function updateAddress(int $addressId, FormInterface $form): void
    {
        $customer = $this->session->getCustomerUser();

        if (null === $customer) {
            throw new CustomerException();
        }

        $address = AddressQuery::create()->findPk($addressId);

        if (null === $address) {
            throw new AddressNotFoundException();
        }

        if (!$this->mayEdit($customer, $address)) {
            throw new CustomerException();
        }

        // The default address is the one of the account that owns the address: a colleague who
        // edits a shared address does not make it the default one of its owner.
        $event = $this->createAddressEvent($form, $this->isOwnedBy($customer, $address));
        $event->setAddress($address);

        $this->dispatcher->dispatch($event, TheliaEvents::ADDRESS_UPDATE);
    }

    public function createAddress(FormInterface $form, ?Customer $customer = null): void
    {
        if (!$customer) {
            $customer = $this->session->getCustomerUser();
        }

        $event = $this->createAddressEvent($form);
        $event->setCustomer($customer);

        $this->dispatcher->dispatch($event, TheliaEvents::ADDRESS_CREATE);
    }

    /**
     * @throws PropelException|AddressNotFoundException|CustomerException
     */
    public function deleteAddress(int $addressId): void
    {
        $customer = $this->session->getCustomerUser();
        $address = AddressQuery::create()->findPk($addressId);

        if (null === $address) {
            throw new AddressNotFoundException();
        }

        if (null === $customer || !$this->mayEdit($customer, $address)) {
            throw new CustomerException();
        }

        // The model keeps a default address without a word: refused here, or the deletion is announced as done.
        if ($address->getIsDefault()) {
            throw new CustomerException('The default address cannot be deleted.');
        }

        $addressEvent = new AddressEvent($address);
        $this->dispatcher->dispatch($addressEvent, TheliaEvents::ADDRESS_DELETE);
    }

    private function mayEdit(Customer $customer, Address $address): bool
    {
        return $this->addressAccess?->canEdit($customer, $address) ?? $this->isOwnedBy($customer, $address);
    }

    private function isOwnedBy(Customer $customer, Address $address): bool
    {
        return (int) $address->getCustomerId() === (int) $customer->getId();
    }

    protected function createAddressEvent(FormInterface $form, bool $mayBecomeDefault = true): AddressCreateOrUpdateEvent
    {
        $data = $form->getData();

        return new AddressCreateOrUpdateEvent(
            $data['label'],
            $data['title'] ?? null,
            $data['firstname'],
            $data['lastname'],
            $data['address1'],
            $data['address2'],
            $data['address3'] ?? '',
            $data['zipcode'],
            $data['city'],
            $data['country'],
            isset($data['cellphone']) ? (string) $data['cellphone'] : null,
            isset($data['phone']) ? (string) $data['phone'] : null,
            $data['company'] ?? null,
            $mayBecomeDefault && ($data['is_default'] ?? false),
            isset($data['state']) ? (int) $data['state'] : null,
            $data['siret'] ?? null,
            $data['vat_number'] ?? null,
        );
    }

    /**
     * The id of the address a request names, read from the first of its route, its body and
     * its query string that holds a value (a blank string is no value). Strictly a positive
     * decimal integer: an int above zero, or digits only, without a sign, a space or a
     * leading zero. Anything else names none: zero, a negative or signed number, "007",
     * " 7", a boolean or a float of a JSON body, text. A list in the body or the query
     * string (addressId[]=7) is refused by the request itself, with a 400.
     */
    public function requestedAddressId(HttpRequest $request): ?int
    {
        foreach ([$request->attributes, $request->request, $request->query] as $parameters) {
            $addressId = $parameters->get('addressId');

            if (null === $addressId || (\is_string($addressId) && '' === trim($addressId))) {
                continue;
            }

            if (\is_int($addressId)) {
                return $addressId > 0 ? $addressId : null;
            }

            if (!\is_string($addressId) || !ctype_digit($addressId) || '0' === $addressId[0] || \strlen($addressId) > 18) {
                return null;
            }

            return (int) $addressId;
        }

        return null;
    }

    public function getDeliveryAddress(
        Request $request,
        SecurityContext $securityContext,
    ): ?Address {
        $addressId = $this->requestedAddressId($request);

        if (null === $addressId) {
            // The cart holds a `cart_address` id, which is its own frozen copy
            // of the address, so the customer address it was copied from has to
            // be read through it.
            $addressId = $request->getSession()
                ->getSessionCart($this->dispatcher)
                ?->getCartAddressRelatedByAddressDeliveryId()
                ?->getAddressId();
        }

        if (null !== $addressId) {
            $address = AddressQuery::create()->findPk($addressId);
            $customer = $securityContext->getCustomerUser();

            // An address of the address book that the customer may not use is not read out.
            if (null !== $address && (null === $customer || null === $this->addressAccess || $this->addressAccess->canUse($customer, $address))) {
                return $address;
            }
        }

        return $securityContext->getCustomerUser()?->getDefaultAddress();
    }
}
