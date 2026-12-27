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

namespace Thelia\Core\Event;

/**
 * This class contains all Thelia events identifiers used by Thelia Core.
 *
 * @author Manuel Raynaud <manu@raynaud.io>
 */
final class TheliaEvents
{
    // -- CORE EVENTS ---------------------------------------------------------
    /** sent at the beginning. */
    public const string BOOT = 'thelia.boot';

    /** Kernel View Check Handle. */
    public const string VIEW_CHECK = 'thelia.view_check';

    // -- END CORE EVENTS ---------------------------------------------------------
    // -- ADDRESS EVENTS ---------------------------------------------------------

    /** sent for address creation. */
    public const string ADDRESS_CREATE = 'action.createAddress';

    public const string ADDRESS_UPDATE = 'action.updateAddress';
    public const string ADDRESS_DELETE = 'action.deleteAddress';

    /** sent when an address is tag as default. */
    public const string ADDRESS_DEFAULT = 'action.defaultAddress';

    // -- END ADDRESS EVENTS ---------------------------------------------------------

    // -- ADMIN EVENTS ---------------------------------------------------------
    /** Sent before the logout of the administrator. */
    public const string ADMIN_LOGOUT = 'action.admin_logout';

    /** Sent once the administrator is successfully logged in. */
    public const string ADMIN_LOGIN = 'action.admin_login';

    // -- END ADMIN EVENTS --------------------------------------------------------

    // -- AREA EVENTS ---------------------------------------------------------

    public const string AREA_CREATE = 'action.createArea';
    public const string AREA_UPDATE = 'action.updateArea';
    public const string AREA_DELETE = 'action.deleteArea';
    public const string AREA_REMOVE_COUNTRY = 'action.area.removeCountry';
    public const string AREA_POSTAGE_UPDATE = 'action.area.postageUpdate';
    public const string AREA_ADD_COUNTRY = 'action.area.addCountry';

    // -- END AREA EVENTS ---------------------------------------------------------

    // -- CATEGORIES EVENTS -----------------------------------------------

    public const string CATEGORY_CREATE = 'action.createCategory';
    public const string CATEGORY_UPDATE = 'action.updateCategory';
    public const string CATEGORY_DELETE = 'action.deleteCategory';
    public const string CATEGORY_TOGGLE_VISIBILITY = 'action.toggleCategoryVisibility';
    public const string CATEGORY_UPDATE_POSITION = 'action.updateCategoryPosition';
    public const string CATEGORY_ADD_CONTENT = 'action.categoryAddContent';
    public const string CATEGORY_REMOVE_CONTENT = 'action.categoryRemoveContent';
    public const string CATEGORY_UPDATE_SEO = 'action.updateCategorySeo';
    public const string VIEW_CATEGORY_ID_NOT_VISIBLE = 'action.viewCategoryIdNotVisible';

    // -- END CATEGORIES EVENTS -----------------------------------------------

    // -- CONTENT EVENTS -----------------------------------------------

    public const string CONTENT_CREATE = 'action.createContent';
    public const string CONTENT_UPDATE = 'action.updateContent';
    public const string CONTENT_DELETE = 'action.deleteContent';
    public const string CONTENT_TOGGLE_VISIBILITY = 'action.toggleContentVisibility';
    public const string CONTENT_UPDATE_POSITION = 'action.updateContentPosition';
    public const string CONTENT_UPDATE_SEO = 'action.updateContentSeo';
    public const string CONTENT_ADD_FOLDER = 'action.contentAddFolder';
    public const string CONTENT_REMOVE_FOLDER = 'action.contentRemoveFolder';
    /** Publish, schedule, cancel or take offline a content ({@see Content\ContentUpdatePublicationEvent}). */
    public const string CONTENT_UPDATE_PUBLICATION = 'action.updateContentPublication';
    public const string VIEW_CONTENT_ID_NOT_VISIBLE = 'action.viewContentIdNotVisible';

    // -- END CONTENT EVENTS ---------------------------------------------------------

    // -- COUNTRY EVENTS -----------------------------------------------

    public const string COUNTRY_CREATE = 'action.state.create';
    public const string COUNTRY_UPDATE = 'action.state.update';
    public const string COUNTRY_DELETE = 'action.state.delete';
    public const string COUNTRY_TOGGLE_DEFAULT = 'action.toggleCountryDefault';
    public const string COUNTRY_TOGGLE_VISIBILITY = 'action.state.toggleVisibility';

    // -- END COUNTRY EVENTS ---------------------------------------------------------

    // -- STATE EVENTS -----------------------------------------------

    public const string STATE_CREATE = 'action.createState';
    public const string STATE_UPDATE = 'action.updateState';
    public const string STATE_DELETE = 'action.deleteState';
    public const string STATE_TOGGLE_VISIBILITY = 'action.toggleCountryVisibility';

    // -- END STATE EVENTS ---------------------------------------------------------

    // -- CUSTOMER EVENTS ---------------------------------------------------------
    /** Sent before the logout of the customer. */
    public const string CUSTOMER_LOGOUT = 'action.customer_logout';

    /** Sent once the customer is successfully logged in. */
    public const string CUSTOMER_LOGIN = 'action.customer_login';

    /** sent on customer account creation. */
    public const string CUSTOMER_CREATEACCOUNT = 'action.createCustomer';

    /** sent on customer account simple creation. */
    public const string CREATE_CUSTOMER_MINIMAL = 'action.create.customer.minimal';

    /** Sent to open the passwordless account that carries an order placed without one. */
    public const string CUSTOMER_GUEST_CREATE = 'action.create.customer.guest';

    /**
     * Sent once a customer is moved to another group and the move is written:
     * {@see Customer\CustomerGroupChangedEvent}. Never raised for a
     * customer created in a group, nor for a move to the group the customer is already in.
     */
    public const string CUSTOMER_GROUP_CHANGED = 'action.customer.groupChanged';

    /** sent on customer account update. */
    public const string CUSTOMER_UPDATEACCOUNT = 'action.updateCustomer';

    /** sent on customer account update profile. */
    public const string CUSTOMER_UPDATEPROFILE = 'action.updateProfileCustomer';

    /** sent on customer removal. */
    public const string CUSTOMER_DELETEACCOUNT = 'action.deleteCustomer';

    /**
     * Sent to erase the identifying data of a customer while keeping the
     * accounting record of the orders, which cannot be deleted.
     */
    public const string CUSTOMER_ANONYMIZE = 'action.anonymizeCustomer';

    /** Sent to collect everything the shop knows about one customer. */
    public const string CUSTOMER_PERSONAL_DATA_EXPORT = 'action.exportCustomerPersonalData';

    /**
     * Sent once a stored payment method is recorded, after the commit of the service's
     * transaction, which is only a nested one when the caller holds its own. Not sent when
     * a registration only refreshes the label or the expiry of a method already stored.
     */
    public const string CUSTOMER_PAYMENT_METHOD_CREATE = 'action.customer.paymentMethod.create';

    /** Sent once a stored payment method is dropped, on the same terms. */
    public const string CUSTOMER_PAYMENT_METHOD_DELETE = 'action.customer.paymentMethod.delete';

    /** Sent when a customer asks to be mailed a link to choose a new password. */
    public const string LOST_PASSWORD = 'action.lostPassword';

    /** Sent when a customer comes back with a password reset link and a new password. */
    public const string CUSTOMER_RESET_PASSWORD = 'action.customer.resetPassword';

    /** Send the account ccreation confirmation email. */
    public const string SEND_ACCOUNT_CONFIRMATION_EMAIL = 'action.customer.sendAccountConfirmationEmail';

    // -- END CUSTOMER EVENTS ---------------------------------------------------------

    // -- COMPANY EVENTS -----------------------------------------------

    /** Sent once a company is created ({@see \Thelia\Domain\Company\Event\CompanyEvent}), after its transaction. */
    public const string COMPANY_CREATE = 'action.company.create';

    /** Sent once the details of a company are written, on the same terms. */
    public const string COMPANY_UPDATE = 'action.company.update';

    /** Sent once a company is suspended: it keeps its buyers and its history, and places no order. */
    public const string COMPANY_SUSPEND = 'action.company.suspend';

    /** Sent once a suspended company is active again. */
    public const string COMPANY_REACTIVATE = 'action.company.reactivate';

    /** Sent once a company is deleted: the model it carries no longer exists in the database. */
    public const string COMPANY_DELETE = 'action.company.delete';

    /** Sent once a customer is a buyer of a company ({@see \Thelia\Domain\Company\Event\CompanyCustomerEvent}). */
    public const string COMPANY_CUSTOMER_ATTACH = 'action.company.customer.attach';

    /** Sent once a buyer left a company and the shared addresses they created were handed over ({@see \Thelia\Domain\Company\Event\CompanyCustomerDetachedEvent}). */
    public const string COMPANY_CUSTOMER_DETACH = 'action.company.customer.detach';

    /** Sent once a buyer holds another role ({@see \Thelia\Domain\Company\Event\CompanyCustomerRoleChangedEvent}). */
    public const string COMPANY_CUSTOMER_CHANGE_ROLE = 'action.company.customer.changeRole';

    /** Sent once the limits of a buyer are written ({@see \Thelia\Domain\Company\Event\CompanyCustomerEvent}). */
    public const string COMPANY_CUSTOMER_CHANGE_LIMITS = 'action.company.customer.changeLimits';

    // -- END COMPANY EVENTS ---------------------------------------------------------

    // -- CREDIT EVENTS -----------------------------------------------

    /** Sent once a customer is blocked from paying on account ({@see \Thelia\Domain\Credit\Event\CreditAccountEvent}), after the write. */
    public const string CREDIT_ACCOUNT_BLOCK = 'action.credit.account.block';

    /** Sent once a customer blocked from paying on account is unblocked. */
    public const string CREDIT_ACCOUNT_UNBLOCK = 'action.credit.account.unblock';

    /** Sent once a one-off overrun of the credit limit is granted to a customer, until a date. */
    public const string CREDIT_ACCOUNT_OVERRIDE_GRANT = 'action.credit.account.overrideGrant';

    /** Sent once the one-off overrun of a customer is withdrawn before its date. */
    public const string CREDIT_ACCOUNT_OVERRIDE_REVOKE = 'action.credit.account.overrideRevoke';

    /** Sent once a settlement of an order is recorded ({@see \Thelia\Domain\Credit\Event\SettlementEvent}), after its transaction. */
    public const string CREDIT_SETTLEMENT_RECORD = 'action.credit.settlement.record';

    /** Sent once a settlement of an order is cancelled, on the same terms. */
    public const string CREDIT_SETTLEMENT_CANCEL = 'action.credit.settlement.cancel';

    // -- END CREDIT EVENTS ---------------------------------------------------------

    // -- ORDER APPROVAL EVENTS -----------------------------------------------

    /** Sent once the cart of a buyer is frozen in an approval request, after its transaction ({@see \Thelia\Domain\OrderApproval\Event\OrderApprovalRequestEvent}). */
    public const string ORDER_APPROVAL_CREATE = 'action.order_approval.create';

    /** Sent once an approver, or an administrator in their place, accepted or rejected a request, on the same terms. */
    public const string ORDER_APPROVAL_DECIDE = 'action.order_approval.decide';

    /** Sent once a request expired, or was closed by the shop, on the same terms. */
    public const string ORDER_APPROVAL_CLOSE = 'action.order_approval.close';

    // -- END ORDER APPROVAL EVENTS ---------------------------------------------------

    // -- FOLDER EVENTS -----------------------------------------------

    public const string FOLDER_CREATE = 'action.createFolder';
    public const string FOLDER_UPDATE = 'action.updateFolder';
    public const string FOLDER_DELETE = 'action.deleteFolder';
    public const string FOLDER_TOGGLE_VISIBILITY = 'action.toggleFolderVisibility';
    public const string FOLDER_UPDATE_POSITION = 'action.updateFolderPosition';
    public const string FOLDER_UPDATE_SEO = 'action.updateFolderSeo';
    /** Publish, schedule, cancel or take offline a folder ({@see Folder\FolderUpdatePublicationEvent}). */
    public const string FOLDER_UPDATE_PUBLICATION = 'action.updateFolderPublication';
    public const string VIEW_FOLDER_ID_NOT_VISIBLE = 'action.viewFolderIdNotVisible';

    // -- END FOLDER EVENTS ---------------------------------------------------------

    // -- PRODUCT EVENTS -----------------------------------------------

    public const string PRODUCT_CREATE = 'action.createProduct';
    public const string PRODUCT_UPDATE = 'action.updateProduct';
    public const string PRODUCT_DELETE = 'action.deleteProduct';
    public const string PRODUCT_TOGGLE_VISIBILITY = 'action.toggleProductVisibility';
    public const string PRODUCT_UPDATE_POSITION = 'action.updateProductPosition';
    public const string PRODUCT_UPDATE_SEO = 'action.updateProductSeo';
    public const string PRODUCT_ADD_CONTENT = 'action.productAddContent';
    public const string PRODUCT_REMOVE_CONTENT = 'action.productRemoveContent';

    /**
     * A carrier the product cannot travel with: the product refuses it, whatever the address.
     */
    public const string PRODUCT_EXCLUDE_DELIVERY_MODULE = 'action.productExcludeDeliveryModule';
    public const string PRODUCT_ALLOW_DELIVERY_MODULE = 'action.productAllowDeliveryModule';
    /**
     * The components of a product bundle: ProductBundleItemEvent for the first three,
     * ProductBundleItemPositionEvent for the position.
     */
    public const string PRODUCT_BUNDLE_ITEM_ADD = 'action.productBundleItemAdd';
    public const string PRODUCT_BUNDLE_ITEM_UPDATE = 'action.productBundleItemUpdate';
    public const string PRODUCT_BUNDLE_ITEM_DELETE = 'action.productBundleItemDelete';
    public const string PRODUCT_BUNDLE_ITEM_UPDATE_POSITION = 'action.productBundleItemUpdatePosition';
    public const string PRODUCT_UPDATE_CONTENT_POSITION = 'action.updateProductContentPosition';
    public const string PRODUCT_ADD_PRODUCT_SALE_ELEMENT = 'action.addProductSaleElement';
    public const string PRODUCT_DELETE_PRODUCT_SALE_ELEMENT = 'action.deleteProductSaleElement';
    public const string PRODUCT_UPDATE_PRODUCT_SALE_ELEMENT = 'action.updateProductSaleElement';

    public const string PRODUCT_PRODUCT_SALE_ELEMENT_TOGGLE_VISIBILITY = 'action.toggleProductSaleElementVisibility';
    public const string PRODUCT_PRODUCT_SALE_ELEMENT_UPDATE_POSITION = 'action.updateProductSaleElementPosition';

    /** The physical stock of sale elements changed (dispatched after the commit): StockLevelChangedEvent. */
    public const string PRODUCT_SALE_ELEMENTS_STOCK_CHANGED = 'thelia.pse.stock_changed';

    /**
     * The own stock of sale units changed (dispatched after the commit): SaleUnitStockChangedEvent, each
     * change naming its sale unit. The national counter of a sale element is told on
     * PRODUCT_SALE_ELEMENTS_STOCK_CHANGED only.
     */
    public const string SALE_UNIT_STOCK_CHANGED = 'thelia.sale_unit.stock_changed';

    /**
     * A sale element, or the own stock of a sale unit for it, went from above its low stock threshold to
     * at or under it: LowStockReachedEvent.
     */
    public const string PRODUCT_SALE_ELEMENTS_LOW_STOCK_REACHED = 'thelia.pse.low_stock_reached';

    /** A cart started to hold the stock of some of its lines (dispatched after the commit): StockReservedEvent. */
    public const string STOCK_RESERVED = 'thelia.pse.stock_reserved';

    /** A cart stopped holding the stock of some of its lines (dispatched after the commit): StockReleasedEvent. */
    public const string STOCK_RELEASED = 'thelia.pse.stock_released';
    public const string PRODUCT_COMBINATION_GENERATION = 'action.productCombinationGeneration';
    public const string PRODUCT_SET_TEMPLATE = 'action.productSetTemplate';
    public const string PRODUCT_ADD_ACCESSORY = 'action.productAddProductAccessory';
    public const string PRODUCT_REMOVE_ACCESSORY = 'action.productRemoveProductAccessory';
    public const string PRODUCT_UPDATE_ACCESSORY_POSITION = 'action.updateProductAccessoryPosition';
    public const string PRODUCT_ADD_ASSOCIATION = 'action.productAddProductAssociation';
    public const string PRODUCT_REMOVE_ASSOCIATION = 'action.productRemoveProductAssociation';
    public const string PRODUCT_UPDATE_ASSOCIATION_POSITION = 'action.updateProductAssociationPosition';
    public const string PRODUCT_FEATURE_UPDATE_VALUE = 'action.updateProductFeatureValue';
    public const string PRODUCT_FEATURE_DELETE_VALUE = 'action.deleteProductFeatureValue';
    public const string PRODUCT_ADD_CATEGORY = 'action.addProductCategory';
    public const string PRODUCT_REMOVE_CATEGORY = 'action.deleteProductCategory';
    public const string VIRTUAL_PRODUCT_ORDER_HANDLE = 'action.virtualProduct.handleOrder';
    public const string VIRTUAL_PRODUCT_ORDER_DOWNLOAD_RESPONSE = 'action.virtualProduct.downloadResponse';
    public const string VIEW_PRODUCT_ID_NOT_VISIBLE = 'action.viewProductIdNotVisible';

    // -- END PRODUCT EVENTS ---------------------------------------------------------

    // -- CLONE EVENTS ------------------------------------------------------------

    public const string PRODUCT_CLONE = 'action.cloneProduct';
    public const string FILE_CLONE = 'action.cloneFile';
    public const string PSE_CLONE = 'action.clonePSE';

    // -- END CLONE EVENTS ------------------------------------------------------------

    // -- SHIPPING ZONE MANAGEMENT

    public const string SHIPPING_ZONE_ADD_AREA = 'action.shippingZone.addArea';
    public const string SHIPPING_ZONE_REMOVE_AREA = 'action.shippingZone.removeArea';

    // -- END SHIPPING ZONE MANAGEMENT

    /** Persist a cart */
    public const string CART_PERSIST = 'cart.persist';

    /** Restore a current cart in the session, either by reloading it from the database, or creating a new one */
    public const string CART_RESTORE_CURRENT = 'cart.restore.current';

    /** Create a new, empty cart in the session, and attach it to the current customer, if any. */
    public const string CART_CREATE_NEW = 'cart.create.new';

    /**
     * sent when a new existing cat id duplicated. This append when current customer is different from current cart
     * The old cart is already deleted from the database when this event is dispatched.
     */
    public const string CART_DUPLICATE = 'cart.duplicate';

    /** Sent when the cart is duplicated, but not yet deleted from the database. */
    public const string CART_DUPLICATED = 'cart.duplicated';

    /** Sent when a cart item is duplicated. */
    public const string CART_ITEM_DUPLICATE = 'cart.item.duplicate';

    /**
     * Sent each time the session hands its cart out (CartEvent): the cart follows the
     * sale unit the visitor buys from, and is checked again when that unit changed.
     */
    public const string CART_FOLLOW_SALE_UNIT = 'cart.follow.saleUnit';

    /**
     * Sent once a cart has been checked against a new sale unit (CartSaleUnitSwitchedEvent):
     * the lines removed, the quantities reduced and the prices changed.
     */
    public const string CART_SALE_UNIT_SWITCHED = 'cart.saleUnit.switched';

    /**
     * Sent (CartEvent) once the lines of a cart held by a session were priced again outside of a
     * cart change (a customer group moved them at the payment): what depends on the total of the
     * cart, the discount of the coupons, is priced on the new lines.
     */
    public const string CART_LINES_REPRICED = 'cart.lines.repriced';

    /**
     * Sent (CartEvent) once lines were taken out of a cart that a session now holds, outside of
     * any cart event: a cart found again by its cookie that holds products its visitor no longer
     * sees. What depends on the lines (the discount of the coupons and the lines they offer, the
     * postage) is priced on what is left. Sent once the cart is the session's, never while it is
     * being restored: the listeners read the session cart.
     */
    public const string CART_LINES_REMOVED = 'cart.lines.removed';

    /**
     * Sent when a line of a cart read back (restored, checked before the checkout, moved
     * to another sale unit) no longer met the quantity rules of its combination and was
     * brought down or removed (CartItemQuantityAdjustedEvent).
     */
    public const string CART_ITEM_QUANTITY_ADJUSTED = 'cart.item.quantityAdjusted';

    /** sent when a new item is added to current cart. */
    public const string AFTER_CARTADDITEM = 'cart.after.addItem';

    /** sent for searching an item in the cart. */
    public const string CART_FINDITEM = 'cart.findItem';

    /** sent when a cart item is modify. */
    public const string AFTER_CARTUPDATEITEM = 'cart.updateItem';

    /** sent for addArticle action. */
    public const string CART_ADDITEM = 'action.addArticle';

    /** sent on modify article action. */
    public const string CART_UPDATEITEM = 'action.updateArticle';

    public const string CART_DELETEITEM = 'action.deleteArticle';
    public const string CART_CLEAR = 'action.clear';

    /** before inserting a cart item in database */
    public const string CART_ITEM_CREATE_BEFORE = 'action.cart.item.create.before';

    /** before updating a cart item in database */
    public const string CART_ITEM_UPDATE_BEFORE = 'action.cart.item.update.before';

    /** Cart delivery part event */
    public const string CART_SET_DELIVERY_ADDRESS = 'action.cart.setDeliveryAddress';
    public const string CART_SET_DELIVERY_ADDRESS_MANUAL = 'action.cart.setDeliveryAddressManual';
    public const string CART_SET_DELIVERY_MODULE = 'action.cart.setDeliveryModule';
    public const string CART_SET_POSTAGE = 'action.cart.setPostage';
    public const string CART_SET_INVOICE_ADDRESS = 'action.cart.setInvoiceAddress';
    public const string CART_SET_INVOICE_ADDRESS_MANUAL = 'action.cart.setInvoiceAddressManual';
    public const string CART_SET_PAYMENT_MODULE = 'action.cart.setPaymentModule';

    /** Order linked event. */
    public const string ORDER_SET_DELIVERY_ADDRESS = 'action.order.setDeliveryAddress';

    public const string ORDER_SET_DELIVERY_MODULE = 'action.order.setDeliveryModule';
    /** @deprecated Use CART_SET_POSTAGE  */
    public const string ORDER_SET_POSTAGE = 'action.order.setPostage';
    public const string ORDER_SET_INVOICE_ADDRESS = 'action.order.setInvoiceAddress';
    public const string ORDER_SET_PAYMENT_MODULE = 'action.order.setPaymentModule';
    public const string ORDER_PAY = 'action.order.pay';
    public const string ORDER_PAY_GET_TOTAL = 'action.order.pay.getTotal';
    /**
     * Asked before the core pays an order the discount leaves nothing to pay, in place of its
     * payment module: a module with a reason to have the payment module charge it all the same
     * (a card authorised for nothing, a subscription) refuses it. Carries an
     * {@see Order\OrderNothingToPayEvent}.
     */
    public const string ORDER_NOTHING_TO_PAY = 'action.order.pay.nothingToPay';
    public const string ORDER_BEFORE_PAYMENT = 'action.order.beforePayment';
    public const string ORDER_CART_CLEAR = 'action.order.cartClear';
    public const string ORDER_CREATE_MANUAL = 'action.order.createManual';
    public const string ORDER_UPDATE_STATUS = 'action.order.updateStatus';
    public const string ORDER_BEFORE_EDIT = 'action.order.beforeEdit';
    public const string ORDER_AFTER_EDIT = 'action.order.afterEdit';
    public const string ORDER_GET_STOCK_UPDATE_OPERATION_ON_ORDER_STATUS_CHANGE = 'action.order.getStockUpdateOperationOnOrderStatusChange';
    public const string ORDER_SEND_CONFIRMATION_EMAIL = 'action.order.sendOrderConfirmationEmail';
    public const string ORDER_SEND_NOTIFICATION_EMAIL = 'action.order.sendOrderNotificationEmail';
    public const string ORDER_UPDATE_DELIVERY_REF = 'action.order.updateDeliveryRef';

    /**
     * Payment parts: a part of an order payment settled (or given back) by an instant
     * payment module. Dispatched once the change is committed, to announce it, never to
     * perform it. ORDER_PAYMENT_PART_RELEASE is dispatched only for a part its module gave
     * back: a pending part released by a cancellation took nothing and is not announced.
     * Inside a transaction the caller opened, "committed" means the nested level only.
     */
    public const string ORDER_PAYMENT_PART_SETTLE = 'action.order.paymentPart.settle';
    public const string ORDER_PAYMENT_PART_RELEASE = 'action.order.paymentPart.release';

    /**
     * Subscriptions: a subscription created, a change of its status, the charge of one of
     * its installments paid or failed. Dispatched once the change is committed, to announce
     * it, never to perform it; inside a transaction the caller opened, "committed" means the
     * nested level only.
     */
    public const string SUBSCRIPTION_CREATE = 'action.subscription.create';
    public const string SUBSCRIPTION_STATUS_CHANGE = 'action.subscription.statusChange';
    public const string SUBSCRIPTION_INSTALLMENT_PAID = 'action.subscription.installmentPaid';
    public const string SUBSCRIPTION_INSTALLMENT_FAILED = 'action.subscription.installmentFailed';

    /**
     * Shipments: a parcel, or a set of parcels leaving together, carrying part or all
     * of an order. Dispatched once the shipment is committed, to announce what
     * happened (history, e-mails, modules), never to perform it: the writer is
     * \Thelia\Domain\Shipping\Service\OrderShipmentManager.
     */
    public const string ORDER_SHIPMENT_CREATE = 'action.order.shipment.create';
    public const string ORDER_SHIPMENT_SHIP = 'action.order.shipment.ship';
    public const string ORDER_SHIPMENT_CANCEL = 'action.order.shipment.cancel';
    public const string ORDER_UPDATE_TRANSACTION_REF = 'action.order.updateTransactionRef';
    public const string ORDER_UPDATE_ADDRESS = 'action.order.updateAddress';

    /**
     * Sent once a line of the payment journal of an order is written, or a pending
     * line settled: the event carries the order and the line (OrderPaymentTransactionEvent).
     */
    public const string ORDER_PAYMENT_TRANSACTION_RECORDED = 'action.order.paymentTransactionRecorded';

    /**
     * Sent to take all or part of what an order's authorization still holds
     * (OrderPaymentCaptureEvent); the core listener asks the payment module and writes
     * the journal line.
     */
    public const string ORDER_PAYMENT_CAPTURE = 'action.order.paymentCapture';

    /**
     * Sent to record by hand the outcome of a pending line of the payment journal the
     * provider never confirmed (OrderPaymentSettlementEvent).
     */
    public const string ORDER_PAYMENT_TRANSACTION_SETTLE = 'action.order.paymentTransactionSettle';

    /**
     * Sent to give back all or part of what an order's payment collected
     * (OrderPaymentRefundEvent); the core listener asks the payment module, or records a
     * refund made outside it, and writes the journal line.
     */
    public const string ORDER_PAYMENT_REFUND = 'action.order.paymentRefund';

    /**
     * Sent once money was given back on an order (OrderRefundedEvent), through the provider
     * or recorded by hand.
     */
    public const string ORDER_REFUNDED = 'action.order.refunded';
    public const string ORDER_PRODUCT_BEFORE_CREATE = 'action.orderProduct.beforeCreate';
    public const string ORDER_PRODUCT_AFTER_CREATE = 'action.orderProduct.afterCreate';

    /** Order return (RMA) linked events. */
    public const string ORDER_RETURN_CREATE = 'action.orderReturn.create';
    public const string ORDER_RETURN_UPDATE_STATUS = 'action.orderReturn.updateStatus';
    public const string ORDER_RETURN_RECEIVE = 'action.orderReturn.receive';
    public const string ORDER_RETURN_SEND_STATUS_EMAIL = 'action.orderReturn.sendStatusEmail';

    /** Return reasons, the reference table the merchant configures. */
    public const string ORDER_RETURN_REASON_CREATE = 'action.createOrderReturnReason';
    public const string ORDER_RETURN_REASON_UPDATE = 'action.updateOrderReturnReason';
    public const string ORDER_RETURN_REASON_DELETE = 'action.deleteOrderReturnReason';
    public const string ORDER_RETURN_REASON_UPDATE_POSITION = 'action.updateOrderReturnReasonPosition';

    /** Purchase lists a customer keeps and recalls into a cart. */
    public const string PURCHASE_LIST_CREATE = 'action.purchaseList.create';
    public const string PURCHASE_LIST_UPDATE = 'action.purchaseList.update';
    public const string PURCHASE_LIST_DELETE = 'action.purchaseList.delete';

    /** Sent on image processing. */
    public const string IMAGE_PROCESS = 'action.processImage';

    /** Sent just after creating the image object from the image file. */
    public const string IMAGE_PREPROCESSING = 'action.preProcessImage';

    /** Sent just before saving the processed image object on disk. */
    public const string IMAGE_POSTPROCESSING = 'action.postProcessImage';

    /** Sent on image cache clear request. */
    public const string IMAGE_CLEAR_CACHE = 'action.clearImageCache';

    /** Save given images. */
    public const string IMAGE_SAVE = 'action.saveImages';

    /** Save given images. */
    public const string IMAGE_UPDATE = 'action.updateImages';

    public const string IMAGE_UPDATE_POSITION = 'action.updateImagePosition';
    public const string IMAGE_TOGGLE_VISIBILITY = 'action.toggleImageVisibility';

    /** Delete given image. */
    public const string IMAGE_DELETE = 'action.deleteImage';

    /** Sent on document processing. */
    public const string DOCUMENT_PROCESS = 'action.processDocument';

    /** Sent on image cache clear request. */
    public const string DOCUMENT_CLEAR_CACHE = 'action.clearDocumentCache';

    /** Save given documents. */
    public const string DOCUMENT_SAVE = 'action.saveDocument';

    /** Save given documents. */
    public const string DOCUMENT_UPDATE = 'action.updateDocument';

    public const string DOCUMENT_UPDATE_POSITION = 'action.updateDocumentPosition';
    public const string DOCUMENT_TOGGLE_VISIBILITY = 'action.toggleDocumentVisibility';

    /** Delete given document. */
    public const string DOCUMENT_DELETE = 'action.deleteDocument';

    /** Attach a video to a product, either played from a platform or hosted by the shop. */
    public const string PRODUCT_VIDEO_CREATE = 'action.createProductVideo';

    /** Update a product video: its wording, its thumbnail, the file it is stored in. */
    public const string PRODUCT_VIDEO_UPDATE = 'action.updateProductVideo';

    /** Delete a product video, and the file it is stored in when the shop hosts it. */
    public const string PRODUCT_VIDEO_DELETE = 'action.deleteProductVideo';

    /** Publish a hosted video in the web space, and compute the address it is served from. */
    public const string PRODUCT_VIDEO_PROCESS = 'action.processProductVideo';

    public const string PRODUCT_VIDEO_UPDATE_POSITION = 'action.updateProductVideoPosition';
    public const string PRODUCT_VIDEO_TOGGLE_VISIBILITY = 'action.toggleProductVideoVisibility';

    /** Sent when creating a Coupon. */
    public const string COUPON_CREATE = 'action.create_coupon';

    /** Sent when editing a Coupon. */
    public const string COUPON_UPDATE = 'action.update_coupon';

    /** Sent when deleting a Coupon. */
    public const string COUPON_DELETE = 'action.delete_coupon';

    /** Sent when attempting to use a Coupon. */
    public const string COUPON_CONSUME = 'action.consume_coupon';

    /** Sent when all coupons in the current session should be cleared. */
    public const string COUPON_CLEAR_ALL = 'action.clear_all_coupon';

    /** Sent when attempting to update Coupon Condition. */
    public const string COUPON_CONDITION_UPDATE = 'action.update_coupon_condition';

    // -- Loop ---------------------------------------------

    public const string LOOP_EXTENDS_ARG_DEFINITIONS = 'loop.extends.arg_definitions';
    public const string LOOP_EXTENDS_INITIALIZE_ARGS = 'loop.extends.initialize_args';
    public const string LOOP_EXTENDS_BUILD_MODEL_CRITERIA = 'loop.extends.build_model_criteria';
    public const string LOOP_EXTENDS_BUILD_ARRAY = 'loop.extends.build_array';
    public const string LOOP_EXTENDS_PARSE_RESULTS = 'loop.extends.parse_results';

    /**
     * Generate the event name for a specific loop.
     *
     * @param string      $eventName the event name
     * @param string|null $loopName  the loop name
     *
     * @return string the event name for the loop
     */
    public static function getLoopExtendsEvent(string $eventName, ?string $loopName = null): string
    {
        return \sprintf('%s.%s', $eventName, $loopName);
    }

    // -- Configuration management ---------------------------------------------

    public const string CONFIG_CREATE = 'action.createConfig';
    public const string CONFIG_SETVALUE = 'action.setConfigValue';
    public const string CONFIG_UPDATE = 'action.updateConfig';
    public const string CONFIG_DELETE = 'action.deleteConfig';

    // -- Messages management ---------------------------------------------

    public const string MESSAGE_CREATE = 'action.createMessage';
    public const string MESSAGE_UPDATE = 'action.updateMessage';
    public const string MESSAGE_DELETE = 'action.deleteMessage';

    // -- Currencies management ---------------------------------------------

    public const string CURRENCY_CREATE = 'action.createCurrency';
    public const string CURRENCY_UPDATE = 'action.updateCurrency';
    public const string CURRENCY_DELETE = 'action.deleteCurrency';
    public const string CURRENCY_SET_DEFAULT = 'action.setDefaultCurrency';
    public const string CURRENCY_SET_VISIBLE = 'action.setVisibleCurrency';
    public const string CURRENCY_UPDATE_RATES = 'action.updateCurrencyRates';
    public const string CURRENCY_UPDATE_POSITION = 'action.updateCurrencyPosition';
    public const string CHANGE_DEFAULT_CURRENCY = 'action.changeDefaultCurrency';

    // -- Tax management ---------------------------------------------

    public const string TAX_CREATE = 'action.createTax';
    public const string TAX_UPDATE = 'action.updateTax';
    public const string TAX_DELETE = 'action.deleteTax';
    public const string TAX_GET_TYPE_SERVICE = 'action.getTaxService';

    /**
     * Sent by a call site with no container to obtain a tax calculator.
     * Listen to it to substitute your own implementation.
     *
     * @see Tax\TaxCalculatorEvent
     */
    public const string TAX_GET_CALCULATOR = 'action.getTaxCalculator';

    /**
     * Sent by a call site with no container to obtain the tax calculator for the
     * lines of one cart, which is named by the event. Listen to it to price a
     * given cart differently - a buyer who accounts for the VAT himself, for
     * instance - without touching the prices the catalogue shows everyone.
     *
     * @see Tax\CartTaxCalculatorEvent
     */
    public const string TAX_GET_CART_CALCULATOR = 'action.getCartTaxCalculator';

    /**
     * Sent by a verification module once an authority has answered about the VAT
     * number of an address. Thelia records the answer on that address; listen to
     * it to tell an accounting system or a CRM.
     *
     * @see Legal\VatNumberVerifiedEvent
     */
    public const string VAT_NUMBER_VERIFIED = 'action.vatNumberVerified';

    // -- Profile management ---------------------------------------------

    public const string PROFILE_CREATE = 'action.createProfile';
    public const string PROFILE_UPDATE = 'action.updateProfile';
    public const string PROFILE_DELETE = 'action.deleteProfile';
    public const string PROFILE_RESOURCE_ACCESS_UPDATE = 'action.updateProfileResourceAccess';
    public const string PROFILE_MODULE_ACCESS_UPDATE = 'action.updateProfileModuleAccess';

    // -- Administrator management ---------------------------------------------

    public const string ADMINISTRATOR_CREATE = 'action.createAdministrator';
    public const string ADMINISTRATOR_UPDATE = 'action.updateAdministrator';
    public const string ADMINISTRATOR_DELETE = 'action.deleteAdministrator';
    public const string ADMINISTRATOR_UPDATEPASSWORD = 'action.generatePassword';
    public const string ADMINISTRATOR_CREATEPASSWORD = 'action.createPassword';

    /**
     * Replaces the sale units an administrator is restricted to (AdministratorSaleUnitsEvent).
     */
    public const string ADMINISTRATOR_UPDATE_SALE_UNITS = 'action.updateAdministratorSaleUnits';

    // -- Mailing System management ---------------------------------------------

    public const string MAILING_SYSTEM_UPDATE = 'action.updateMailingSystem';

    // -- Tax Rules management ---------------------------------------------

    public const string TAX_RULE_CREATE = 'action.createTaxRule';
    public const string TAX_RULE_UPDATE = 'action.updateTaxRule';
    public const string TAX_RULE_DELETE = 'action.deleteTaxRule';
    public const string TAX_RULE_SET_DEFAULT = 'action.setDefaultTaxRule';
    public const string TAX_RULE_TAXES_UPDATE = 'action.updateTaxesTaxRule';

    // -- Product templates management -----------------------------------------

    public const string TEMPLATE_CREATE = 'action.createTemplate';
    public const string TEMPLATE_UPDATE = 'action.updateTemplate';
    public const string TEMPLATE_DELETE = 'action.deleteTemplate';
    public const string TEMPLATE_DUPLICATE = 'action.duplicateTemplate';
    public const string TEMPLATE_ADD_ATTRIBUTE = 'action.templateAddAttribute';
    public const string TEMPLATE_DELETE_ATTRIBUTE = 'action.templateDeleteAttribute';
    public const string TEMPLATE_ADD_FEATURE = 'action.templateAddFeature';
    public const string TEMPLATE_DELETE_FEATURE = 'action.templateDeleteFeature';
    public const string TEMPLATE_CHANGE_FEATURE_POSITION = 'action.templateChangeAttributePosition';
    public const string TEMPLATE_CHANGE_ATTRIBUTE_POSITION = 'action.templateChangeFeaturePosition';

    // -- Attributes management ---------------------------------------------

    public const string ATTRIBUTE_CREATE = 'action.createAttribute';
    public const string ATTRIBUTE_UPDATE = 'action.updateAttribute';
    public const string ATTRIBUTE_DELETE = 'action.deleteAttribute';
    public const string ATTRIBUTE_UPDATE_POSITION = 'action.updateAttributePosition';
    public const string ATTRIBUTE_REMOVE_FROM_ALL_TEMPLATES = 'action.removeAttributeFromAllTemplate';
    public const string ATTRIBUTE_ADD_TO_ALL_TEMPLATES = 'action.addAttributeToAllTemplate';

    // -- Checkout consents management ---------------------------------------

    public const string CONSENT_CREATE = 'action.createConsent';
    public const string CONSENT_UPDATE = 'action.updateConsent';
    public const string CONSENT_DELETE = 'action.deleteConsent';
    public const string CONSENT_UPDATE_POSITION = 'action.updateConsentPosition';
    public const string CONSENT_TOGGLE_ACTIVE = 'action.toggleConsentActive';

    // -- Gift wrapping services management ----------------------------------

    public const string GIFT_WRAPPING_CREATE = 'action.createGiftWrapping';
    public const string GIFT_WRAPPING_UPDATE = 'action.updateGiftWrapping';
    public const string GIFT_WRAPPING_DELETE = 'action.deleteGiftWrapping';
    public const string GIFT_WRAPPING_UPDATE_POSITION = 'action.updateGiftWrappingPosition';
    public const string GIFT_WRAPPING_TOGGLE_ACTIVE = 'action.toggleGiftWrappingActive';

    // -- Types of relation between products management ----------------------

    public const string PRODUCT_ASSOCIATION_TYPE_CREATE = 'action.createProductAssociationType';
    public const string PRODUCT_ASSOCIATION_TYPE_UPDATE = 'action.updateProductAssociationType';
    public const string PRODUCT_ASSOCIATION_TYPE_DELETE = 'action.deleteProductAssociationType';
    public const string PRODUCT_ASSOCIATION_TYPE_UPDATE_POSITION = 'action.updateProductAssociationTypePosition';
    public const string PRODUCT_ASSOCIATION_TYPE_TOGGLE_VISIBLE = 'action.toggleProductAssociationTypeVisible';

    // -- Checkout steps management ------------------------------------------

    public const string CHECKOUT_STEP_UPDATE_POSITION = 'action.updateCheckoutStepPosition';
    public const string CHECKOUT_STEP_TOGGLE_ACTIVE = 'action.toggleCheckoutStepActive';
    public const string CHECKOUT_STEP_SYNCHRONIZE = 'action.synchronizeCheckoutSteps';

    // -- Features management ---------------------------------------------

    public const string FEATURE_CREATE = 'action.createFeature';
    public const string FEATURE_UPDATE = 'action.updateFeature';
    public const string FEATURE_DELETE = 'action.deleteFeature';
    public const string FEATURE_UPDATE_POSITION = 'action.updateFeaturePosition';
    public const string FEATURE_REMOVE_FROM_ALL_TEMPLATES = 'action.removeFeatureFromAllTemplate';
    public const string FEATURE_ADD_TO_ALL_TEMPLATES = 'action.addFeatureToAllTemplate';

    // -- Attributes values management ----------------------------------------

    public const string ATTRIBUTE_AV_CREATE = 'action.createAttributeAv';
    public const string ATTRIBUTE_AV_UPDATE = 'action.updateAttributeAv';
    public const string ATTRIBUTE_AV_DELETE = 'action.deleteAttributeAv';
    public const string ATTRIBUTE_AV_UPDATE_POSITION = 'action.updateAttributeAvPosition';

    // -- Features values management ----------------------------------------

    public const string FEATURE_AV_CREATE = 'action.createFeatureAv';
    public const string FEATURE_AV_UPDATE = 'action.updateFeatureAv';
    public const string FEATURE_AV_DELETE = 'action.deleteFeatureAv';
    public const string FEATURE_AV_UPDATE_POSITION = 'action.updateFeatureAvPosition';

    /** sent when Thelia try to generate a rewritten url. */
    public const string GENERATE_REWRITTENURL = 'action.generate_rewritenurl';

    public const string GENERATE_PDF = 'thelia.generatePdf';

    /** sent when a module is activated or deactivated. */
    public const string MODULE_TOGGLE_ACTIVATION = 'thelia.module.toggleActivation';

    /** sent when module position is changed. */
    public const string MODULE_UPDATE_POSITION = 'thelia.module.action.updatePosition';

    /** module. */
    public const string MODULE_CREATE = 'thelia.module.create';

    public const string MODULE_UPDATE = 'thelia.module.update';
    public const string MODULE_DELETE = 'thelia.module.delete';
    public const string MODULE_INSTALL = 'thelia.module.install';

    /**
     * Generate the event name for a specific module.
     *
     * @param string $eventName  the event name
     * @param string $moduleCode the module code
     *
     * @return string the event name for the module
     */
    public static function getModuleEvent(string $eventName, string $moduleCode): string
    {
        return \sprintf('%s.%s', $eventName, strtolower($moduleCode));
    }

    /* Payment module */
    public const string MODULE_PAY = 'thelia.module.pay';
    public const string MODULE_PAYMENT_IS_VALID = 'thelia.module.payment.is_valid';
    public const string MODULE_PAYMENT_MANAGE_STOCK = 'thelia.module.payment.manage_stock';

    /* Delivery module */
    public const string MODULE_DELIVERY_GET_POSTAGE = 'thelia.module.delivery.postage';
    public const string MODULE_DELIVERY_GET_PICKUP_LOCATIONS = 'thelia.module.delivery.pickupLocations';
    public const string MODULE_DELIVERY_GET_OPTIONS = 'thelia.module.delivery.options';
    public const string MODULE_PAYMENT_GET_OPTIONS = 'thelia.module.payment.options';

    /** Hook. */
    public const string HOOK_CREATE = 'thelia.hook.action.create';

    public const string HOOK_UPDATE = 'thelia.hook.action.update';
    public const string HOOK_DELETE = 'thelia.hook.action.delete';
    public const string HOOK_TOGGLE_NATIVE = 'thelia.hook.action.toggleNative';
    public const string HOOK_TOGGLE_ACTIVATION = 'thelia.hook.action.toggleActivation';
    public const string HOOK_CREATE_ALL = 'thelia.hook.action.createAll';
    public const string HOOK_DEACTIVATION = 'thelia.hook.action.deactivation';
    public const string MODULE_HOOK_CREATE = 'thelia.moduleHook.action.create';
    public const string MODULE_HOOK_UPDATE = 'thelia.moduleHook.action.update';
    public const string MODULE_HOOK_DELETE = 'thelia.moduleHook.action.delete';
    public const string MODULE_HOOK_UPDATE_POSITION = 'thelia.moduleHook.action.updatePosition';
    public const string MODULE_HOOK_TOGGLE_ACTIVATION = 'thelia.moduleHook.action.toggleActivation';

    /** sent for clearing cache. */
    public const string CACHE_CLEAR = 'thelia.cache.clear';

    /** sent for subscribing to the newsletter. */
    public const string NEWSLETTER_SUBSCRIBE = 'thelia.newsletter.subscribe';

    public const string NEWSLETTER_UPDATE = 'thelia.newsletter.update';
    public const string NEWSLETTER_UNSUBSCRIBE = 'thelia.newsletter.unsubscribe';
    public const string NEWSLETTER_CONFIRM_SUBSCRIPTION = 'thelia.newsletter.confirmSubscription';

    /** sent for submit contact form. */
    public const string CONTACT_SUBMIT = 'thelia.contact.submit';

    /* LANG MANAGEMENT */

    public const string LANG_UPDATE = 'action.lang.update';
    public const string LANG_CREATE = 'action.lang.create';
    public const string LANG_DELETE = 'action.lang.delete';
    public const string LANG_DEFAULTBEHAVIOR = 'action.lang.defaultBehavior';
    public const string LANG_URL = 'action.lang.url';
    public const string LANG_TOGGLEDEFAULT = 'action.lang.toggleDefault';
    public const string LANG_TOGGLEACTIVE = 'action.lang.toggleActive';
    public const string LANG_TOGGLEVISIBLE = 'action.lang.toggleVisible';

    // -- Brands management -----------------------------------------------

    public const string BRAND_CREATE = 'action.createBrand';
    public const string BRAND_UPDATE = 'action.updateBrand';
    public const string BRAND_DELETE = 'action.deleteBrand';
    public const string BRAND_UPDATE_POSITION = 'action.updateBrandPosition';
    public const string BRAND_TOGGLE_VISIBILITY = 'action.toggleBrandVisibility';
    public const string BRAND_UPDATE_SEO = 'action.updateBrandSeo';
    public const string VIEW_BRAND_ID_NOT_VISIBLE = 'action.viewBrandIdNotVisible';

    // -- Import ----------------------------------------------

    public const string IMPORT_CHANGE_POSITION = 'import.change.position';
    public const string IMPORT_CATEGORY_CHANGE_POSITION = 'import.category.change.position';
    public const string IMPORT_BEGIN = 'import.begin';
    public const string IMPORT_FINISHED = 'import.finished';
    public const string IMPORT_SUCCESS = 'import.success';

    // -- Export ----------------------------------------------

    public const string EXPORT_CHANGE_POSITION = 'export.change.position';
    public const string EXPORT_CATEGORY_CHANGE_POSITION = 'export.category.change.position';
    public const string EXPORT_BEGIN = 'export.begin';
    public const string EXPORT_FINISHED = 'export.finished';
    public const string EXPORT_SUCCESS = 'export.success';

    // -- Sales management -----------------------------------------------

    public const string SALE_CREATE = 'action.createSale';
    public const string SALE_UPDATE = 'action.updateSale';
    public const string SALE_DELETE = 'action.deleteSale';
    public const string SALE_TOGGLE_ACTIVITY = 'action.toggleSaleActivity';
    public const string SALE_CLEAR_SALE_STATUS = 'action.clearSaleStatus';
    public const string UPDATE_PRODUCT_SALE_STATUS = 'action.updateProductSaleStatus';
    public const string SALE_PRODUCTS_QUERY = 'action.saleProductsQuery';
    public const string CHECK_SALE_ACTIVATION_EVENT = 'action.checkSaleActivationEvent';

    // -- Catalog price rules --------------------------------------------

    public const string CATALOG_PRICE_RULE_CREATE = 'action.createCatalogPriceRule';
    public const string CATALOG_PRICE_RULE_UPDATE = 'action.updateCatalogPriceRule';
    public const string CATALOG_PRICE_RULE_DELETE = 'action.deleteCatalogPriceRule';
    public const string CATALOG_PRICE_RULE_TOGGLE_ACTIVITY = 'action.toggleCatalogPriceRuleActivity';
    public const string CATALOG_PRICE_RULE_RECOMPUTE = 'action.recomputeCatalogPriceRule';

    // -- Meta Data ---------------------------------------------

    public const string META_DATA_CREATE = 'thelia.metadata.create';
    public const string META_DATA_UPDATE = 'thelia.metadata.update';
    public const string META_DATA_DELETE = 'thelia.metadata.delete';

    // -- Form events -------------------------------------------

    public const string FORM_BEFORE_BUILD = 'thelia.form.before_build';
    public const string FORM_AFTER_BUILD = 'thelia.form.after_build';

    // -- Customer Title ----------------------------------------

    public const string CUSTOMER_TITLE_CREATE = 'action.title.create';
    public const string CUSTOMER_TITLE_UPDATE = 'action.title.update';
    public const string CUSTOMER_TITLE_DELETE = 'action.title.delete';

    // -- Translation -------------------------------------------

    public const string TRANSLATION_GET_STRINGS = 'action.translation.get_strings';
    public const string TRANSLATION_WRITE_FILE = 'action.translation.write_file';

    // -- ORDER STATUS EVENTS -----------------------------------------------

    public const string ORDER_STATUS_CREATE = 'action.createOrderStatus';
    public const string ORDER_STATUS_UPDATE = 'action.updateOrderStatus';
    public const string ORDER_STATUS_DELETE = 'action.deleteOrderStatus';
    public const string ORDER_STATUS_UPDATE_POSITION = 'action.updateOrderStatusPosition';

    // -- END ORDER STATUS EVENTS -----------------------------------------------

    // -- MAINTENANCE EVENTS ---------------------------------------------------

    public const string MAINTENANCE_PURGE = 'action.maintenance.purge';

    // -- END MAINTENANCE EVENTS -----------------------------------------------

    // -- WEBHOOK EVENTS -------------------------------------------------------

    public const string WEBHOOK_SUBSCRIPTION_CREATE = 'action.webhook.subscription.create';
    public const string WEBHOOK_SUBSCRIPTION_UPDATE = 'action.webhook.subscription.update';
    public const string WEBHOOK_SUBSCRIPTION_DELETE = 'action.webhook.subscription.delete';
    public const string WEBHOOK_SUBSCRIPTION_ROTATE_SECRET = 'action.webhook.subscription.rotate_secret';
    public const string WEBHOOK_SUBSCRIPTION_TEST = 'action.webhook.subscription.test';
    public const string WEBHOOK_DELIVERY_REPLAY = 'action.webhook.delivery.replay';

    // -- END WEBHOOK EVENTS ---------------------------------------------------

    // -- SEARCH DICTIONARY EVENTS ----------------------------------------------

    public const string SEARCH_SYNONYM_CREATE = 'action.search.synonym.create';
    public const string SEARCH_SYNONYM_UPDATE = 'action.search.synonym.update';
    public const string SEARCH_SYNONYM_DELETE = 'action.search.synonym.delete';
    public const string SEARCH_SYNONYM_TOGGLE = 'action.search.synonym.toggle';
    public const string SEARCH_TERM_REDIRECT_CREATE = 'action.search.term_redirect.create';
    public const string SEARCH_TERM_REDIRECT_UPDATE = 'action.search.term_redirect.update';
    public const string SEARCH_TERM_REDIRECT_DELETE = 'action.search.term_redirect.delete';
    public const string SEARCH_TERM_REDIRECT_TOGGLE = 'action.search.term_redirect.toggle';

    // -- END SEARCH DICTIONARY EVENTS ------------------------------------------

    // -- QUOTE EVENTS -------------------------------------------------------

    public const string QUOTE_REQUESTED = 'action.quote.requested';
    public const string QUOTE_CREATED = 'action.quote.created';
    public const string QUOTE_DRAFT_SAVED = 'action.quote.draft_saved';
    public const string QUOTE_DUPLICATED = 'action.quote.duplicated';
    public const string QUOTE_DELETED = 'action.quote.deleted';
    public const string QUOTE_SENT = 'action.quote.sent';
    public const string QUOTE_COUNTERED = 'action.quote.countered';
    public const string QUOTE_ACCEPTED = 'action.quote.accepted';
    public const string QUOTE_REJECTED = 'action.quote.rejected';
    public const string QUOTE_EXTENDED = 'action.quote.extended';
    public const string QUOTE_REMINDED = 'action.quote.reminded';
    public const string QUOTE_EXPIRED = 'action.quote.expired';
    public const string QUOTE_ORDERED = 'action.quote.ordered';

    // -- END QUOTE EVENTS ---------------------------------------------------
}
