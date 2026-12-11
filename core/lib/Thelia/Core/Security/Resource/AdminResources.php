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

namespace Thelia\Core\Security\Resource;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Thelia\Core\Security\Exception\ResourceException;

/**
 * This class contains all Thelia admin resources.
 *
 * @author Etienne roudeix <eroudeix@openstudio.fr>
 */
#[AutoconfigureTag('thelia.admin.resources')]
class AdminResources
{
    /**
     * @deprecated 2.3
     *
     * @removed 2.5
     */
    private static ?\ReflectionClass $selfReflection = null;

    /**
     * @deprecated 2.3
     *
     * @removed 2.5
     *
     * @return string the constant value
     */
    public static function retrieve($name): mixed
    {
        $constantName = strtoupper((string) $name);

        if (!self::$selfReflection instanceof \ReflectionClass) {
            self::$selfReflection = new \ReflectionClass(self::class);
        }

        if (self::$selfReflection->hasConstant($constantName)) {
            return self::$selfReflection->getConstant($constantName);
        }

        throw new ResourceException(\sprintf('Resource `%s` not found', $constantName), ResourceException::RESOURCE_NOT_FOUND);
    }

    public const SUPERADMINISTRATOR = 'SUPERADMINISTRATOR';
    public const ADDRESS = 'admin.address';
    public const ADMINISTRATOR = 'admin.configuration.administrator';
    public const ADVANCED_CONFIGURATION = 'admin.configuration.advanced';
    public const AREA = 'admin.configuration.area';
    public const ATTRIBUTE = 'admin.configuration.attribute';
    public const BRAND = 'admin.brand';
    public const CATEGORY = 'admin.category';
    public const CATALOG_PRICE_RULE = 'admin.catalog-price-rule';
    public const CHECKOUT_STEP = 'admin.configuration.checkout-step';
    public const SALE_UNIT = 'admin.sale-unit';
    public const CONFIG = 'admin.configuration';
    public const CONSENT = 'admin.configuration.consent';
    public const CONTENT = 'admin.content';
    public const COUNTRY = 'admin.configuration.country';
    public const STATE = 'admin.configuration.state';
    public const COUPON = 'admin.coupon';
    public const CURRENCY = 'admin.configuration.currency';
    public const CUSTOMER = 'admin.customer';
    public const DELIVERY_DATE = 'admin.configuration.delivery-date';
    public const FEATURE = 'admin.configuration.feature';
    public const FOLDER = 'admin.folder';
    public const GIFT_WRAPPING = 'admin.configuration.gift-wrapping';
    public const DESTINATION_RESTRICTION = 'admin.configuration.destination-restriction';
    public const BACKGROUND_JOBS = 'admin.configuration.background-jobs';
    public const WEBHOOK = 'admin.configuration.webhook';
    /** Connections, models, budgets and log of the AI layer: it spends money and sends shop data to a provider. */
    public const AI = 'admin.configuration.ai';
    /** The MCP tokens of the AI tools: CREATE lets an administrator create his own; managing those of the others takes AI in UPDATE. */
    public const AI_MCP = 'admin.configuration.ai-mcp';
    public const HOME = 'admin.home';
    public const LANGUAGE = 'admin.configuration.language';
    public const MAILING_SYSTEM = 'admin.configuration.mailing-system';
    public const MESSAGE = 'admin.configuration.message';
    public const MODULE = 'admin.module';
    public const HOOK = 'admin.hook';
    public const MODULE_HOOK = 'admin.module-hook';
    public const ORDER = 'admin.order';
    public const ORDER_RETURN = 'admin.order-return';
    public const ORDER_RETURN_REASON = 'admin.configuration.order-return-reason';
    public const ORDER_STATUS = 'admin.configuration.order-status';
    /** Moving an order to a status its transition graph does not allow: a right of its own, distinct from editing orders. */
    public const ORDER_STATUS_FORCE = 'admin.order.status-force';
    /** Changing the lines, quantities, prices and discount of an order already placed: a right of its own, distinct from updating orders. */
    public const ORDER_EDIT = 'admin.order.edit';
    /** Taking money an authorization holds: a right of its own, distinct from editing orders. */
    public const ORDER_PAYMENT_CAPTURE = 'admin.order.payment-capture';
    /** Giving money back through the provider, or recording a refund made outside it: a right of its own. */
    public const ORDER_PAYMENT_REFUND = 'admin.order.payment-refund';
    public const PRODUCT = 'admin.product';
    public const PROFILE = 'admin.configuration.profile';
    public const SHIPPING_ZONE = 'admin.configuration.shipping-zone';
    public const TAX = 'admin.configuration.tax';
    public const TEMPLATE = 'admin.configuration.template';
    public const SYSTEM_LOG = 'admin.configuration.system-logs';
    public const ADMIN_LOG = 'admin.configuration.admin-logs';
    public const STORE = 'admin.configuration.store';
    public const TRANSLATIONS = 'admin.configuration.translations';
    public const UPDATE = 'admin.configuration.update';
    public const EXPORT = 'admin.export';
    public const IMPORT = 'admin.import';
    public const TOOLS = 'admin.tools';
    public const SALES = 'admin.sales';
    public const API = 'admin.configuration.api';
    public const TITLE = 'admin.customer.title';
    public const TAG = 'admin.configuration.tag';
    public const CUSTOMER_PAYMENT_METHOD = 'admin.customer.payment-method';
    public const CUSTOMER_GROUP = 'admin.customer.group';
    public const PRICING = 'admin.pricing';
    public const SUBSCRIPTION = 'admin.subscription';
    public const COMPANY = 'admin.company';
    public const CUSTOMER_CREDIT = 'admin.customer.credit';
    public const SEARCH_LOG = 'admin.search.log';
    public const QUOTE = 'admin.quote';
    public const SUPPLIER = 'admin.supplier';
    public const SUPPLIER_ORDER = 'admin.supplier-order';
    public const PURCHASE_PRICE = 'admin.purchase-price';
    public const CUSTOMER_IMPERSONATION = 'admin.customer.impersonation';
    public const CUSTOMER_IMPERSONATION_LOG = 'admin.customer.impersonation.log';

    /**
     * Create a new AdminRessources instance.
     *
     * @param array $resources with format module => [ KEY => value ]
     */
    public function __construct(
        #[Autowire(param: 'admin.resources')]
        protected array $resources,
    ) {
    }

    public function getResource(string $name, string $module = 'thelia'): string
    {
        $constantName = strtoupper($name);

        if (isset($this->resources[$module])) {
            if (isset($this->resources[$module][$constantName])) {
                return $this->resources[$module][$constantName];
            }

            throw new ResourceException(\sprintf('Resource `%s` not found', $module), ResourceException::RESOURCE_NOT_FOUND);
        } else {
            throw new ResourceException(\sprintf('Module `%s` not found', $module), ResourceException::RESOURCE_NOT_FOUND);
        }
    }

    /**
     * @param $data   with format
     *                [
     *                "ADDRESS" => "admin.address",
     *                ...
     *                ]
     * @param $module string ModuleCode
     *
     * @throws \Exception
     */
    public function addModuleResources($data, $module = 'thelia'): void
    {
        if (null !== $data && \is_array($data)) {
            $this->resources[$module] = $data;
        } else {
            throw new \Exception('Format pass to addModuleResources method is not valid');
        }
    }

    public function addResource(string $name, string $value, string $module = 'thelia'): void
    {
        $nameFormated = strtoupper($name);

        if (!$this->resources[$module]) {
            $this->resources[$module] = [];
        }

        $this->resources[$module][$nameFormated] = $value;
    }
}
