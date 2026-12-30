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

namespace Thelia\Api\Resource;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\Put;
use ApiPlatform\Metadata\QueryParameter;
use ApiPlatform\OpenApi\Model\Operation as OpenApiOperation;
use ApiPlatform\OpenApi\Model\Parameter as OpenApiParameter;
use Propel\Runtime\Map\TableMap;
use Symfony\Component\Serializer\Annotation\Groups;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\NotNull;
use Thelia\Api\Bridge\Propel\Attribute\Column;
use Thelia\Api\Bridge\Propel\Attribute\Relation;
use Thelia\Api\Bridge\Propel\Filter\DateFilter;
use Thelia\Api\Bridge\Propel\Filter\NotInFilter;
use Thelia\Api\Bridge\Propel\Filter\OrderFilter;
use Thelia\Api\Bridge\Propel\Filter\RangeFilter;
use Thelia\Api\Bridge\Propel\Filter\SearchFilter;
use Thelia\Api\Security\CompanyVoter;
use Thelia\Api\Security\PurchasePriceVoter;
use Thelia\Api\Security\SaleUnitScopeVoter;
use Thelia\Api\State\Processor\OrderProcessor;
use Thelia\Api\State\Provider\GuestOrderProvider;
use Thelia\Domain\Pricing\MoneyRounding;
use Thelia\Domain\Purchasing\Margin\MarginCalculator;
use Thelia\Model\Map\OrderTableMap;
use Thelia\Model\Order as OrderModel;
use Thelia\Model\OrderQuery;

#[ApiResource(
    operations: [
        new Post(
            uriTemplate: '/admin/orders',
            securityPostDenormalize: 'is_granted("'.SaleUnitScopeVoter::SCOPE.'", object)',
            processor: OrderProcessor::class,
        ),
        new GetCollection(
            uriTemplate: '/admin/orders',
        ),
        new Get(
            uriTemplate: '/admin/orders/{id}',
            normalizationContext: ['groups' => [self::GROUP_ADMIN_READ, self::GROUP_ADMIN_READ_SINGLE]],
        ),
        new Put(
            uriTemplate: '/admin/orders/{id}',
            // The body never carries the sale unit: the stored order tells whose it is.
            securityPostDenormalize: 'is_granted("'.SaleUnitScopeVoter::SCOPE.'", previous_object)',
            processor: OrderProcessor::class,
        ),
        new Patch(
            uriTemplate: '/admin/orders/{id}',
            securityPostDenormalize: 'is_granted("'.SaleUnitScopeVoter::SCOPE.'", object)',
            processor: OrderProcessor::class,
        ),
        new Delete(
            uriTemplate: '/admin/orders/{id}',
        ),
    ],
    normalizationContext: ['groups' => [self::GROUP_ADMIN_READ]],
    denormalizationContext: ['groups' => [self::GROUP_ADMIN_WRITE]],
)]
#[ApiResource(
    operations: [
        new GetCollection(
            uriTemplate: '/front/account/orders',
            openapi: new OpenApiOperation(
                parameters: [
                    new OpenApiParameter(
                        name: 'scope',
                        in: 'query',
                        description: 'own keeps the orders the caller placed; company keeps the orders of the caller\'s company that their role may read, and nothing without that right.',
                        required: false,
                        schema: ['type' => 'string', 'enum' => ['own', 'company']],
                    ),
                ],
            ),
        ),
        new Get(
            uriTemplate: '/front/account/orders/{id}',
            normalizationContext: ['groups' => [self::GROUP_FRONT_READ, self::GROUP_FRONT_READ_SINGLE]],
            security: 'is_granted("'.CompanyVoter::ORDER_READ.'", object)',
        ),
        // Someone who ordered without an account has nothing to sign in with, so the
        // signed link they were mailed is what identifies them. Deliberately outside
        // /front/account, and deliberately anonymous: the provider is where the whole
        // check lives — a rate limit spent before anything is read, then a signature
        // that names one order and expires. Anything that does not add up is a 404,
        // never a message that tells the caller which order numbers exist.
        new Get(
            uriTemplate: '/front/guest-orders/{token}',
            uriVariables: ['token'],
            normalizationContext: ['groups' => [self::GROUP_FRONT_READ, self::GROUP_FRONT_READ_SINGLE]],
            // Open on purpose, and stated rather than left out: the caller holds no
            // identity the security expression could read. GuestOrderProvider is where
            // the whole check lives — the rate limit, the signature, the expiry — and it
            // is the only thing standing in front of this operation.
            security: 'true',
            read: true,
            provider: GuestOrderProvider::class,
        ),
    ],
    normalizationContext: ['groups' => [self::GROUP_FRONT_READ]],
)]
#[QueryParameter(key: 'id', filter: SearchFilter::class, property: 'id')]
#[QueryParameter(key: 'id[]', filter: SearchFilter::class, property: 'id')]
#[QueryParameter(key: 'invoiceOrderAddress.firstname', filter: SearchFilter::class, property: 'invoiceOrderAddress.firstname', filterContext: 'partial')]
#[QueryParameter(key: 'invoiceOrderAddress.lastname', filter: SearchFilter::class, property: 'invoiceOrderAddress.lastname', filterContext: 'partial')]
#[QueryParameter(key: 'invoiceOrderAddress.company', filter: SearchFilter::class, property: 'invoiceOrderAddress.company', filterContext: 'partial')]
#[QueryParameter(key: 'paymentModule.code', filter: SearchFilter::class, property: 'paymentModule.code', filterContext: 'partial')]
#[QueryParameter(key: 'title', filter: SearchFilter::class, property: 'title', filterContext: 'partial', openApi: false, hydra: false)]
#[QueryParameter(key: 'ref', filter: SearchFilter::class, property: 'ref', filterContext: 'partial')]
#[QueryParameter(key: 'orderStatus.code', filter: SearchFilter::class, property: 'orderStatus.code')]
#[QueryParameter(key: 'orderStatus.code[]', filter: SearchFilter::class, property: 'orderStatus.code')]
#[QueryParameter(key: 'customer.id', filter: SearchFilter::class, property: 'customer.id', filterContext: 'exact')]
#[QueryParameter(key: 'customer.id[]', filter: SearchFilter::class, property: 'customer.id', filterContext: 'exact')]
#[QueryParameter(key: 'not_in[orderStatus.code]', filter: NotInFilter::class, property: 'orderStatus.code')]
#[QueryParameter(key: 'order[createdAt]', filter: OrderFilter::class, property: 'createdAt')]
#[QueryParameter(key: 'order[updatedAt]', filter: OrderFilter::class, property: 'updatedAt')]
#[QueryParameter(key: 'discount[gt]', filter: RangeFilter::class, property: 'discount')]
#[QueryParameter(key: 'discount[gte]', filter: RangeFilter::class, property: 'discount')]
#[QueryParameter(key: 'discount[lt]', filter: RangeFilter::class, property: 'discount')]
#[QueryParameter(key: 'discount[lte]', filter: RangeFilter::class, property: 'discount')]
#[QueryParameter(key: 'createdAt[before]', filter: DateFilter::class, property: 'createdAt', filterContext: 'include_null_before_and_after')]
#[QueryParameter(key: 'createdAt[strictly_before]', filter: DateFilter::class, property: 'createdAt', filterContext: 'include_null_before_and_after')]
#[QueryParameter(key: 'createdAt[after]', filter: DateFilter::class, property: 'createdAt', filterContext: 'include_null_before_and_after')]
#[QueryParameter(key: 'createdAt[strictly_after]', filter: DateFilter::class, property: 'createdAt', filterContext: 'include_null_before_and_after')]
#[QueryParameter(key: 'updatedAt[before]', filter: DateFilter::class, property: 'updatedAt', filterContext: 'include_null_before_and_after')]
#[QueryParameter(key: 'updatedAt[strictly_before]', filter: DateFilter::class, property: 'updatedAt', filterContext: 'include_null_before_and_after')]
#[QueryParameter(key: 'updatedAt[after]', filter: DateFilter::class, property: 'updatedAt', filterContext: 'include_null_before_and_after')]
#[QueryParameter(key: 'updatedAt[strictly_after]', filter: DateFilter::class, property: 'updatedAt', filterContext: 'include_null_before_and_after')]
class Order implements PropelResourceInterface
{
    use PropelResourceTrait;

    public const GROUP_ADMIN_READ = 'admin:order:read';
    public const GROUP_ADMIN_READ_SINGLE = 'admin:order:read:single';
    public const GROUP_ADMIN_WRITE = 'admin:order:write';
    public const GROUP_FRONT_READ = 'front:order:read';
    public const GROUP_FRONT_READ_SINGLE = 'front:order:read:single';

    #[Groups([self::GROUP_ADMIN_READ,
        OrderCoupon::GROUP_ADMIN_READ_SINGLE,
        OrderProduct::GROUP_ADMIN_READ_SINGLE,
        self::GROUP_FRONT_READ,
        OrderProduct::GROUP_FRONT_READ,
    ])]
    public ?int $id = null;

    #[Groups([self::GROUP_ADMIN_READ, self::GROUP_FRONT_READ])]
    public ?string $ref = null;

    /** The sale unit the order was placed on, NULL for a national (single-shop) order. Read-only: stamped by the server at checkout. */
    #[Groups([self::GROUP_ADMIN_READ, self::GROUP_FRONT_READ])]
    public ?int $saleUnitId = null;

    #[Groups([self::GROUP_ADMIN_READ_SINGLE, self::GROUP_ADMIN_WRITE, self::GROUP_FRONT_READ_SINGLE])]
    public ?\DateTime $invoiceDate = null;

    #[Groups([self::GROUP_ADMIN_READ_SINGLE, self::GROUP_ADMIN_WRITE, self::GROUP_FRONT_READ_SINGLE])]
    #[NotBlank(groups: [self::GROUP_ADMIN_WRITE])]
    #[NotNull]
    public float $currencyRate;

    #[Groups([self::GROUP_ADMIN_READ, self::GROUP_FRONT_READ])]
    public ?\DateTime $createdAt = null;

    #[Groups([self::GROUP_ADMIN_READ])]
    public ?\DateTime $updatedAt = null;

    #[Groups([self::GROUP_ADMIN_READ_SINGLE, self::GROUP_ADMIN_WRITE, self::GROUP_FRONT_READ_SINGLE])]
    public ?float $discount = null;

    /**
     * Customer discount rate, as a percentage, already included in the order products prices.
     * Read only: it is a snapshot taken when the order was placed.
     */
    #[Groups([self::GROUP_ADMIN_READ_SINGLE, self::GROUP_FRONT_READ_SINGLE])]
    public ?float $customerDiscountRate = null;

    /**
     * The customer group the buyer belonged to when the order was placed, null once that group
     * is deleted. A snapshot, read only, and deliberately not an IRI: the group of the order is
     * not necessarily the group of the customer any more.
     */
    #[Groups([self::GROUP_ADMIN_READ_SINGLE, self::GROUP_FRONT_READ_SINGLE])]
    public ?int $customerGroupId = null;

    #[Column(propelFieldName: 'customerGroupCode')]
    #[Groups([self::GROUP_ADMIN_READ_SINGLE, self::GROUP_FRONT_READ_SINGLE])]
    public ?string $customerGroupCode = null;

    /**
     * Customer group discount rate, as a percentage, already included in the order products prices.
     * Read only: it is a snapshot taken when the order was placed.
     */
    #[Groups([self::GROUP_ADMIN_READ_SINGLE, self::GROUP_FRONT_READ_SINGLE])]
    public ?float $customerGroupDiscountRate = null;

    /**
     * Whether the group of the buyer was shown taxed prices when the order was placed. Read only snapshot.
     */
    #[Groups([self::GROUP_ADMIN_READ_SINGLE, self::GROUP_FRONT_READ_SINGLE])]
    public ?bool $customerGroupDisplayTaxedPrice = null;

    /**
     * The postage of the order, taxes included.
     */
    #[Groups([self::GROUP_ADMIN_READ_SINGLE, self::GROUP_ADMIN_WRITE, self::GROUP_FRONT_READ_SINGLE])]
    #[NotBlank(groups: [self::GROUP_ADMIN_WRITE])]
    public float $postage;

    /**
     * The part of the postage that is tax.
     */
    #[Groups([self::GROUP_ADMIN_READ_SINGLE, self::GROUP_ADMIN_WRITE, self::GROUP_FRONT_READ_SINGLE])]
    #[NotBlank(groups: [self::GROUP_ADMIN_WRITE])]
    public float $postageTax;

    #[Groups([self::GROUP_ADMIN_READ_SINGLE, self::GROUP_ADMIN_WRITE, self::GROUP_FRONT_READ_SINGLE])]
    public ?string $postageTaxRuleTitle = null;

    #[Groups([self::GROUP_ADMIN_READ_SINGLE, self::GROUP_ADMIN_WRITE, self::GROUP_FRONT_READ_SINGLE])]
    public ?string $transactionRef = null;

    #[Groups([self::GROUP_ADMIN_READ_SINGLE, self::GROUP_ADMIN_WRITE, self::GROUP_FRONT_READ_SINGLE])]
    public ?string $deliveryRef = null;

    /**
     * The carrier page where the customer follows the parcel, built from the tracking
     * number and the delivery module of the order. Null without a tracking number or
     * when the carrier has no tracking address.
     */
    #[Groups([self::GROUP_ADMIN_READ_SINGLE, self::GROUP_FRONT_READ_SINGLE])]
    #[ApiProperty(readable: true, writable: false, description: 'Carrier page following the parcel of the order, built from the tracking number. Null when the order has no tracking number or its carrier no tracking address.')]
    public ?string $deliveryTrackingUrl = null;

    #[Groups([self::GROUP_ADMIN_READ_SINGLE, self::GROUP_ADMIN_WRITE, self::GROUP_FRONT_READ_SINGLE])]
    public ?string $invoiceRef = null;

    /**
     * The margin of the order excluding taxes, in the default currency, postage left out:
     * what the lines with a known cost sold, net of the discount and the refunds, less their
     * cost net of the resellable returns; the lines without cost are counted apart. Read on
     * the single order only, for the administrators who hold the right on the purchase prices
     * and margins.
     *
     * @var array{revenue: string, cost: string, amount: string|null, markupRate: string|null, coefficient: string|null, revenueWithoutCost: string, linesWithoutCost: int}|null
     */
    #[Groups([self::GROUP_ADMIN_READ_SINGLE])]
    #[ApiProperty(
        readable: true,
        writable: false,
        description: 'Margin of the order excluding taxes, in the default currency, postage left out: revenue and cost of the lines with a known cost, amount, markupRate (percent), coefficient, and the revenue and count of the lines without cost. Needs the right on the purchase prices and margins.',
        security: 'is_granted("'.PurchasePriceVoter::VIEW.'")',
    )]
    public ?array $margin = null;

    #[Groups([self::GROUP_ADMIN_READ, self::GROUP_FRONT_READ])]
    public ?float $totalAmount = null;

    #[Groups([self::GROUP_ADMIN_READ, self::GROUP_FRONT_READ])]
    public ?float $totalAmountWithoutTaxes = null;

    #[Groups([self::GROUP_ADMIN_READ, self::GROUP_FRONT_READ])]
    public ?float $totalGoodsWithoutTaxes = null;

    #[Groups([self::GROUP_ADMIN_READ, self::GROUP_FRONT_READ])]
    public ?float $totalGoodsWithTaxes = null;

    #[Groups([self::GROUP_ADMIN_READ, self::GROUP_FRONT_READ])]
    public ?float $totalAmountWithTaxBeforeDiscount = null;

    #[Groups([self::GROUP_ADMIN_READ, self::GROUP_FRONT_READ])]
    public ?float $amountDiscountWithTaxes = null;

    #[Groups([self::GROUP_ADMIN_READ, self::GROUP_FRONT_READ])]
    public ?float $totalAmountWithTaxesAfterDiscount = null;

    #[Groups([self::GROUP_ADMIN_READ, self::GROUP_FRONT_READ])]
    public ?float $totalShippingWithTaxes = null;

    #[Groups([self::GROUP_ADMIN_READ, self::GROUP_FRONT_READ])]
    public ?bool $vatExempted = null;

    #[Relation(targetResource: OrderProduct::class)]
    #[Groups([self::GROUP_ADMIN_READ_SINGLE, self::GROUP_ADMIN_WRITE, self::GROUP_FRONT_READ_SINGLE])]
    #[NotBlank(groups: [self::GROUP_ADMIN_WRITE])]
    public array $orderProducts = [];

    /**
     * The parcels the order left in, oldest first, each with its lines, tracking
     * number and carrier page: an order shipped at once has exactly one. Read only,
     * a shipment is opened through its own resource.
     */
    #[Relation(targetResource: OrderShipment::class)]
    #[Groups([self::GROUP_ADMIN_READ_SINGLE, self::GROUP_FRONT_READ_SINGLE])]
    public array $orderShipments = [];

    /**
     * What the order is paid with, in settlement order: one part per payment module,
     * the amount each carries and where it stands. Read only, the checkout and the
     * payment modules write the parts.
     */
    #[Relation(targetResource: OrderPaymentPart::class, relationAlias: 'OrderPaymentParts')]
    #[Groups([self::GROUP_ADMIN_READ_SINGLE, self::GROUP_FRONT_READ_SINGLE])]
    public array $paymentParts = [];

    #[Relation(targetResource: OrderCoupon::class)]
    #[Groups([self::GROUP_ADMIN_READ_SINGLE, self::GROUP_ADMIN_WRITE, self::GROUP_FRONT_READ_SINGLE])]
    public array $orderCoupons = [];

    #[Relation(targetResource: OrderAddress::class, relationAlias: 'OrderAddressRelatedByInvoiceOrderAddressId')]
    #[Column(propelSetter: 'setInvoiceOrderAddressId')]
    #[NotBlank(groups: [self::GROUP_ADMIN_WRITE])]
    #[Groups([self::GROUP_ADMIN_READ, self::GROUP_ADMIN_WRITE, self::GROUP_FRONT_READ_SINGLE])]
    public OrderAddress $invoiceOrderAddress;

    #[Relation(targetResource: OrderAddress::class, relationAlias: 'OrderAddressRelatedByDeliveryOrderAddressId')]
    #[Column(propelSetter: 'setDeliveryOrderAddressId')]
    #[NotBlank(groups: [self::GROUP_ADMIN_WRITE])]
    #[Groups([self::GROUP_ADMIN_READ, self::GROUP_ADMIN_WRITE, self::GROUP_FRONT_READ_SINGLE])]
    public OrderAddress $deliveryOrderAddress;

    // Null once the module has been deleted: the order keeps the name the module
    // carried, in paymentModuleTitle, and stops pointing at a row that is gone.
    #[Relation(targetResource: Module::class, relationAlias: 'ModuleRelatedByPaymentModuleId')]
    #[Column(propelSetter: 'setPaymentModuleId')]
    #[Groups([self::GROUP_ADMIN_READ_SINGLE, self::GROUP_ADMIN_WRITE, self::GROUP_FRONT_READ_SINGLE])]
    public ?Module $paymentModule = null;

    #[Groups([self::GROUP_ADMIN_READ_SINGLE, self::GROUP_ADMIN_WRITE, self::GROUP_FRONT_READ_SINGLE])]
    public ?string $paymentModuleTitle = null;

    // Null once the module has been deleted: the order keeps the name the module
    // carried, in deliveryModuleTitle, and stops pointing at a row that is gone.
    #[Relation(targetResource: Module::class, relationAlias: 'ModuleRelatedByDeliveryModuleId')]
    #[Column(propelSetter: 'setDeliveryModuleId')]
    #[Groups([self::GROUP_ADMIN_READ_SINGLE, self::GROUP_ADMIN_WRITE, self::GROUP_FRONT_READ_SINGLE])]
    public ?Module $deliveryModule = null;

    #[Groups([self::GROUP_ADMIN_READ_SINGLE, self::GROUP_ADMIN_WRITE, self::GROUP_FRONT_READ_SINGLE])]
    public ?string $deliveryModuleTitle = null;

    /**
     * The note the buyer wrote for whoever receives the parcel, frozen on the order.
     *
     * Read only: it is what was printed on the delivery note, and an order already
     * shipped must not start saying something else. It never reaches the invoice — the
     * recipient reads the parcel, the buyer reads the bill.
     */
    #[Groups([self::GROUP_ADMIN_READ_SINGLE, self::GROUP_FRONT_READ_SINGLE])]
    public ?string $giftMessage = null;

    /**
     * The day the buyer asked to be delivered or to collect the order, as Y-m-d.
     *
     * A calendar day of the shop, not an instant: it is published as written so that no
     * client shifts it into the time zone of its browser. Null when the carrier offered
     * no date. Information of the order, never a state: a day gone by blocks nothing.
     */
    #[Column(propelFieldName: 'deliveryDay')]
    #[Groups([self::GROUP_ADMIN_READ, self::GROUP_FRONT_READ])]
    public ?string $deliveryDate = null;

    /**
     * The local hours of the slot the buyer picked, as H:i, copied on the order when it was
     * placed: they stay when the slot is edited or deleted from the carrier settings.
     */
    #[Column(propelFieldName: 'deliverySlotStartsAt')]
    #[Groups([self::GROUP_ADMIN_READ, self::GROUP_FRONT_READ])]
    public ?string $deliverySlotStart = null;

    #[Column(propelFieldName: 'deliverySlotEndsAt')]
    #[Groups([self::GROUP_ADMIN_READ, self::GROUP_FRONT_READ])]
    public ?string $deliverySlotEnd = null;

    #[Relation(targetResource: OrderStatus::class)]
    #[Groups([self::GROUP_ADMIN_READ, self::GROUP_ADMIN_WRITE, self::GROUP_FRONT_READ])]
    #[NotBlank(groups: [self::GROUP_ADMIN_WRITE])]
    #[Column(propelSetter: 'setStatusId')]
    public OrderStatus $orderStatus;

    // hydrateOutOfGroups: the account endpoints check `object.customer` -- an order
    // read through one of its lines carries the groups of the line, not its own.
    #[Relation(targetResource: Customer::class, hydrateOutOfGroups: true)]
    #[NotBlank(groups: [self::GROUP_ADMIN_WRITE])]
    #[Groups([self::GROUP_ADMIN_READ_SINGLE, self::GROUP_ADMIN_WRITE, self::GROUP_FRONT_READ_SINGLE])]
    public Customer $customer;

    #[Relation(targetResource: Currency::class)]
    #[NotBlank(groups: [self::GROUP_ADMIN_WRITE])]
    #[Groups([self::GROUP_ADMIN_READ_SINGLE, self::GROUP_ADMIN_WRITE, self::GROUP_FRONT_READ_SINGLE])]
    public Currency $currency;

    #[Relation(targetResource: Lang::class)]
    #[NotBlank(groups: [self::GROUP_ADMIN_WRITE])]
    #[Groups([self::GROUP_ADMIN_READ_SINGLE, self::GROUP_ADMIN_WRITE, self::GROUP_FRONT_READ_SINGLE])]
    public Lang $lang;

    #[NotBlank(groups: [self::GROUP_ADMIN_WRITE])]
    #[Groups([self::GROUP_ADMIN_READ_SINGLE, self::GROUP_ADMIN_WRITE])]
    public int $cartId;

    /**
     * @return array{revenue: string, cost: string, amount: string|null, markupRate: string|null, coefficient: string|null, revenueWithoutCost: string, linesWithoutCost: int}|null
     */
    public function getMargin(): ?array
    {
        $id = $this->orderModel()?->getId();

        return null === $id ? null : (new MarginCalculator())->forOrder((int) $id)->toArray();
    }

    #[Groups([self::GROUP_ADMIN_READ, self::GROUP_FRONT_READ])]
    public function getTotalAmount(): ?float
    {
        return $this->orderModel()?->getTotalAmountWithTaxesWithShipping() ?? 0.0;
    }

    #[Groups([self::GROUP_ADMIN_READ, self::GROUP_FRONT_READ])]
    public function getTotalAmountWithoutTaxes(): ?float
    {
        return $this->orderModel()?->getTotalAmountWithoutTaxes() ?? 0.0;
    }

    /**
     * The articles of the order without tax, before the discount, the service lines (a gift
     * wrapping) left out: totalAmountWithoutTaxes less what those lines were charged. The order
     * loop's TOTAL_GOODS_AMOUNT.
     */
    #[Groups([self::GROUP_ADMIN_READ, self::GROUP_FRONT_READ])]
    public function getTotalGoodsWithoutTaxes(): ?float
    {
        return $this->orderModel()?->getTotalGoodsWithoutTaxes() ?? 0.0;
    }

    /**
     * The same articles with their tax: the order loop's TOTAL_TAXED_GOODS_AMOUNT.
     */
    #[Groups([self::GROUP_ADMIN_READ, self::GROUP_FRONT_READ])]
    public function getTotalGoodsWithTaxes(): ?float
    {
        return $this->orderModel()?->getTotalGoodsWithTaxes() ?? 0.0;
    }

    #[Groups([self::GROUP_ADMIN_READ, self::GROUP_FRONT_READ])]
    public function getTotalAmountWithTaxBeforeDiscount(): ?float
    {
        $totalTaxedAmount = $this->getTotalAmount();
        $postage = $this->getPostage();
        $discount = $this->getDiscount();

        return MoneyRounding::toTheCent($totalTaxedAmount - $postage + $discount);
    }

    #[Groups([self::GROUP_ADMIN_READ, self::GROUP_FRONT_READ])]
    public function getAmountDiscountWithTaxes(): ?float
    {
        return $this->orderModel()?->getAmountDiscountWithTaxes() ?? 0.0;
    }

    #[Groups([self::GROUP_ADMIN_READ, self::GROUP_FRONT_READ])]
    public function getTotalAmountWithTaxesAfterDiscount(): ?float
    {
        return $this->orderModel()?->getTotalAmountWithTaxesAfterDiscount() ?? 0.0;
    }

    /**
     * The discount of the order without its tax: what the order loop calls DISCOUNT_WITHOUT_TAX,
     * read through the same method of the model. A theme that shows untaxed prices reads it
     * rather than working the tax out of the taxed discount.
     */
    #[Groups([self::GROUP_ADMIN_READ_SINGLE, self::GROUP_FRONT_READ_SINGLE])]
    public function getAmountDiscountWithoutTaxes(): ?float
    {
        return $this->orderModel()?->getAmountDiscountWithoutTaxes() ?? 0.0;
    }

    /**
     * The goods of the order without tax, once the discount is taken off and the postage left
     * out, as totalAmountWithTaxesAfterDiscount does for the taxed total. The postage is in
     * totalAmountWithoutTaxesWithShipping.
     */
    #[Groups([self::GROUP_ADMIN_READ_SINGLE, self::GROUP_FRONT_READ_SINGLE])]
    public function getTotalAmountWithoutTaxesAfterDiscount(): ?float
    {
        return $this->orderModel()?->getTotalAmountWithoutTaxesAfterDiscount() ?? 0.0;
    }

    /**
     * All the tax of the order, postage included and discount taken off: the one figure that
     * makes totalAmountWithoutTaxesAfterDiscount + totalShippingWithoutTaxes + totalTaxAmount
     * equal totalAmount, and totalAmountWithoutTaxesWithShipping + totalTaxAmount with it,
     * whichever rounding mode the order was invoiced with. It is the order loop's TOTAL_TAX,
     * read through the same method of the model.
     */
    #[Groups([self::GROUP_ADMIN_READ_SINGLE, self::GROUP_FRONT_READ_SINGLE])]
    public function getTotalTaxAmount(): ?float
    {
        return $this->orderModel()?->getTotalTaxAmount() ?? 0.0;
    }

    /**
     * What the order is worth without tax, postage included and discount taken off: the
     * untaxed counterpart of totalAmount, and the order loop's TOTAL_AMOUNT. A theme that
     * shows untaxed prices prints it as the total instead of adding the postage to the goods.
     */
    #[Groups([self::GROUP_ADMIN_READ_SINGLE, self::GROUP_FRONT_READ_SINGLE])]
    public function getTotalAmountWithoutTaxesWithShipping(): ?float
    {
        return $this->orderModel()?->getTotalAmountWithoutTaxesWithShipping() ?? 0.0;
    }

    /**
     * The postage without its tax (the order loop's POSTAGE_UNTAXED).
     */
    #[Groups([self::GROUP_ADMIN_READ_SINGLE, self::GROUP_FRONT_READ_SINGLE])]
    public function getTotalShippingWithoutTaxes(): ?float
    {
        return $this->orderModel()?->getTotalShippingWithoutTaxes() ?? 0.0;
    }

    private function orderModel(): ?OrderModel
    {
        $propelModel = $this->getPropelModel();

        if (!$propelModel instanceof OrderModel) {
            $propelModel = OrderQuery::create()->findOneById($this->getId());
            $this->setPropelModel($propelModel);
        }

        return $propelModel;
    }

    #[Groups([self::GROUP_ADMIN_READ, self::GROUP_FRONT_READ])]
    public function getTotalShippingWithTaxes(): ?float
    {
        return $this->orderModel()?->getTotalShippingWithTaxes() ?? 0.0;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function setId(?int $id): self
    {
        $this->id = $id;

        return $this;
    }

    public function getRef(): ?string
    {
        return $this->ref;
    }

    public function setRef(?string $ref): self
    {
        $this->ref = $ref;

        return $this;
    }

    public function getSaleUnitId(): ?int
    {
        return $this->saleUnitId;
    }

    public function setSaleUnitId(?int $saleUnitId): self
    {
        $this->saleUnitId = $saleUnitId;

        return $this;
    }

    public function getInvoiceDate(): ?\DateTime
    {
        return $this->invoiceDate;
    }

    public function setInvoiceDate(?\DateTime $invoiceDate): self
    {
        $this->invoiceDate = $invoiceDate;

        return $this;
    }

    public function getCurrencyRate(): float
    {
        return $this->currencyRate;
    }

    public function setCurrencyRate(float $currencyRate): self
    {
        $this->currencyRate = $currencyRate;

        return $this;
    }

    public function getCreatedAt(): ?\DateTime
    {
        return $this->createdAt;
    }

    public function setCreatedAt(?\DateTime $createdAt): self
    {
        $this->createdAt = $createdAt;

        return $this;
    }

    public function getUpdatedAt(): ?\DateTime
    {
        return $this->updatedAt;
    }

    public function setUpdatedAt(?\DateTime $updatedAt): self
    {
        $this->updatedAt = $updatedAt;

        return $this;
    }

    public function getDiscount(): ?float
    {
        return $this->discount;
    }

    public function setDiscount(?float $discount): self
    {
        $this->discount = $discount;

        return $this;
    }

    public function getVatExempted(): ?bool
    {
        return $this->vatExempted;
    }

    public function setVatExempted(?bool $vatExempted): self
    {
        $this->vatExempted = $vatExempted;

        return $this;
    }

    public function getCustomerDiscountRate(): ?float
    {
        return $this->customerDiscountRate;
    }

    public function setCustomerDiscountRate(?float $customerDiscountRate): self
    {
        $this->customerDiscountRate = $customerDiscountRate;

        return $this;
    }

    public function getCustomerGroupId(): ?int
    {
        return $this->customerGroupId;
    }

    public function setCustomerGroupId(?int $customerGroupId): self
    {
        $this->customerGroupId = $customerGroupId;

        return $this;
    }

    public function getCustomerGroupCode(): ?string
    {
        return $this->customerGroupCode;
    }

    public function setCustomerGroupCode(?string $customerGroupCode): self
    {
        $this->customerGroupCode = $customerGroupCode;

        return $this;
    }

    public function getCustomerGroupDiscountRate(): ?float
    {
        return $this->customerGroupDiscountRate;
    }

    public function setCustomerGroupDiscountRate(?float $customerGroupDiscountRate): self
    {
        $this->customerGroupDiscountRate = $customerGroupDiscountRate;

        return $this;
    }

    public function getCustomerGroupDisplayTaxedPrice(): ?bool
    {
        return $this->customerGroupDisplayTaxedPrice;
    }

    public function setCustomerGroupDisplayTaxedPrice(?bool $customerGroupDisplayTaxedPrice): self
    {
        $this->customerGroupDisplayTaxedPrice = $customerGroupDisplayTaxedPrice;

        return $this;
    }

    public function getPostage(): float
    {
        return MoneyRounding::toTheCent($this->postage);
    }

    public function setPostage(float $postage): self
    {
        $this->postage = $postage;

        return $this;
    }

    public function getPostageTax(): float
    {
        $model = $this->getPropelModel();

        return $model instanceof OrderModel ? $model->getTotalShippingTaxAmount() : MoneyRounding::toTheCent($this->postageTax);
    }

    public function setPostageTax(float $postageTax): self
    {
        $this->postageTax = $postageTax;

        return $this;
    }

    public function getPostageTaxRuleTitle(): ?string
    {
        return $this->postageTaxRuleTitle;
    }

    public function setPostageTaxRuleTitle(?string $postageTaxRuleTitle): self
    {
        $this->postageTaxRuleTitle = $postageTaxRuleTitle;

        return $this;
    }

    public function getTransactionRef(): ?string
    {
        return $this->transactionRef;
    }

    public function setTransactionRef(?string $transactionRef): self
    {
        $this->transactionRef = $transactionRef;

        return $this;
    }

    public function getDeliveryRef(): ?string
    {
        return $this->deliveryRef;
    }

    public function setDeliveryRef(?string $deliveryRef): self
    {
        $this->deliveryRef = $deliveryRef;

        return $this;
    }

    public function getDeliveryTrackingUrl(): ?string
    {
        return $this->deliveryTrackingUrl;
    }

    public function setDeliveryTrackingUrl(?string $deliveryTrackingUrl): self
    {
        $this->deliveryTrackingUrl = $deliveryTrackingUrl;

        return $this;
    }

    public function getInvoiceRef(): ?string
    {
        return $this->invoiceRef;
    }

    public function setInvoiceRef(?string $invoiceRef): self
    {
        $this->invoiceRef = $invoiceRef;

        return $this;
    }

    public function getOrderProducts(): array
    {
        return $this->orderProducts;
    }

    public function setOrderProducts(array $orderProducts): self
    {
        $this->orderProducts = $orderProducts;

        return $this;
    }

    /**
     * @return list<OrderShipment>
     */
    public function getOrderShipments(): array
    {
        return $this->orderShipments;
    }

    /**
     * @param list<OrderShipment> $orderShipments
     */
    public function setOrderShipments(array $orderShipments): self
    {
        $this->orderShipments = $orderShipments;

        return $this;
    }

    /**
     * @return list<OrderPaymentPart>
     */
    public function getPaymentParts(): array
    {
        return $this->paymentParts;
    }

    /**
     * @param list<OrderPaymentPart> $paymentParts
     */
    public function setPaymentParts(array $paymentParts): self
    {
        // The collection comes back in whatever order the index gave it; the
        // settlement order is the position, then the id for equal positions.
        usort($paymentParts, static fn (OrderPaymentPart $a, OrderPaymentPart $b): int => [$a->position, $a->id] <=> [$b->position, $b->id]);
        $this->paymentParts = $paymentParts;

        return $this;
    }

    public function getOrderCoupons(): array
    {
        return $this->orderCoupons;
    }

    public function setOrderCoupons(array $orderCoupons): self
    {
        $this->orderCoupons = $orderCoupons;

        return $this;
    }

    public function getInvoiceOrderAddress(): OrderAddress
    {
        return $this->invoiceOrderAddress;
    }

    public function setInvoiceOrderAddress(OrderAddress $invoiceOrderAddress): self
    {
        $this->invoiceOrderAddress = $invoiceOrderAddress;

        return $this;
    }

    public function getDeliveryOrderAddress(): OrderAddress
    {
        return $this->deliveryOrderAddress;
    }

    public function setDeliveryOrderAddress(OrderAddress $deliveryOrderAddress): self
    {
        $this->deliveryOrderAddress = $deliveryOrderAddress;

        return $this;
    }

    public function getPaymentModule(): ?Module
    {
        return $this->paymentModule;
    }

    public function setPaymentModule(?Module $paymentModule): self
    {
        $this->paymentModule = $paymentModule;

        return $this;
    }

    public function getPaymentModuleTitle(): ?string
    {
        return $this->paymentModuleTitle;
    }

    public function setPaymentModuleTitle(?string $paymentModuleTitle): self
    {
        $this->paymentModuleTitle = $paymentModuleTitle;

        return $this;
    }

    public function getDeliveryModule(): ?Module
    {
        return $this->deliveryModule;
    }

    public function setDeliveryModule(?Module $deliveryModule): self
    {
        $this->deliveryModule = $deliveryModule;

        return $this;
    }

    public function getDeliveryModuleTitle(): ?string
    {
        return $this->deliveryModuleTitle;
    }

    public function setDeliveryModuleTitle(?string $deliveryModuleTitle): self
    {
        $this->deliveryModuleTitle = $deliveryModuleTitle;

        return $this;
    }

    public function getGiftMessage(): ?string
    {
        return $this->giftMessage;
    }

    public function getDeliveryDate(): ?string
    {
        return $this->deliveryDate;
    }

    public function setDeliveryDate(?string $deliveryDate): self
    {
        $this->deliveryDate = $deliveryDate;

        return $this;
    }

    public function getDeliverySlotStart(): ?string
    {
        return $this->deliverySlotStart;
    }

    public function setDeliverySlotStart(?string $deliverySlotStart): self
    {
        $this->deliverySlotStart = $deliverySlotStart;

        return $this;
    }

    public function getDeliverySlotEnd(): ?string
    {
        return $this->deliverySlotEnd;
    }

    public function setDeliverySlotEnd(?string $deliverySlotEnd): self
    {
        $this->deliverySlotEnd = $deliverySlotEnd;

        return $this;
    }

    public function setGiftMessage(?string $giftMessage): self
    {
        $this->giftMessage = $giftMessage;

        return $this;
    }

    public function getOrderStatus(): OrderStatus
    {
        return $this->orderStatus;
    }

    public function setOrderStatus(OrderStatus $orderStatus): self
    {
        $this->orderStatus = $orderStatus;

        return $this;
    }

    public function getCustomer(): Customer
    {
        return $this->customer;
    }

    public function setCustomer(Customer $customer): self
    {
        $this->customer = $customer;

        return $this;
    }

    public function getCurrency(): Currency
    {
        return $this->currency;
    }

    public function setCurrency(Currency $currency): self
    {
        $this->currency = $currency;

        return $this;
    }

    public function getLang(): Lang
    {
        return $this->lang;
    }

    public function setLang(Lang $lang): self
    {
        $this->lang = $lang;

        return $this;
    }

    public function getCartId(): int
    {
        return $this->cartId;
    }

    public function setCartId(int $cartId): self
    {
        $this->cartId = $cartId;

        return $this;
    }

    public static function getPropelRelatedTableMap(): ?TableMap
    {
        return new OrderTableMap();
    }
}
