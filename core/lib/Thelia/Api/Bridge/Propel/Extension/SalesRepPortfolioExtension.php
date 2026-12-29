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

namespace Thelia\Api\Bridge\Propel\Extension;

use ApiPlatform\Metadata\HttpOperation;
use ApiPlatform\Metadata\Operation;
use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\ActiveQuery\ModelCriteria;
use Thelia\Api\Resource\Address;
use Thelia\Api\Resource\Cart;
use Thelia\Api\Resource\CartAddress;
use Thelia\Api\Resource\CartItem;
use Thelia\Api\Resource\CatalogRestriction;
use Thelia\Api\Resource\CompanyCustomer;
use Thelia\Api\Resource\Customer;
use Thelia\Api\Resource\CustomerPaymentMethod;
use Thelia\Api\Resource\Order;
use Thelia\Api\Resource\OrderAddress;
use Thelia\Api\Resource\OrderCoupon;
use Thelia\Api\Resource\OrderPaymentPart;
use Thelia\Api\Resource\OrderPaymentTransaction;
use Thelia\Api\Resource\OrderProduct;
use Thelia\Api\Resource\OrderProductTax;
use Thelia\Api\Resource\OrderReturn;
use Thelia\Api\Resource\OrderReturnLine;
use Thelia\Api\Resource\OrderShipment;
use Thelia\Api\Resource\OrderShipmentItem;
use Thelia\Api\Resource\PriceListAssignment;
use Thelia\Api\Resource\Quote;
use Thelia\Api\Resource\Subscription;
use Thelia\Api\Resource\TagElement;
use Thelia\Domain\Sales\Service\PortfolioResolver;
use Thelia\Model\Map\AddressTableMap;
use Thelia\Model\Map\CartAddressTableMap;
use Thelia\Model\Map\CartItemTableMap;
use Thelia\Model\Map\CartTableMap;
use Thelia\Model\Map\CatalogRestrictionTableMap;
use Thelia\Model\Map\CompanyCustomerTableMap;
use Thelia\Model\Map\CustomerPaymentMethodTableMap;
use Thelia\Model\Map\CustomerTableMap;
use Thelia\Model\Map\OrderAddressTableMap;
use Thelia\Model\Map\OrderCouponTableMap;
use Thelia\Model\Map\OrderPaymentPartTableMap;
use Thelia\Model\Map\OrderPaymentTransactionTableMap;
use Thelia\Model\Map\OrderProductTableMap;
use Thelia\Model\Map\OrderProductTaxTableMap;
use Thelia\Model\Map\OrderReturnLineTableMap;
use Thelia\Model\Map\OrderReturnTableMap;
use Thelia\Model\Map\OrderShipmentItemTableMap;
use Thelia\Model\Map\OrderShipmentTableMap;
use Thelia\Model\Map\OrderTableMap;
use Thelia\Model\Map\PriceListAssignmentTableMap;
use Thelia\Model\Map\QuoteTableMap;
use Thelia\Model\Map\SubscriptionTableMap;
use Thelia\Model\Map\TagElementTableMap;

/**
 * Narrows the admin API of a sales representative to the customers of their portfolio: the
 * customers themselves, their addresses, orders, carts, quotes, company accounts, subscriptions and
 * stored payment methods, the price list assignments, assortment rules and tags of a customer, and
 * everything that belongs to those orders and carts (lines and their taxes, addresses, coupons,
 * shipments and their lines, returns and their lines, payment parts and transactions). Collections
 * lose the other rows, items answer 404, and since a write loads its item
 * first, an item out of reach cannot be changed or deleted either.
 *
 * An administrator not marked a sales representative sees everything, and the query stays as it was.
 * The revisions and lines of a quote, the history and the payment of an order are not read through
 * a query this extension can narrow: their providers ask the portfolio themselves.
 */
final readonly class SalesRepPortfolioExtension implements QueryCollectionExtensionInterface, QueryItemExtensionInterface
{
    /** The column holding the customer of each resource. */
    private const array CUSTOMER_COLUMNS = [
        Customer::class => CustomerTableMap::COL_ID,
        Address::class => AddressTableMap::COL_CUSTOMER_ID,
        Order::class => OrderTableMap::COL_CUSTOMER_ID,
        Cart::class => CartTableMap::COL_CUSTOMER_ID,
        Quote::class => QuoteTableMap::COL_CUSTOMER_ID,
        CompanyCustomer::class => CompanyCustomerTableMap::COL_CUSTOMER_ID,
        Subscription::class => SubscriptionTableMap::COL_CUSTOMER_ID,
        CustomerPaymentMethod::class => CustomerPaymentMethodTableMap::COL_CUSTOMER_ID,
    ];

    /**
     * The resources reached through another row: the column of the resource, and the SELECT of the
     * ids it may take, where %s stands for the customers of the portfolio.
     */
    private const array RELATED = [
        OrderProduct::class => [OrderProductTableMap::COL_ORDER_ID, self::ORDERS],
        OrderCoupon::class => [OrderCouponTableMap::COL_ORDER_ID, self::ORDERS],
        OrderShipment::class => [OrderShipmentTableMap::COL_ORDER_ID, self::ORDERS],
        OrderReturn::class => [OrderReturnTableMap::COL_ORDER_ID, self::ORDERS],
        OrderPaymentPart::class => [OrderPaymentPartTableMap::COL_ORDER_ID, self::ORDERS],
        OrderPaymentTransaction::class => [OrderPaymentTransactionTableMap::COL_ORDER_ID, self::ORDERS],
        CartAddress::class => [CartAddressTableMap::COL_ID, 'SELECT `cart`.`address_delivery_id` FROM `cart` WHERE `cart`.`customer_id` IN (%1$s) UNION SELECT `cart`.`address_invoice_id` FROM `cart` WHERE `cart`.`customer_id` IN (%1$s)'],
        OrderAddress::class => [OrderAddressTableMap::COL_ID, 'SELECT `order`.`invoice_order_address_id` FROM `order` WHERE `order`.`customer_id` IN (%1$s) UNION SELECT `order`.`delivery_order_address_id` FROM `order` WHERE `order`.`customer_id` IN (%1$s)'],
        OrderProductTax::class => [OrderProductTaxTableMap::COL_ORDER_PRODUCT_ID, 'SELECT `order_product`.`id` FROM `order_product` INNER JOIN `order` ON `order`.`id` = `order_product`.`order_id` WHERE `order`.`customer_id` IN (%1$s)'],
        OrderShipmentItem::class => [OrderShipmentItemTableMap::COL_ORDER_SHIPMENT_ID, 'SELECT `order_shipment`.`id` FROM `order_shipment` INNER JOIN `order` ON `order`.`id` = `order_shipment`.`order_id` WHERE `order`.`customer_id` IN (%1$s)'],
        OrderReturnLine::class => [OrderReturnLineTableMap::COL_ORDER_RETURN_ID, 'SELECT `order_return`.`id` FROM `order_return` INNER JOIN `order` ON `order`.`id` = `order_return`.`order_id` WHERE `order`.`customer_id` IN (%1$s)'],
        CartItem::class => [CartItemTableMap::COL_CART_ID, 'SELECT `cart`.`id` FROM `cart` WHERE `cart`.`customer_id` IN (%1$s)'],
    ];

    /**
     * Rows that name a customer or something else (a customer group, an object of another kind): those
     * that name no customer stay visible.
     * Each entry is the condition a row meets, where %s stands for the customers of the portfolio.
     */
    private const array OWN_OR_SHARED = [
        PriceListAssignment::class => [PriceListAssignmentTableMap::COL_ID, '(`price_list_assignment`.`customer_id` IS NULL OR `price_list_assignment`.`customer_id` IN (%1$s))'],
        CatalogRestriction::class => [CatalogRestrictionTableMap::COL_ID, '(`catalog_restriction`.`customer_id` IS NULL OR `catalog_restriction`.`customer_id` IN (%1$s))'],
        TagElement::class => [TagElementTableMap::COL_ID, '(`tag_element`.`element_key` <> \'customer\' OR `tag_element`.`element_id` IN (%1$s))'],
    ];

    private const string ORDERS = 'SELECT `order`.`id` FROM `order` WHERE `order`.`customer_id` IN (%1$s)';

    public function __construct(private PortfolioResolver $portfolio)
    {
    }

    public function applyToCollection(ModelCriteria $query, string $resourceClass, ?Operation $operation = null, array $context = []): void
    {
        $this->restrict($query, $resourceClass, $operation);
    }

    public function applyToItem(ModelCriteria $query, string $resourceClass, ?Operation $operation = null, array $context = []): void
    {
        $this->restrict($query, $resourceClass, $operation);
    }

    private function restrict(ModelCriteria $query, string $resourceClass, ?Operation $operation): void
    {
        if (!isset(self::CUSTOMER_COLUMNS[$resourceClass]) && !isset(self::RELATED[$resourceClass]) && !isset(self::OWN_OR_SHARED[$resourceClass])) {
            return;
        }

        if (!$operation instanceof HttpOperation || !str_starts_with($operation->getUriTemplate() ?? '', '/admin')) {
            return;
        }

        if (isset(self::CUSTOMER_COLUMNS[$resourceClass])) {
            $this->portfolio->restrictQuery($query, self::CUSTOMER_COLUMNS[$resourceClass]);

            return;
        }

        $customers = $this->portfolio->customerIdsSubquery();

        if (null === $customers) {
            return;
        }

        if (isset(self::OWN_OR_SHARED[$resourceClass])) {
            [$column, $condition] = self::OWN_OR_SHARED[$resourceClass];
            $query->addAnd($column, \sprintf($condition, $customers), Criteria::CUSTOM);

            return;
        }

        [$column, $select] = self::RELATED[$resourceClass];

        // The subquery holds only the integer id of the administrator, never a value of the request.
        $query->addAnd($column, \sprintf('%s IN (%s)', $column, \sprintf($select, $customers)), Criteria::CUSTOM);
    }
}
