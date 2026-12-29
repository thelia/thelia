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

namespace Thelia\Domain\Customer\Service;

use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Propel;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Domain\Catalog\Stock\StockReservationService;
use Thelia\Domain\Company\CompanyFacade;
use Thelia\Domain\Order\Enum\OrderHistoryActorType;
use Thelia\Domain\Payment\CustomerPaymentMethodService;
use Thelia\Domain\Subscription\Enum\ActorType;
use Thelia\Domain\Subscription\Enum\SubscriptionStatus;
use Thelia\Domain\Subscription\SubscriptionStateMachine;
use Thelia\Model\AddressQuery;
use Thelia\Model\AdminLogQuery;
use Thelia\Model\CartAddressQuery;
use Thelia\Model\CartQuery;
use Thelia\Model\CompanyCustomerQuery;
use Thelia\Model\Customer;
use Thelia\Model\CustomerGroupQuery;
use Thelia\Model\CustomerListQuery;
use Thelia\Model\CustomerVersionQuery;
use Thelia\Model\Map\CustomerTableMap;
use Thelia\Model\Map\OrderTableMap;
use Thelia\Model\NewsletterQuery;
use Thelia\Model\OrderAddressQuery;
use Thelia\Model\OrderConsentQuery;
use Thelia\Model\OrderHistoryQuery;
use Thelia\Model\OrderQuery;
use Thelia\Model\OrderReturnQuery;
use Thelia\Model\OrderReturnVersionQuery;
use Thelia\Model\OrderVersionQuery;
use Thelia\Model\SubscriptionQuery;
use Thelia\Model\TagElement;
use Thelia\Model\TagElementQuery;

/**
 * Erases the identifying data of a customer while keeping the accounting
 * record of the orders intact.
 *
 * Orders stay attached to the (now anonymous) customer account, keep their
 * reference, their invoice number and date, their amounts, their taxes, their
 * coupons and their status history. What disappears is who placed them: the
 * account identity, the address book, the identity frozen on the invoice and
 * delivery order addresses, the gift messages, the carts, the newsletter subscription, the stored
 * payment methods, the address the consents of the checkout were accepted from,
 * the label naming them as the author of an entry in the history of their own
 * orders, and the identity the administrator audit trail recorded about that
 * customer. The account goes back to the default customer group: the group an
 * administrator put a person in says something about that person. Each order
 * keeps the group frozen on it, part of its accounting record.
 *
 * The country and state of an order address are kept, because they justify
 * the tax rate applied on the order. So is the invoice address of an order placed
 * for a company: it holds the identity of the company, not the one of the buyer.
 * A buyer leaves their company, and the shared addresses they created go to its
 * administrator before the address book is erased.
 *
 * Modules add their own data to the operation by implementing
 * CustomerPersonalDataProviderInterface.
 */
final readonly class CustomerAnonymizer
{
    public const string ANONYMIZED_VALUE = 'anonymous';
    public const string ANONYMIZED_EMAIL_DOMAIN = 'anonymous.invalid';
    public const string ANONYMIZED_ADMIN_LOG_MESSAGE = 'Personal data erased from this entry';

    /**
     * @param iterable<CustomerPersonalDataProviderInterface> $personalDataProviders
     * @param CustomerGroupAssignment|null                    $customerGroupAssignment  what announces the move to the default group; without it, the move is written and not announced
     * @param StockReservationService|null                    $stockReservation         what tells the listeners of the reservations the lines the carts held; without it, the carts go without a word
     * @param SubscriptionStateMachine|null                   $subscriptionStateMachine what ends the running subscriptions; without it, they are left as they are
     * @param CompanyFacade|null                              $companyFacade            what hands the shared addresses of a buyer over to the administrator who stays, cuts the link with the company, and sees to the company when its last administrator goes; without it, a buyer is anonymized as any other account
     */
    public function __construct(
        private CustomerPaymentMethodService $customerPaymentMethodService,
        #[AutowireIterator('thelia.customer.personal_data_provider')]
        private iterable $personalDataProviders = [],
        private ?CustomerGroupAssignment $customerGroupAssignment = null,
        private ?StockReservationService $stockReservation = null,
        private ?SubscriptionStateMachine $subscriptionStateMachine = null,
        private ?CompanyFacade $companyFacade = null,
    ) {
    }

    /**
     * @throws \Throwable
     */
    public function anonymize(Customer $customer): void
    {
        $connection = Propel::getConnection(CustomerTableMap::DATABASE_NAME);
        $previousCustomerGroupId = (int) $customer->getCustomerGroupId();
        // Before the transaction: the company operation is a transaction of its own.
        $this->leaveTheCompany($customer);
        $connection->beginTransaction();

        try {
            $this->anonymizeOrderAddresses($customer, $connection);
            $this->eraseGiftMessages($customer, $connection);
            $this->anonymizeOrderReturns($customer, $connection);
            $this->anonymizeOrderConsents($customer, $connection);
            $this->anonymizeOrderHistory($customer, $connection);
            $this->endSubscriptions($customer);
            $this->deleteCarts($customer, $connection);

            $this->deleteAddresses($customer, $connection);
            $this->deleteCustomerLists($customer, $connection);
            $this->deleteNewsletterSubscription($customer, $connection);
            $this->deleteTagAttachments($customer, $connection);
            // Dropped in this transaction, told to the providers once it commits: the
            // erasure of personal data does not wait on a third party. See forgetAllOf().
            $tellProvidersToForget = $this->customerPaymentMethodService->forgetAllOf($customer, $connection);
            $this->anonymizeAccount($customer, $connection);
            $this->anonymizeAdminLogs($customer, $connection);

            foreach ($this->personalDataProviders as $provider) {
                $provider->anonymizePersonalData($customer);
            }

            $connection->commit();
        } catch (\Throwable $throwable) {
            $connection->rollBack();

            throw $throwable;
        }

        foreach ($tellProvidersToForget as $tellProviderToForget) {
            $tellProviderToForget();
        }

        // Announced once the erasure is committed, as any other move of a customer.
        $this->customerGroupAssignment?->announceChangeFrom($customer, $previousCustomerGroupId);
    }

    /**
     * A buyer who is erased leaves their company: the shared addresses they created go to the
     * administrator who stays, as when a buyer is detached, and the link is cut. The last
     * administrator leaves too: the buyer who joined first takes over, and a company with nobody
     * left to run it is suspended (see {@see CompanyFacade::release()}).
     */
    private function leaveTheCompany(Customer $customer): void
    {
        if (null === $this->companyFacade || !CompanyCustomerQuery::create()->filterByCustomerId($customer->getId())->exists()) {
            return;
        }

        $this->companyFacade->release($customer);
    }

    /**
     * The order addresses are frozen copies made at checkout: they are not
     * shared with the address book, so they are neutralized in place rather
     * than deleted, which would break the orders that reference them.
     */
    private function anonymizeOrderAddresses(Customer $customer, ConnectionInterface $connection): void
    {
        $orderAddressIds = [];

        foreach (OrderQuery::create()->filterByCustomerId($customer->getId())->find($connection) as $order) {
            // The invoice address of an order placed for a company is the identity of the
            // company, not the one of the buyer who placed it: the company keeps it.
            if (null === $order->getCompanyId()) {
                $orderAddressIds[] = $order->getInvoiceOrderAddressId();
            }

            $orderAddressIds[] = $order->getDeliveryOrderAddressId();
        }

        $orderAddressIds = array_values(array_unique(array_filter($orderAddressIds)));

        if ([] === $orderAddressIds) {
            return;
        }

        $orderAddresses = OrderAddressQuery::create()
            ->filterById($orderAddressIds)
            ->find($connection);

        foreach ($orderAddresses as $orderAddress) {
            $orderAddress
                ->setCustomerTitleId(null)
                ->setCompany(null)
                // A registration number identifies the company as precisely as the name it
                // belongs to, so it is erased with it rather than left on the kept order.
                ->setSiret(null)
                ->setVatNumber(null)
                // The name a verification service returned is the company name again,
                // and the date only means something next to the number it checked.
                // vat_exempted stays: it is an accounting fact about the order, and
                // it names nobody.
                ->setVatVerifiedAt(null)
                ->setVatVerifiedName(null)
                ->setFirstname(self::ANONYMIZED_VALUE)
                ->setLastname(self::ANONYMIZED_VALUE)
                ->setAddress1(self::ANONYMIZED_VALUE)
                ->setAddress2(null)
                ->setAddress3(null)
                ->setZipcode(self::ANONYMIZED_VALUE)
                ->setCity(self::ANONYMIZED_VALUE)
                ->setPhone(null)
                ->setCellphone(null)
                ->save($connection);
        }
    }

    /**
     * What the customer wrote on the gift card names people. The versions of an order keep a copy
     * of it: they stay, for its amounts and its statuses, without the message.
     */
    private function eraseGiftMessages(Customer $customer, ConnectionInterface $connection): void
    {
        $orderIds = OrderQuery::create()
            ->filterByCustomerId($customer->getId())
            ->select('Id')
            ->find($connection)
            ->toArray();

        if ([] === $orderIds) {
            return;
        }

        OrderQuery::create()->filterById($orderIds)->update(['GiftMessage' => null], $connection);
        OrderVersionQuery::create()->filterById($orderIds)->update(['GiftMessage' => null], $connection);
        OrderTableMap::clearInstancePool();
    }

    /**
     * A return stays attached to its order for the accounting record, but the
     * free text written on it is personal data and is cleared in place: the
     * comment the customer typed when opening the return, and the reason the
     * merchant typed when refusing it - which names the customer as often as
     * not. The versionable history keeps a full copy of every past revision,
     * both texts included, so those rows are dropped as well, and the version
     * number goes back to zero rather than pointing at a revision that is no
     * longer there.
     */
    private function anonymizeOrderReturns(Customer $customer, ConnectionInterface $connection): void
    {
        $returns = OrderReturnQuery::create()
            ->filterByCustomerId($customer->getId())
            ->find($connection);

        foreach ($returns as $return) {
            $return
                ->setCustomerComment(null)
                ->setExpectedExchange(null)
                ->setRefusalReason(null)
                ->setVersion(0)
                ->setDisableVersioning(true)
                ->save($connection);

            OrderReturnVersionQuery::create()
                ->filterById($return->getId())
                ->delete($connection);
        }
    }

    /**
     * The consent rows of an order are the record of what the buyer agreed to, and
     * that record is kept: the wording, the answer and the date all stay. The client
     * address goes, because it identifies the person rather than what they agreed to.
     */
    private function anonymizeOrderConsents(Customer $customer, ConnectionInterface $connection): void
    {
        $orderIds = OrderQuery::create()
            ->filterByCustomerId($customer->getId())
            ->select('Id')
            ->find($connection)
            ->toArray();

        if ([] === $orderIds) {
            return;
        }

        OrderConsentQuery::create()
            ->filterByOrderId($orderIds)
            ->update(['IpAddress' => null], $connection);
    }

    /**
     * The history of an order says what happened to it and who did it. What
     * happened is kept — it is the record of the order, and the order is kept.
     * Who did it is erased where that author is this customer: the entries they
     * are the author of carry their customer reference as a label, which is one
     * lookup away from the person. The line itself stays, still saying a
     * customer acted, which is what the timeline is for.
     *
     * Nothing else in the table is touched: an entry authored by an
     * administrator or by a payment module names that administrator or that
     * module, not the buyer.
     */
    private function anonymizeOrderHistory(Customer $customer, ConnectionInterface $connection): void
    {
        $orderIds = OrderQuery::create()
            ->filterByCustomerId($customer->getId())
            ->select('Id')
            ->find($connection)
            ->toArray();

        if ([] === $orderIds) {
            return;
        }

        OrderHistoryQuery::create()
            ->filterByOrderId($orderIds)
            ->filterByActorType(OrderHistoryActorType::CUSTOMER->value)
            ->update(['ActorLabel' => null], $connection);
    }

    /**
     * A cart holds a copy of the delivery and invoice addresses, so the cart
     * addresses are deleted along with the carts themselves.
     */
    /**
     * The tags an administrator put on this customer say something about the
     * person, so anonymizing drops them with the rest of the identity.
     *
     * Deliberately not a CustomerPersonalDataProviderInterface: the exporter
     * writes a section for every provider it holds, even an empty one, and the
     * export handed to the customer must carry no trace of the internal
     * markers. Tags are core, so the clean-up belongs here, in the same
     * transaction as the rest.
     */
    private function deleteTagAttachments(Customer $customer, ConnectionInterface $connection): void
    {
        TagElementQuery::create()
            ->filterByElementKey(TagElement::ELEMENT_KEY_CUSTOMER)
            ->filterByElementId($customer->getId())
            ->delete($connection);
    }

    /**
     * The carts of the customer and the copies of the addresses they were given, which name the
     * person and which nothing else would remove. Runs in the transaction of the caller.
     */
    public function deleteCarts(Customer $customer, ConnectionInterface $connection): void
    {
        $carts = CartQuery::create()->filterByCustomerId($customer->getId())->find($connection);

        $cartAddressIds = [];

        foreach ($carts as $cart) {
            $cartAddressIds[] = $cart->getAddressDeliveryId();
            $cartAddressIds[] = $cart->getAddressInvoiceId();
            // The lines the cart held are told as released once the transaction is over.
            $held = $this->stockReservation?->heldLinesOf((int) $cart->getId()) ?? [];
            $cart->delete($connection);
            $this->stockReservation?->announceReleased((int) $cart->getId(), $held);
        }

        $cartAddressIds = array_values(array_unique(array_filter($cartAddressIds)));

        if ([] === $cartAddressIds) {
            return;
        }

        CartAddressQuery::create()->filterById($cartAddressIds)->delete($connection);
    }

    /**
     * The lists the customer kept go with the account. The foreign key cascade
     * does not run, since the customer row stays; their lines follow the list
     * through the cascade on `customer_list_item`.
     */
    private function deleteCustomerLists(Customer $customer, ConnectionInterface $connection): void
    {
        CustomerListQuery::create()
            ->filterByCustomerId($customer->getId())
            ->delete($connection);
    }

    private function deleteAddresses(Customer $customer, ConnectionInterface $connection): void
    {
        $addressIds = AddressQuery::create()
            ->filterByCustomerId($customer->getId())
            ->select('Id')
            ->find($connection)
            ->toArray();

        if ([] === $addressIds) {
            return;
        }

        // A cart address keeps a reference to the address book entry it was
        // copied from, under a RESTRICT foreign key: clear it first.
        $cartAddresses = CartAddressQuery::create()
            ->filterByAddressId($addressIds)
            ->find($connection);

        foreach ($cartAddresses as $cartAddress) {
            $cartAddress->setAddressId(null)->save($connection);
        }

        AddressQuery::create()->filterById($addressIds)->delete($connection);
    }

    /**
     * A subscription is charged to the stored method that is dropped just after, in the name of
     * a person who is no longer one: the running ones are cancelled and ended now, by the
     * system, through the state machine (so each leaves its history), with nothing left to
     * bill. The orders they emitted are accounting records and are left as they are, as is the
     * history of the subscription, which names no one.
     */
    private function endSubscriptions(Customer $customer): void
    {
        if (null === $this->subscriptionStateMachine) {
            return;
        }

        $now = new \DateTime();
        $note = 'The customer data was erased.';

        foreach (SubscriptionQuery::create()->filterByCustomerId($customer->getId())->filterByStatus(SubscriptionStatus::Ended->value, Criteria::NOT_EQUAL)->find() as $subscription) {
            if (SubscriptionStatus::Cancelled->value !== $subscription->getStatus()) {
                $subscription = $this->subscriptionStateMachine->transition($subscription, SubscriptionStatus::Cancelled, ActorType::System, null, $note, ['CancelAt' => $now]);
            }

            $this->subscriptionStateMachine->transition($subscription, SubscriptionStatus::Ended, ActorType::System, null, $note, ['NextBillingAt' => null, 'NextRetryAt' => null, 'CancelAt' => $now]);
        }
    }

    private function deleteNewsletterSubscription(Customer $customer, ConnectionInterface $connection): void
    {
        $email = $customer->getEmail();

        if (null === $email || '' === $email) {
            return;
        }

        NewsletterQuery::create()->filterByEmail($email)->delete($connection);
    }

    private function anonymizeAccount(Customer $customer, ConnectionInterface $connection): void
    {
        $customer
            ->setFirstname(self::ANONYMIZED_VALUE)
            ->setLastname(self::ANONYMIZED_VALUE)
            ->setEmail(\sprintf('%s-%d@%s', self::ANONYMIZED_VALUE, $customer->getId(), self::ANONYMIZED_EMAIL_DOMAIN))
            ->setAlgo(null)
            ->setSponsor(null)
            ->setRememberMeToken(null)
            ->setRememberMeSerial(null)
            ->setConfirmationToken(null)
            ->setConfirmationTokenExpiresAt(null)
            ->setCustomerGroupId((int) CustomerGroupQuery::findDefault()->getId())
            ->setEnable(0);

        // The marker is what tells an anonymous account from an account that
        // simply has no name yet. It records the first erasure: replaying the
        // operation must not move the date, or the retention job would lose
        // track of when the data actually went away.
        if (null === $customer->getAnonymizedAt()) {
            $customer->setAnonymizedAt(new \DateTime());
        }

        $customer->erasePassword();
        $customer->save($connection);

        // The versionable behavior keeps a full copy of every past revision of
        // the account, identity included. Anonymizing the row is pointless
        // while that history is still readable.
        CustomerVersionQuery::create()->filterById($customer->getId())->delete($connection);
    }

    /**
     * An ordinary back-office edit of a customer writes their identity twice
     * in the audit trail: in the message, which is composed from the name, and
     * in the serialized request, which holds the whole posted form
     * (AdminLog::append() with $withRequestContent). Neither survives an
     * erasure.
     *
     * What the trail is for does survive: admin_login, action and created_at
     * are kept, so it still says who did what, to which customer, and when.
     * Only the rows carrying this customer as their resource are rewritten,
     * so the trail of every other resource is left untouched. updated_at
     * records the rewrite itself, rather than letting the row change silently.
     */
    private function anonymizeAdminLogs(Customer $customer, ConnectionInterface $connection): void
    {
        AdminLogQuery::create()
            ->filterByResource(AdminResources::CUSTOMER)
            ->filterByResourceId($customer->getId())
            ->update(
                [
                    'Message' => self::ANONYMIZED_ADMIN_LOG_MESSAGE,
                    'Request' => null,
                    'UpdatedAt' => new \DateTime(),
                ],
                $connection,
            );
    }
}
