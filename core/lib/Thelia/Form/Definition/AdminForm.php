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

namespace Thelia\Form\Definition;

/**
 * Class AdminForm.
 *
 * @author Franck Allimant <franck@cqfdev.fr>
 */
final class AdminForm
{
    public const string ADMIN_LOGIN = 'thelia.admin.login';
    public const string ADMIN_LOST_PASSWORD = 'thelia.admin.lostpassword';
    public const string ADMIN_CREATE_PASSWORD = 'thelia.admin.createpassword';
    public const string ADMIN_TWO_FACTOR_CODE = 'thelia.admin.two_factor_code';
    public const string SEO = 'thelia_seo';
    public const string CUSTOMER_CREATE = 'thelia.admin.customer.create';
    public const string CUSTOMER_UPDATE = 'thelia.admin.customer.update';
    public const string ADDRESS_CREATE = 'thelia.admin.address.create';
    public const string ADDRESS_UPDATE = 'thelia.admin.address.update';
    public const string CATEGORY_CREATION = 'thelia.admin.category.creation';
    public const string CATEGORY_MODIFICATION = 'thelia.admin.category.modification';
    public const string CATEGORY_IMAGE_MODIFICATION = 'thelia.admin.category.image.modification';
    public const string CATEGORY_DOCUMENT_MODIFICATION = 'thelia.admin.category.document.modification';
    public const string PRODUCT_CREATION = 'thelia.admin.product.creation';
    public const string PRODUCT_CLONE = 'thelia.admin.product.clone';
    public const string PRODUCT_MODIFICATION = 'thelia.admin.product.modification';
    public const string PRODUCT_DETAILS_MODIFICATION = 'thelia.admin.product.details.modification';
    public const string PRODUCT_IMAGE_MODIFICATION = 'thelia.admin.product.image.modification';
    public const string PRODUCT_DOCUMENT_MODIFICATION = 'thelia.admin.product.document.modification';
    public const string PRODUCT_SALE_ELEMENT_UPDATE = 'thelia.admin.product_sale_element.update';
    public const string PRODUCT_DEFAULT_SALE_ELEMENT_UPDATE = 'thelia.admin.product_default_sale_element.update';
    public const string PRODUCT_COMBINATION_GENERATION = 'thelia.admin.product_combination.build';
    public const string PRODUCT_DELETE = 'thelia.admin.product.deletion';
    public const string FOLDER_CREATION = 'thelia.admin.folder.creation';
    public const string FOLDER_MODIFICATION = 'thelia.admin.folder.modification';
    public const string FOLDER_IMAGE_MODIFICATION = 'thelia.admin.folder.image.modification';
    public const string FOLDER_DOCUMENT_MODIFICATION = 'thelia.admin.folder.document.modification';
    public const string CONTENT_CREATION = 'thelia.admin.content.creation';
    public const string CONTENT_MODIFICATION = 'thelia.admin.content.modification';
    public const string CONTENT_IMAGE_MODIFICATION = 'thelia.admin.content.image.modification';
    public const string CONTENT_DOCUMENT_MODIFICATION = 'thelia.admin.content.document.modification';
    public const string BRAND_CREATION = 'thelia.admin.brand.creation';
    public const string BRAND_MODIFICATION = 'thelia.admin.brand.modification';
    public const string BRAND_IMAGE_MODIFICATION = 'thelia.admin.brand.image.modification';
    public const string BRAND_DOCUMENT_MODIFICATION = 'thelia.admin.brand.document.modification';
    public const string CART_ADD = 'thelia.cart.add';
    public const string ORDER_DELIVERY = 'thelia.order.delivery';
    public const string ORDER_PAYMENT = 'thelia.order.payment';
    public const string ORDER_UPDATE_ADDRESS = 'thelia.order.update.address';
    public const string ORDER_STATUS_CREATION = 'thelia.admin.order-status.creation';
    public const string ORDER_STATUS_MODIFICATION = 'thelia.admin.order-status.modification';
    public const string COUPON_CODE = 'thelia.order.coupon';
    public const string CONFIG_CREATION = 'thelia.admin.config.creation';
    public const string CONFIG_MODIFICATION = 'thelia.admin.config.modification';
    public const string MESSAGE_CREATION = 'thelia.admin.message.creation';
    public const string MESSAGE_MODIFICATION = 'thelia.admin.message.modification';
    public const string MESSAGE_SEND_SAMPLE = 'thelia.admin.message.send-sample';
    public const string CURRENCY_CREATION = 'thelia.admin.currency.creation';
    public const string CURRENCY_MODIFICATION = 'thelia.admin.currency.modification';
    public const string COUPON_CREATION = 'thelia.admin.coupon.creation';
    public const string ATTRIBUTE_CREATION = 'thelia.admin.attribute.creation';
    public const string ATTRIBUTE_MODIFICATION = 'thelia.admin.attribute.modification';
    public const string FEATURE_CREATION = 'thelia.admin.feature.creation';
    public const string FEATURE_MODIFICATION = 'thelia.admin.feature.modification';
    public const string ATTRIBUTE_AV_CREATION = 'thelia.admin.attributeav.creation';
    public const string FEATURE_AV_CREATION = 'thelia.admin.featureav.creation';
    public const string TAX_RULE_MODIFICATION = 'thelia.admin.taxrule.modification';
    public const string TAX_RULE_TAX_LIST_UPDATE = 'thelia.admin.taxrule.taxlistupdate';
    public const string TAX_RULE_CREATION = 'thelia.admin.taxrule.add';
    public const string TAX_MODIFICATION = 'thelia.admin.tax.modification';
    public const string TAX_TAX_LIST_UPDATE = 'thelia.admin.tax.taxlistupdate';
    public const string TAX_CREATION = 'thelia.admin.tax.add';
    public const string PROFILE_CREATION = 'thelia.admin.profile.add';
    public const string PROFILE_MODIFICATION = 'thelia.admin.profile.modification';
    public const string PROFILE_UPDATE_RESOURCE_ACCESS = 'thelia.admin.profile.resource-access.modification';
    public const string PROFILE_UPDATE_MODULE_ACCESS = 'thelia.admin.profile.module-access.modification';
    public const string ADMINISTRATOR_CREATION = 'thelia.admin.administrator.add';
    public const string ADMINISTRATOR_MODIFICATION = 'thelia.admin.administrator.update';
    public const string MAILING_SYSTEM_MODIFICATION = 'thelia.admin.mailing-system.update';
    public const string TEMPLATE_CREATION = 'thelia.admin.template.creation';
    public const string TEMPLATE_MODIFICATION = 'thelia.admin.template.modification';
    public const string COUNTRY_CREATION = 'thelia.admin.country.creation';
    public const string COUNTRY_MODIFICATION = 'thelia.admin.country.modification';
    public const string STATE_CREATION = 'thelia.admin.state.creation';
    public const string STATE_MODIFICATION = 'thelia.admin.state.modification';
    public const string AREA_CREATE = 'thelia.admin.area.create';
    public const string AREA_MODIFICATION = 'thelia.admin.area.modification';
    public const string AREA_COUNTRY = 'thelia.admin.area.country';
    public const string AREA_DELETE_COUNTRY = 'thelia.admin.area.delete.country';
    public const string AREA_POSTAGE = 'thelia.admin.area.postage';
    public const string SHIPPING_ZONE_ADD_AREA = 'thelia.shopping_zone_area';
    public const string SHIPPING_ZONE_REMOVE_AREA = 'thelia.shopping_zone_remove_area';
    public const string LANG_UPDATE = 'thelia.lang.update';
    public const string LANG_CREATE = 'thelia.lang.create';
    public const string LANG_DEFAULT_BEHAVIOR = 'thelia.lang.defaultBehavior';
    public const string LANG_URL = 'thelia.lang.url';
    public const string CONFIG_STORE = 'thelia.configuration.store';
    public const string SYSTEM_LOG_CONFIGURATION = 'thelia.system-logs.configuration';
    public const string MODULE_MODIFICATION = 'thelia.admin.module.modification';
    public const string MODULE_INSTALL = 'thelia.admin.module.install';
    public const string HOOK_CREATION = 'thelia.admin.hook.creation';
    public const string HOOK_MODIFICATION = 'thelia.admin.hook.modification';
    public const string MODULE_HOOK_CREATION = 'thelia.admin.module-hook.creation';
    public const string MODULE_HOOK_MODIFICATION = 'thelia.admin.module-hook.modification';
    public const string CACHE_FLUSH = 'thelia.cache.flush';
    public const string ASSETS_FLUSH = 'thelia.assets.flush';
    public const string IMAGES_AND_DOCUMENTS_CACHE_FLUSH = 'thelia.images-and-documents-cache.flush';
    public const string EXPORT = 'thelia.export';
    public const string IMPORT = 'thelia.import';
    public const string SALE_CREATION = 'thelia.admin.sale.creation';
    public const string SALE_MODIFICATION = 'thelia.admin.sale.modification';
    public const string EMPTY_FORM = 'thelia.empty';
}
