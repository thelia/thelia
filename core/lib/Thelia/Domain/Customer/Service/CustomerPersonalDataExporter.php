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

use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Thelia\Model\Address;
use Thelia\Model\Cart;
use Thelia\Model\CurrencyQuery;
use Thelia\Model\Customer;
use Thelia\Model\CustomerListItemQuery;
use Thelia\Model\CustomerListQuery;
use Thelia\Model\CustomerPaymentMethod;
use Thelia\Model\CustomerPaymentMethodQuery;
use Thelia\Model\Newsletter;
use Thelia\Model\NewsletterQuery;
use Thelia\Model\Order;
use Thelia\Model\OrderAddress;
use Thelia\Model\OrderHistory;
use Thelia\Model\OrderHistoryQuery;
use Thelia\Model\OrderReturn;
use Thelia\Model\OrderReturnQuery;
use Thelia\Model\SubscriptionHistoryQuery;
use Thelia\Model\SubscriptionOrderQuery;
use Thelia\Model\SubscriptionQuery;

/**
 * Collects everything the shop knows about one person, as a nested array
 * ready to be serialized — a data portability archive for a single customer,
 * as opposed to the administrator bulk export of Export\Type\CustomerExport.
 *
 * Core contributes the sections listed in CORE_SECTION_NAMES; modules
 * contribute theirs through CustomerPersonalDataProviderInterface.
 */
final readonly class CustomerPersonalDataExporter
{
    public const array CORE_SECTION_NAMES = ['customer', 'addresses', 'orders', 'order_returns', 'carts', 'newsletter', 'customer_lists', 'payment_methods', 'subscriptions'];

    /**
     * @param iterable<CustomerPersonalDataProviderInterface> $personalDataProviders
     */
    public function __construct(
        #[AutowireIterator('thelia.customer.personal_data_provider')]
        private iterable $personalDataProviders = [],
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function export(Customer $customer): array
    {
        $personalData = [
            'customer' => $this->exportAccount($customer),
            'addresses' => $this->exportAddresses($customer),
            'orders' => $this->exportOrders($customer),
            'order_returns' => $this->exportOrderReturns($customer),
            'carts' => $this->exportCarts($customer),
            'newsletter' => $this->exportNewsletterSubscription($customer),
            'customer_lists' => $this->exportCustomerLists($customer),
            'payment_methods' => $this->exportPaymentMethods($customer),
            'subscriptions' => $this->exportSubscriptions($customer),
        ];

        foreach ($this->personalDataProviders as $provider) {
            $sectionName = $provider->getPersonalDataSectionName();

            if (isset($personalData[$sectionName])) {
                throw new \LogicException(\sprintf('The personal data section "%s" declared by %s is already used. Section names must be unique.', $sectionName, $provider::class));
            }

            $personalData[$sectionName] = $provider->exportPersonalData($customer);
        }

        return $personalData;
    }

    /**
     * @return array<string, mixed>
     */
    private function exportAccount(Customer $customer): array
    {
        // Deliberately not Customer::getLocale(): the export reports the language the
        // account actually carries, not the shop default it falls back to.
        $locale = $customer->getLangModel()?->getLocale();

        return [
            'reference' => $customer->getRef(),
            'title' => null === $locale ? null : $customer->getCustomerTitle()?->setLocale($locale)->getLong(),
            'firstname' => $customer->getFirstname(),
            'lastname' => $customer->getLastname(),
            'email' => $customer->getEmail(),
            'locale' => $locale,
            'reseller' => (bool) $customer->getReseller(),
            'discount' => $customer->getDiscount(),
            'customer_group' => $this->exportCustomerGroup($customer),
            'sponsor' => $customer->getSponsor(),
            'created_at' => $this->formatDate($customer->getCreatedAt()),
            'updated_at' => $this->formatDate($customer->getUpdatedAt()),
        ];
    }

    /**
     * The group is shop configuration, not the customer's own data: the export reports which one the account sits in,
     * titled in the language of the account like the customer title above.
     *
     * @return array{code: string, title: string|null}
     */
    private function exportCustomerGroup(Customer $customer): array
    {
        $customerGroup = $customer->getCustomerGroup();
        $locale = $customer->getLangModel()?->getLocale();

        return [
            'code' => $customerGroup->getCode(),
            'title' => null === $locale ? null : $customerGroup->setLocale($locale)->getTitle(),
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function exportAddresses(Customer $customer): array
    {
        $addresses = [];

        foreach ($customer->getAddresses() as $address) {
            $addresses[] = $this->exportAddress($address);
        }

        return $addresses;
    }

    /**
     * @return array<string, mixed>
     */
    private function exportAddress(Address $address): array
    {
        return [
            'label' => $address->getLabel(),
            'is_default' => (bool) $address->getIsDefault(),
            'company' => $address->getCompany(),
            'firstname' => $address->getFirstname(),
            'lastname' => $address->getLastname(),
            'address1' => $address->getAddress1(),
            'address2' => $address->getAddress2(),
            'address3' => $address->getAddress3(),
            'zipcode' => $address->getZipcode(),
            'city' => $address->getCity(),
            'country' => $address->getCountry()?->getIsoalpha2(),
            'phone' => $address->getPhone(),
            'cellphone' => $address->getCellphone(),
            'created_at' => $this->formatDate($address->getCreatedAt()),
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function exportOrders(Customer $customer): array
    {
        $orders = [];

        foreach ($customer->getOrders() as $order) {
            $orders[] = $this->exportOrder($order);
        }

        return $orders;
    }

    /**
     * @return array<string, mixed>
     */
    private function exportOrder(Order $order): array
    {
        return [
            'reference' => $order->getRef(),
            'status' => $order->getOrderStatus()?->getCode(),
            'invoice_reference' => $order->getInvoiceRef(),
            'invoice_date' => $this->formatDate($order->getInvoiceDate()),
            'currency' => $order->getCurrency()?->getCode(),
            'currency_rate' => $order->getCurrencyRate(),
            'discount' => $order->getDiscount(),
            'customer_discount_rate' => $order->getCustomerDiscountRate(),
            'customer_group' => $order->getCustomerGroup()?->getCode(),
            'customer_group_discount_rate' => $order->getCustomerGroupDiscountRate(),
            'postage' => $order->getPostage(),
            'postage_tax' => $order->getPostageTax(),
            'transaction_reference' => $order->getTransactionRef(),
            'delivery_reference' => $order->getDeliveryRef(),
            'delivery_date' => $order->getDeliveryDay(),
            'delivery_slot' => null === $order->getDeliverySlotStartsAt() ? null : $order->getDeliverySlotStartsAt().'-'.$order->getDeliverySlotEndsAt(),
            'gift_message' => $order->getGiftMessage(),
            'created_at' => $this->formatDate($order->getCreatedAt()),
            'invoice_address' => $this->exportOrderAddress($order->getOrderAddressRelatedByInvoiceOrderAddressId()),
            'delivery_address' => $this->exportOrderAddress($order->getOrderAddressRelatedByDeliveryOrderAddressId()),
            'products' => $this->exportOrderProducts($order),
            'coupons' => $this->exportOrderCoupons($order),
            'consents' => $this->exportOrderConsents($order),
            'history' => $this->exportOrderHistory($order),
        ];
    }

    /**
     * The full history of an order, notes an admin only left for internal use
     * included: it is data attached to the customer's own order, not a channel
     * the shop reserves for itself.
     *
     * admin_id is deliberately left out — it is an internal identifier, not
     * something that describes the customer's order.
     *
     * @return array<int, array<string, mixed>>
     */
    private function exportOrderHistory(Order $order): array
    {
        $history = [];

        foreach (OrderHistoryQuery::create()->filterByOrderId($order->getId())->orderById()->find() as $entry) {
            $history[] = $this->exportOrderHistoryEntry($entry);
        }

        return $history;
    }

    /**
     * @return array<string, mixed>
     */
    private function exportOrderHistoryEntry(OrderHistory $entry): array
    {
        return [
            'date' => $this->formatDate($entry->getCreatedAt()),
            'event_type' => $entry->getEventType(),
            'actor_type' => $entry->getActorType(),
            'actor_label' => $entry->getActorLabel(),
            'payload' => $entry->getDecodedPayload(),
            'comment' => $entry->getComment(),
            'visible_to_customer' => $entry->isVisibleToCustomer(),
        ];
    }

    /**
     * What the buyer answered to each consent, and the address they answered from.
     *
     * The address is personal data the shop keeps deliberately — it is half of what
     * makes the acceptance evidence — so it belongs in what the person can ask for.
     *
     * @return array<int, array<string, mixed>>
     */
    private function exportOrderConsents(Order $order): array
    {
        $consents = [];

        foreach ($order->getOrderConsents() as $orderConsent) {
            $consents[] = [
                'code' => $orderConsent->getConsentCode(),
                'title' => $orderConsent->getTitle(),
                'accepted' => $orderConsent->isAccepted(),
                'ip_address' => $orderConsent->getIpAddress(),
                'answered_at' => $this->formatDate($orderConsent->getAnsweredAt() ?? $orderConsent->getCreatedAt()),
            ];
        }

        return $consents;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function exportOrderAddress(?OrderAddress $orderAddress): ?array
    {
        if (!$orderAddress instanceof OrderAddress) {
            return null;
        }

        return [
            'company' => $orderAddress->getCompany(),
            'firstname' => $orderAddress->getFirstname(),
            'lastname' => $orderAddress->getLastname(),
            'address1' => $orderAddress->getAddress1(),
            'address2' => $orderAddress->getAddress2(),
            'address3' => $orderAddress->getAddress3(),
            'zipcode' => $orderAddress->getZipcode(),
            'city' => $orderAddress->getCity(),
            'country' => $orderAddress->getCountry()?->getIsoalpha2(),
            'phone' => $orderAddress->getPhone(),
            'cellphone' => $orderAddress->getCellphone(),
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function exportOrderProducts(Order $order): array
    {
        $products = [];

        foreach ($order->getOrderProducts() as $orderProduct) {
            $products[] = [
                'product_reference' => $orderProduct->getProductRef(),
                'title' => $orderProduct->getTitle(),
                'quantity' => $orderProduct->getQuantity(),
                'price' => $orderProduct->getPrice(),
                'promo_price' => $orderProduct->getPromoPrice(),
                'was_in_promo' => (bool) $orderProduct->getWasInPromo(),
                'tax_rule_title' => $orderProduct->getTaxRuleTitle(),
            ];
        }

        return $products;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function exportOrderCoupons(Order $order): array
    {
        $coupons = [];

        foreach ($order->getOrderCoupons() as $orderCoupon) {
            $coupons[] = [
                'code' => $orderCoupon->getCode(),
                'title' => $orderCoupon->getTitle(),
                'type' => $orderCoupon->getType(),
                'amount' => $orderCoupon->getAmount(),
            ];
        }

        return $coupons;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function exportOrderReturns(Customer $customer): array
    {
        $returns = [];

        foreach (OrderReturnQuery::create()->filterByCustomerId($customer->getId())->orderById()->find() as $return) {
            $returns[] = $this->exportOrderReturn($return);
        }

        return $returns;
    }

    /**
     * The lists the customer owns, of every sort, with their lines.
     *
     * @return list<array<string, mixed>>
     */
    private function exportCustomerLists(Customer $customer): array
    {
        $lists = CustomerListQuery::create()
            ->filterByCustomerId($customer->getId())
            ->orderById()
            ->find();

        $listIds = [];

        foreach ($lists as $list) {
            $listIds[] = (int) $list->getId();
        }

        $itemsByList = [];

        if ([] !== $listIds) {
            $items = CustomerListItemQuery::create()
                ->filterByCustomerListId($listIds)
                ->orderByPosition()
                ->orderById()
                ->find();

            foreach ($items as $item) {
                $itemsByList[(int) $item->getCustomerListId()][] = [
                    'reference' => $item->getRef(),
                    'quantity' => $item->getQuantity(),
                ];
            }
        }

        $export = [];

        foreach ($lists as $list) {
            $export[] = [
                'type' => $list->getType(),
                'title' => $list->getTitle(),
                'shared' => (bool) $list->getShared(),
                'created_at' => $this->formatDate($list->getCreatedAt()),
                'updated_at' => $this->formatDate($list->getUpdatedAt()),
                'items' => $itemsByList[(int) $list->getId()] ?? [],
            ];
        }

        return $export;
    }

    /**
     * @return array<string, mixed>
     */
    private function exportOrderReturn(OrderReturn $return): array
    {
        $lines = [];

        foreach ($return->getOrderReturnLines() as $line) {
            $lines[] = [
                'product_reference' => $line->getOrderProduct()?->getProductRef(),
                'title' => $line->getOrderProduct()?->getTitle(),
                'quantity_requested' => $line->getQuantity(),
                'quantity_received' => $line->getQuantityReceived(),
                'refund_amount' => $line->getRefundAmount(),
            ];
        }

        return [
            'reference' => $return->getRef(),
            'order_reference' => $return->getOrder()?->getRef(),
            'status' => $return->getStatusCode(),
            'reason' => $return->getReasonTitle(),
            'expected_resolution' => $return->getExpectedResolution(),
            'customer_comment' => $return->getCustomerComment(),
            'expected_exchange' => $return->getExpectedExchange(),
            'refund_amount' => $return->getRefundAmount(),
            'created_at' => $this->formatDate($return->getCreatedAt()),
            'lines' => $lines,
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function exportCarts(Customer $customer): array
    {
        $carts = [];

        foreach ($customer->getCarts() as $cart) {
            $carts[] = $this->exportCart($cart);
        }

        return $carts;
    }

    /**
     * @return array<string, mixed>
     */
    private function exportCart(Cart $cart): array
    {
        $items = [];

        foreach ($cart->getCartItems() as $cartItem) {
            $items[] = [
                'product_reference' => $cartItem->getProduct()?->getRef(),
                'quantity' => $cartItem->getQuantity(),
                'price' => $cartItem->getPrice(),
            ];
        }

        return [
            'token' => $cart->getToken(),
            'gift_message' => $cart->getGiftMessage(),
            'created_at' => $this->formatDate($cart->getCreatedAt()),
            'updated_at' => $this->formatDate($cart->getUpdatedAt()),
            'items' => $items,
        ];
    }

    /**
     * The newsletter table has no foreign key on the customer: the two are
     * only related by email address.
     *
     * @return array<string, mixed>|null
     */
    private function exportNewsletterSubscription(Customer $customer): ?array
    {
        $email = $customer->getEmail();

        if (null === $email || '' === $email) {
            return null;
        }

        $newsletter = NewsletterQuery::create()->findOneByEmail($email);

        if (!$newsletter instanceof Newsletter) {
            return null;
        }

        return [
            'email' => $newsletter->getEmail(),
            'firstname' => $newsletter->getFirstname(),
            'lastname' => $newsletter->getLastname(),
            'locale' => $newsletter->getLocale(),
            'unsubscribed' => $newsletter->getUnsubscribed(),
            'created_at' => $this->formatDate($newsletter->getCreatedAt()),
        ];
    }

    /**
     * The provider token never appears here: the module that stored the method is
     * named by its code, never by the opaque reference it handed back.
     *
     * @return array<int, array<string, mixed>>
     */
    private function exportPaymentMethods(Customer $customer): array
    {
        // Same reasoning as exportAccount(): the account's own language, not the
        // shop default it falls back to when the account carries none.
        $locale = $customer->getLangModel()?->getLocale();
        $methods = [];

        foreach (CustomerPaymentMethodQuery::create()->filterByCustomerId($customer->getId())->find() as $method) {
            $methods[] = $this->exportPaymentMethod($method, $locale);
        }

        return $methods;
    }

    /**
     * @return array<string, mixed>
     */
    private function exportPaymentMethod(CustomerPaymentMethod $method, ?string $locale): array
    {
        $module = $method->getPaymentModule();

        return [
            'module_code' => $module->getCode(),
            'module_title' => null === $locale ? null : $module->setLocale($locale)->getTitle(),
            'label' => $method->getLabel(),
            'expires_at' => $this->formatDate($method->getExpiresAt()),
            'is_default' => (bool) $method->getIsDefault(),
            'created_at' => $this->formatDate($method->getCreatedAt()),
        ];
    }

    /**
     * What the customer subscribed to and how each subscription went: the frozen plan values,
     * the status, the dates, the label of the payment method (never its token), and one line per
     * installment with the reference of its order and the history of the status. Read from the
     * subscription itself, not from the plan: a plan deleted since leaves the values the customer
     * agreed to.
     *
     * @return array<int, array<string, mixed>>
     */
    private function exportSubscriptions(Customer $customer): array
    {
        $subscriptions = [];

        foreach (SubscriptionQuery::create()->filterByCustomerId($customer->getId())->orderById()->find() as $subscription) {
            $installments = [];

            foreach (SubscriptionOrderQuery::create()->filterBySubscriptionId($subscription->getId())->orderByInstallmentNumber()->find() as $installment) {
                $installments[] = [
                    'number' => (int) $installment->getInstallmentNumber(),
                    'state' => $installment->getState(),
                    'order_reference' => $installment->getOrder()?->getRef(),
                    'attempts' => (int) $installment->getAttemptCount(),
                ];
            }

            $history = [];

            foreach (SubscriptionHistoryQuery::create()->filterBySubscriptionId($subscription->getId())->orderById()->find() as $entry) {
                $history[] = [
                    'from' => $entry->getFromStatus(),
                    'to' => $entry->getToStatus(),
                    'by' => $entry->getActorType(),
                    'date' => $this->formatDate($entry->getCreatedAt()),
                ];
            }

            $subscriptions[] = [
                'reference' => $subscription->getRef(),
                'status' => $subscription->getStatus(),
                'product_reference' => $subscription->getProductSaleElements()?->getProduct()?->getRef(),
                'quantity' => (int) $subscription->getQuantity(),
                'period_unit' => $subscription->getPeriodUnit(),
                'period_count' => (int) $subscription->getPeriodCount(),
                'installment_count' => $subscription->getInstallmentCount(),
                'commitment_count' => $subscription->getCommitmentCount(),
                'unit_price' => $subscription->getUnitPrice(),
                'currency' => CurrencyQuery::create()->findPk($subscription->getCurrencyId())?->getCode(),
                'initial_order_reference' => $subscription->getInitialOrder()?->getRef(),
                'payment_method_label' => $subscription->getCustomerPaymentMethod()?->getLabel(),
                'current_period_start' => $this->formatDate($subscription->getCurrentPeriodStart()),
                'current_period_end' => $this->formatDate($subscription->getCurrentPeriodEnd()),
                'next_billing_at' => $this->formatDate($subscription->getNextBillingAt()),
                'cancel_at' => $this->formatDate($subscription->getCancelAt()),
                'paused_at' => $this->formatDate($subscription->getPausedAt()),
                'created_at' => $this->formatDate($subscription->getCreatedAt()),
                'installments' => $installments,
                'history' => $history,
            ];
        }

        return $subscriptions;
    }

    private function formatDate(mixed $date): ?string
    {
        return $date instanceof \DateTimeInterface ? $date->format(\DATE_ATOM) : null;
    }
}
