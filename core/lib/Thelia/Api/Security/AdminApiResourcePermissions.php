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

namespace Thelia\Api\Security;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Thelia\Api\Resource\Address;
use Thelia\Api\Resource\AiConnection;
use Thelia\Api\Resource\AiConsumption;
use Thelia\Api\Resource\AiModel;
use Thelia\Api\Resource\AiTierAssignment;
use Thelia\Api\Resource\AiUsage;
use Thelia\Api\Resource\AiUsageSetting;
use Thelia\Api\Resource\Attribute;
use Thelia\Api\Resource\AttributeAv;
use Thelia\Api\Resource\AttributeCombination;
use Thelia\Api\Resource\AttributeTemplate;
use Thelia\Api\Resource\Brand;
use Thelia\Api\Resource\BrandDocument;
use Thelia\Api\Resource\BrandImage;
use Thelia\Api\Resource\Cart;
use Thelia\Api\Resource\CartAddress;
use Thelia\Api\Resource\CartItem;
use Thelia\Api\Resource\CatalogPriceRule;
use Thelia\Api\Resource\CatalogRestriction;
use Thelia\Api\Resource\Category;
use Thelia\Api\Resource\CategoryDocument;
use Thelia\Api\Resource\CategoryImage;
use Thelia\Api\Resource\Company;
use Thelia\Api\Resource\CompanyCustomer;
use Thelia\Api\Resource\CompanyRole;
use Thelia\Api\Resource\Config;
use Thelia\Api\Resource\Content;
use Thelia\Api\Resource\ContentDocument;
use Thelia\Api\Resource\ContentFolder;
use Thelia\Api\Resource\ContentImage;
use Thelia\Api\Resource\Country;
use Thelia\Api\Resource\Currency;
use Thelia\Api\Resource\Customer;
use Thelia\Api\Resource\CustomerGroup;
use Thelia\Api\Resource\CustomerGroupProductPrice;
use Thelia\Api\Resource\CustomerPaymentMethod;
use Thelia\Api\Resource\CustomerTitle;
use Thelia\Api\Resource\DestinationRestriction;
use Thelia\Api\Resource\DestinationRestrictionCountry;
use Thelia\Api\Resource\Feature;
use Thelia\Api\Resource\FeatureAv;
use Thelia\Api\Resource\FeatureProduct;
use Thelia\Api\Resource\FeatureTemplate;
use Thelia\Api\Resource\Folder;
use Thelia\Api\Resource\FolderDocument;
use Thelia\Api\Resource\FolderImage;
use Thelia\Api\Resource\Lang;
use Thelia\Api\Resource\Module;
use Thelia\Api\Resource\ModuleConfig;
use Thelia\Api\Resource\ModuleImage;
use Thelia\Api\Resource\NewsLetter;
use Thelia\Api\Resource\Order;
use Thelia\Api\Resource\OrderAddress;
use Thelia\Api\Resource\OrderCoupon;
use Thelia\Api\Resource\OrderHistory;
use Thelia\Api\Resource\OrderPaymentCapture;
use Thelia\Api\Resource\OrderPaymentPart;
use Thelia\Api\Resource\OrderPaymentSummary;
use Thelia\Api\Resource\OrderPaymentTransaction;
use Thelia\Api\Resource\OrderProduct;
use Thelia\Api\Resource\OrderProductTax;
use Thelia\Api\Resource\OrderReturn;
use Thelia\Api\Resource\OrderReturnLine;
use Thelia\Api\Resource\OrderReturnReason;
use Thelia\Api\Resource\OrderReturnStatus;
use Thelia\Api\Resource\OrderShipment;
use Thelia\Api\Resource\OrderShipmentItem;
use Thelia\Api\Resource\OrderStatus;
use Thelia\Api\Resource\PriceList;
use Thelia\Api\Resource\PriceListAssignment;
use Thelia\Api\Resource\PriceListItem;
use Thelia\Api\Resource\Product;
use Thelia\Api\Resource\ProductAssociatedContent;
use Thelia\Api\Resource\ProductAssociation;
use Thelia\Api\Resource\ProductAssociationType;
use Thelia\Api\Resource\ProductBundleItem;
use Thelia\Api\Resource\ProductCategory;
use Thelia\Api\Resource\ProductDestinationRestriction;
use Thelia\Api\Resource\ProductDocument;
use Thelia\Api\Resource\ProductExcludedDeliveryModule;
use Thelia\Api\Resource\ProductImage;
use Thelia\Api\Resource\ProductPrice;
use Thelia\Api\Resource\ProductSaleElements;
use Thelia\Api\Resource\ProductSaleElementsProductImage;
use Thelia\Api\Resource\ProductSaleElementsProductVideo;
use Thelia\Api\Resource\ProductSaleElementsSupplier;
use Thelia\Api\Resource\ProductVideo;
use Thelia\Api\Resource\Quote;
use Thelia\Api\Resource\QuoteItem;
use Thelia\Api\Resource\QuoteRevision;
use Thelia\Api\Resource\ReplenishmentLine;
use Thelia\Api\Resource\Sale;
use Thelia\Api\Resource\SaleUnit;
use Thelia\Api\Resource\SaleUnitConfig;
use Thelia\Api\Resource\SaleUnitModuleConfig;
use Thelia\Api\Resource\SaleUnitProductPrice;
use Thelia\Api\Resource\SaleUnitProductSaleElements;
use Thelia\Api\Resource\State;
use Thelia\Api\Resource\Subscription;
use Thelia\Api\Resource\SubscriptionPlan;
use Thelia\Api\Resource\Supplier;
use Thelia\Api\Resource\SupplierClosure;
use Thelia\Api\Resource\SupplierContact;
use Thelia\Api\Resource\SupplierOrder;
use Thelia\Api\Resource\SupplierOrderLine;
use Thelia\Api\Resource\Tag;
use Thelia\Api\Resource\TagElement;
use Thelia\Api\Resource\Tax;
use Thelia\Api\Resource\TaxRule;
use Thelia\Api\Resource\TaxRuleCountry;
use Thelia\Api\Resource\Template;
use Thelia\Api\Resource\WebhookDelivery;
use Thelia\Api\Resource\WebhookSubscription;
use Thelia\Core\Security\Resource\AdminResources;

/**
 * Tells which AdminResources code guards an API resource exposed under /api/admin.
 *
 * Every resource is mapped to the code the back-office already checks for the same
 * data, so a profile keeps the exact same reach through the API and through the
 * admin screens. A resource missing from the map is refused to every admin but the
 * superadministrator; a module declares its own resources by appending to the
 * "thelia.api.admin_resources" container parameter.
 */
final readonly class AdminApiResourcePermissions
{
    private const string NEWSLETTER = 'admin.newsletter';

    private const array CORE_RESOURCES = [
        Address::class => AdminResources::ADDRESS,
        Attribute::class => AdminResources::ATTRIBUTE,
        AttributeAv::class => AdminResources::ATTRIBUTE,
        AttributeCombination::class => AdminResources::PRODUCT,
        AttributeTemplate::class => AdminResources::TEMPLATE,
        Brand::class => AdminResources::BRAND,
        BrandDocument::class => AdminResources::BRAND,
        BrandImage::class => AdminResources::BRAND,
        Cart::class => AdminResources::ORDER,
        CartAddress::class => AdminResources::ORDER,
        CartItem::class => AdminResources::ORDER,
        Category::class => AdminResources::CATEGORY,
        CategoryDocument::class => AdminResources::CATEGORY,
        CategoryImage::class => AdminResources::CATEGORY,
        // A company, the buyers it holds and the roles they hold: one right, the one that opens the company screens.
        Company::class => AdminResources::COMPANY,
        CompanyCustomer::class => AdminResources::COMPANY,
        CompanyRole::class => AdminResources::COMPANY,
        Config::class => AdminResources::CONFIG,
        Content::class => AdminResources::CONTENT,
        ContentDocument::class => AdminResources::CONTENT,
        ContentFolder::class => AdminResources::CONTENT,
        ContentImage::class => AdminResources::CONTENT,
        Country::class => AdminResources::COUNTRY,
        Currency::class => AdminResources::CURRENCY,
        Customer::class => AdminResources::CUSTOMER,
        // The prices of a group answer to the group code: they are part of what the group is.
        CustomerGroup::class => AdminResources::CUSTOMER_GROUP,
        CustomerGroupProductPrice::class => AdminResources::CUSTOMER_GROUP,
        CustomerPaymentMethod::class => AdminResources::CUSTOMER_PAYMENT_METHOD,
        Subscription::class => AdminResources::SUBSCRIPTION,
        SupplierOrder::class => AdminResources::SUPPLIER_ORDER,
        SupplierOrderLine::class => AdminResources::SUPPLIER_ORDER,
        // What to order again answers to the supplier orders it creates.
        ReplenishmentLine::class => AdminResources::SUPPLIER_ORDER,
        SubscriptionPlan::class => AdminResources::SUBSCRIPTION,
        // A supplier, its contacts, its closures and its links: the right on the suppliers. The price of a
        // link needs the right on the purchase prices on top of it (PurchasePriceVoter).
        Supplier::class => AdminResources::SUPPLIER,
        SupplierClosure::class => AdminResources::SUPPLIER,
        SupplierContact::class => AdminResources::SUPPLIER,
        ProductSaleElementsSupplier::class => AdminResources::SUPPLIER,
        CustomerTitle::class => AdminResources::TITLE,
        Feature::class => AdminResources::FEATURE,
        FeatureAv::class => AdminResources::FEATURE,
        FeatureProduct::class => AdminResources::PRODUCT,
        FeatureTemplate::class => AdminResources::TEMPLATE,
        Folder::class => AdminResources::FOLDER,
        FolderDocument::class => AdminResources::FOLDER,
        FolderImage::class => AdminResources::FOLDER,
        Lang::class => AdminResources::LANGUAGE,
        Module::class => AdminResources::MODULE,
        ModuleConfig::class => AdminResources::MODULE,
        ModuleImage::class => AdminResources::MODULE,
        // Its own right, as the newsletter screen, which the back office names itself.
        NewsLetter::class => self::NEWSLETTER,
        Order::class => AdminResources::ORDER,
        OrderAddress::class => AdminResources::ORDER,
        OrderCoupon::class => AdminResources::ORDER,
        OrderHistory::class => AdminResources::ORDER,
        OrderPaymentTransaction::class => AdminResources::ORDER,
        OrderPaymentSummary::class => AdminResources::ORDER,
        // Taking money is not editing the order: the capture answers to its own right.
        OrderPaymentCapture::class => AdminResources::ORDER_PAYMENT_CAPTURE,
        OrderProduct::class => AdminResources::ORDER,
        OrderProductTax::class => AdminResources::ORDER,
        OrderStatus::class => AdminResources::ORDER_STATUS,
        OrderShipment::class => AdminResources::ORDER,
        OrderShipmentItem::class => AdminResources::ORDER,
        OrderPaymentPart::class => AdminResources::ORDER,
        OrderReturn::class => AdminResources::ORDER_RETURN,
        OrderReturnLine::class => AdminResources::ORDER_RETURN,
        OrderReturnStatus::class => AdminResources::ORDER_RETURN,
        OrderReturnReason::class => AdminResources::ORDER_RETURN_REASON,
        // The negotiated prices and the assortments of the customers: one resource, one right.
        PriceList::class => AdminResources::PRICING,
        PriceListAssignment::class => AdminResources::PRICING,
        PriceListItem::class => AdminResources::PRICING,
        CatalogRestriction::class => AdminResources::PRICING,
        Product::class => AdminResources::PRODUCT,
        ProductAssociatedContent::class => AdminResources::PRODUCT,
        ProductAssociation::class => AdminResources::PRODUCT,
        ProductAssociationType::class => AdminResources::CONFIG,
        ProductCategory::class => AdminResources::PRODUCT,
        ProductDocument::class => AdminResources::PRODUCT,
        ProductDestinationRestriction::class => AdminResources::PRODUCT,
        ProductExcludedDeliveryModule::class => AdminResources::PRODUCT,
        ProductImage::class => AdminResources::PRODUCT,
        ProductPrice::class => AdminResources::PRODUCT,
        ProductBundleItem::class => AdminResources::PRODUCT,
        ProductSaleElements::class => AdminResources::PRODUCT,
        ProductSaleElementsProductImage::class => AdminResources::PRODUCT,
        ProductSaleElementsProductVideo::class => AdminResources::PRODUCT,
        ProductVideo::class => AdminResources::PRODUCT,
        // A quote, its revisions and their lines: one right, the one that opens the quote screens.
        Quote::class => AdminResources::QUOTE,
        QuoteItem::class => AdminResources::QUOTE,
        QuoteRevision::class => AdminResources::QUOTE,
        Sale::class => AdminResources::SALES,
        CatalogPriceRule::class => AdminResources::CATALOG_PRICE_RULE,
        SaleUnit::class => AdminResources::SALE_UNIT,
        // The store settings of a unit (e-mails, legal identity): the national ones answer to CONFIG.
        SaleUnitConfig::class => AdminResources::CONFIG,
        // The settings of a module, a unit's own as the national ones.
        SaleUnitModuleConfig::class => AdminResources::MODULE,
        SaleUnitProductPrice::class => AdminResources::SALE_UNIT,
        SaleUnitProductSaleElements::class => AdminResources::SALE_UNIT,
        DestinationRestriction::class => AdminResources::DESTINATION_RESTRICTION,
        DestinationRestrictionCountry::class => AdminResources::DESTINATION_RESTRICTION,
        State::class => AdminResources::STATE,
        Tag::class => AdminResources::TAG,
        // Attaching a tag to a customer is editing that customer, so the
        // attachment answers to the customer code rather than to the tag one:
        // a profile allowed to manage the tag vocabulary is not thereby allowed
        // to read who carries what. The day another object becomes taggable this
        // single mapping stops being enough and has to split by element key.
        TagElement::class => AdminResources::CUSTOMER,
        Tax::class => AdminResources::TAX,
        TaxRule::class => AdminResources::TAX,
        TaxRuleCountry::class => AdminResources::TAX,
        Template::class => AdminResources::TEMPLATE,
        AiConnection::class => AdminResources::AI,
        AiConsumption::class => AdminResources::AI,
        AiModel::class => AdminResources::AI,
        AiTierAssignment::class => AdminResources::AI,
        AiUsage::class => AdminResources::AI,
        AiUsageSetting::class => AdminResources::AI,
        WebhookDelivery::class => AdminResources::WEBHOOK,
        WebhookSubscription::class => AdminResources::WEBHOOK,
    ];

    /**
     * What an order sold and what it costs: read with the order, changed with the right the edition
     * screen asks for, whether a row is added, changed or removed.
     */
    private const array EDITED_WITH = [
        OrderCoupon::class => AdminResources::ORDER_EDIT,
        OrderProduct::class => AdminResources::ORDER_EDIT,
        OrderProductTax::class => AdminResources::ORDER_EDIT,
    ];

    /** @var array<class-string, string> */
    private array $resources;

    /**
     * @param array<class-string, string> $moduleResources
     */
    public function __construct(
        #[Autowire(param: 'thelia.api.admin_resources')]
        array $moduleResources = [],
    ) {
        $this->resources = array_merge(self::CORE_RESOURCES, $moduleResources);
    }

    public function resolve(?string $resourceClass): ?string
    {
        if (null === $resourceClass) {
            return null;
        }

        return $this->resources[$resourceClass] ?? null;
    }

    /**
     * The right a write asks for in place of the one that opens the resource, or null when it is the
     * same. It is always asked for in UPDATE.
     */
    public function resolveEdition(string $resourceClass): ?string
    {
        // A module that declared the resource itself keeps its own choice.
        return $this->resources[$resourceClass] === (self::CORE_RESOURCES[$resourceClass] ?? null)
            ? self::EDITED_WITH[$resourceClass] ?? null
            : null;
    }
}
