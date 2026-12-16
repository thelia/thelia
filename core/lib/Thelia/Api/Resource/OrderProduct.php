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
use Propel\Runtime\Map\TableMap;
use Symfony\Component\Serializer\Annotation\Groups;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\NotNull;
use Symfony\Component\Validator\Constraints\Type;
use Thelia\Api\Bridge\Propel\Attribute\Relation;
use Thelia\Api\Bridge\Propel\Filter\BooleanFilter;
use Thelia\Api\Bridge\Propel\Filter\SearchFilter;
use Thelia\Api\Security\PurchasePriceVoter;
use Thelia\Model\AttributeCombination;
use Thelia\Model\AttributeCombinationQuery;
use Thelia\Model\Map\OrderProductTableMap;
use Thelia\Model\OrderProduct as OrderProductModel;
use Thelia\Model\ProductQuery;

#[ApiResource(
    operations: [
        new GetCollection(
            uriTemplate: '/admin/order_products',
        ),
        new Post(
            uriTemplate: '/admin/order_products',
        ),
        new Get(
            uriTemplate: '/admin/order_products/{id}',
            normalizationContext: ['groups' => [self::GROUP_ADMIN_READ, self::GROUP_ADMIN_READ_SINGLE]],
        ),
        new Put(
            uriTemplate: '/admin/order_products/{id}',
        ),
        new Patch(
            uriTemplate: '/admin/order_products/{id}',
        ),
        new Delete(
            uriTemplate: '/admin/order_products/{id}',
        ),
    ],
    normalizationContext: ['groups' => [self::GROUP_ADMIN_READ]],
    denormalizationContext: ['groups' => [self::GROUP_ADMIN_WRITE]],
)]
#[ApiResource(
    operations: [
        new GetCollection(
            uriTemplate: '/front/account/order_products',
            extraProperties: ['usesForCustomer' => ['order']],
        ),
        new Get(
            uriTemplate: '/front/account/order_products/{id}',
            normalizationContext: ['groups' => [self::GROUP_FRONT_READ, self::GROUP_FRONT_READ_SINGLE]],
            security: 'object.order.customer.getId() == user.getId()',
        ),
    ],
    normalizationContext: ['groups' => [self::GROUP_FRONT_READ]],
)]
#[QueryParameter(key: 'id', filter: SearchFilter::class, property: 'id')]
#[QueryParameter(key: 'id[]', filter: SearchFilter::class, property: 'id')]
#[QueryParameter(key: 'productSaleElementsId', filter: SearchFilter::class, property: 'productSaleElementsId', filterContext: 'exact')]
#[QueryParameter(key: 'productSaleElementsId[]', filter: SearchFilter::class, property: 'productSaleElementsId', filterContext: 'exact')]
#[QueryParameter(key: 'productSaleElementsRef', filter: SearchFilter::class, property: 'productSaleElementsRef', filterContext: 'exact')]
#[QueryParameter(key: 'productSaleElementsRef[]', filter: SearchFilter::class, property: 'productSaleElementsRef', filterContext: 'exact')]
#[QueryParameter(key: 'productRef', filter: SearchFilter::class, property: 'productRef', filterContext: 'exact')]
#[QueryParameter(key: 'productRef[]', filter: SearchFilter::class, property: 'productRef', filterContext: 'exact')]
#[QueryParameter(key: 'order.id', filter: SearchFilter::class, property: 'order.id', filterContext: ['strategy' => 'exact', 'fieldPath' => 'order_product.order_id'])]
#[QueryParameter(key: 'virtual', filter: BooleanFilter::class, property: 'virtual')]
class OrderProduct implements PropelResourceInterface
{
    use PropelResourceTrait;

    public const GROUP_ADMIN_READ = 'admin:order_product:read';
    public const GROUP_ADMIN_READ_SINGLE = 'admin:order_product:read:single';
    public const GROUP_ADMIN_WRITE = 'admin:order_product:write';
    public const GROUP_FRONT_READ = 'front:order_product:read';
    public const GROUP_FRONT_READ_SINGLE = 'front:order_product:read:single';

    #[Groups([self::GROUP_ADMIN_READ,
        Order::GROUP_ADMIN_READ,
        Order::GROUP_FRONT_READ_SINGLE,
        self::GROUP_FRONT_READ,
        OrderReturn::GROUP_ADMIN_READ,
        OrderReturn::GROUP_FRONT_READ,
        OrderReturnLine::GROUP_ADMIN_READ,
        OrderReturnLine::GROUP_FRONT_READ,
        OrderShipment::GROUP_ADMIN_READ_SINGLE,
        OrderShipment::GROUP_FRONT_READ_SINGLE,
    ])]
    public ?int $id = null;

    // hydrateOutOfGroups: the account endpoint checks `object.order.customer`
    // before answering with a line.
    #[Relation(targetResource: Order::class, hydrateOutOfGroups: true)]
    #[Groups([self::GROUP_ADMIN_READ_SINGLE, self::GROUP_FRONT_READ])]
    public Order $order;

    private $orderId;

    #[Groups([
        self::GROUP_ADMIN_READ,
        self::GROUP_ADMIN_WRITE,
        Order::GROUP_ADMIN_READ_SINGLE,
        Order::GROUP_FRONT_READ_SINGLE,
        Order::GROUP_ADMIN_WRITE,
        self::GROUP_FRONT_READ,
        OrderReturn::GROUP_ADMIN_READ,
        OrderReturn::GROUP_FRONT_READ,
        OrderReturnLine::GROUP_ADMIN_READ,
        OrderReturnLine::GROUP_FRONT_READ,
        OrderShipment::GROUP_ADMIN_READ_SINGLE,
        OrderShipment::GROUP_FRONT_READ_SINGLE,
    ])]
    #[NotBlank(groups: [Order::GROUP_ADMIN_WRITE])]
    public string $productRef;

    #[Groups([
        self::GROUP_ADMIN_READ,
        self::GROUP_ADMIN_WRITE,
        Order::GROUP_ADMIN_READ_SINGLE,
        Order::GROUP_FRONT_READ_SINGLE,
        Order::GROUP_ADMIN_WRITE,
        self::GROUP_FRONT_READ_SINGLE,
        OrderReturn::GROUP_ADMIN_READ,
        OrderReturn::GROUP_FRONT_READ,
        OrderReturnLine::GROUP_ADMIN_READ,
        OrderReturnLine::GROUP_FRONT_READ,
        OrderShipment::GROUP_ADMIN_READ_SINGLE,
        OrderShipment::GROUP_FRONT_READ_SINGLE,
    ])]
    #[NotBlank(groups: [Order::GROUP_ADMIN_WRITE])]
    public string $productSaleElementsRef;

    #[Groups([
        self::GROUP_ADMIN_READ,
        self::GROUP_ADMIN_WRITE,
        Order::GROUP_ADMIN_READ_SINGLE,
        Order::GROUP_FRONT_READ_SINGLE,
        Order::GROUP_ADMIN_WRITE,
        self::GROUP_FRONT_READ_SINGLE,
    ])]
    public ?int $productSaleElementsId = null;

    #[Groups([
        self::GROUP_ADMIN_READ,
        self::GROUP_ADMIN_WRITE,
        Order::GROUP_ADMIN_READ_SINGLE,
        Order::GROUP_FRONT_READ_SINGLE,
        self::GROUP_FRONT_READ_SINGLE,
        OrderReturn::GROUP_ADMIN_READ,
        OrderReturn::GROUP_FRONT_READ,
        OrderReturnLine::GROUP_ADMIN_READ,
        OrderReturnLine::GROUP_FRONT_READ,
        OrderShipment::GROUP_ADMIN_READ_SINGLE,
        OrderShipment::GROUP_FRONT_READ_SINGLE,
    ])]
    public ?string $title = null;

    #[Groups([
        self::GROUP_ADMIN_READ,
        self::GROUP_ADMIN_WRITE,
        self::GROUP_FRONT_READ_SINGLE,
    ])]
    public ?string $chapo = null;

    #[Groups([
        self::GROUP_ADMIN_READ,
        self::GROUP_ADMIN_WRITE,
        self::GROUP_FRONT_READ_SINGLE,
    ])]
    public ?string $description = null;

    #[Groups([self::GROUP_ADMIN_READ, self::GROUP_ADMIN_WRITE, self::GROUP_FRONT_READ_SINGLE])]
    public ?string $postscriptum = null;

    #[Groups([
        self::GROUP_ADMIN_READ,
        self::GROUP_ADMIN_WRITE,
        Order::GROUP_ADMIN_READ_SINGLE,
        Order::GROUP_FRONT_READ_SINGLE,
        Order::GROUP_ADMIN_WRITE,
        self::GROUP_FRONT_READ,
        OrderReturn::GROUP_ADMIN_READ,
        OrderReturn::GROUP_FRONT_READ,
        OrderReturnLine::GROUP_ADMIN_READ,
        OrderReturnLine::GROUP_FRONT_READ,
        OrderShipment::GROUP_ADMIN_READ_SINGLE,
        OrderShipment::GROUP_FRONT_READ_SINGLE,
    ])]
    #[NotBlank(groups: [Order::GROUP_ADMIN_WRITE])]
    // order_product.quantity is a DOUBLE: a line of goods sold by weight carries
    // grams, not units. An int here billed 300.5 g as 300 g.
    public float $quantity;

    #[Groups([
        self::GROUP_ADMIN_READ,
        self::GROUP_ADMIN_WRITE,
        Order::GROUP_ADMIN_READ_SINGLE,
        Order::GROUP_FRONT_READ_SINGLE,
        Order::GROUP_ADMIN_WRITE,
        self::GROUP_FRONT_READ,
        OrderReturn::GROUP_ADMIN_READ,
        OrderReturn::GROUP_FRONT_READ,
        OrderReturnLine::GROUP_ADMIN_READ,
        OrderReturnLine::GROUP_FRONT_READ,
        OrderShipment::GROUP_ADMIN_READ_SINGLE,
        OrderShipment::GROUP_FRONT_READ_SINGLE,
    ])]
    #[NotBlank(groups: [Order::GROUP_ADMIN_WRITE])]
    public float $price;

    #[Groups([
        self::GROUP_ADMIN_READ,
        self::GROUP_ADMIN_WRITE,
        Order::GROUP_ADMIN_READ_SINGLE,
        Order::GROUP_FRONT_READ_SINGLE,
        Order::GROUP_ADMIN_WRITE,
        self::GROUP_FRONT_READ,
    ])]
    public ?float $promoPrice = null;

    /**
     * The taxed price of one unit as the line was charged: the promotional price and its tax
     * for a line bought on promotion (the order loop's REAL_TAXED_PRICE), the price and its
     * tax otherwise.
     */
    #[Groups([self::GROUP_ADMIN_READ, Order::GROUP_ADMIN_READ_SINGLE, Order::GROUP_FRONT_READ_SINGLE, self::GROUP_FRONT_READ])]
    public ?float $unitTaxedPrice = null;

    /**
     * The taxed price of one unit before the promotion: the crossed-out price of a line bought
     * on promotion, and the price itself of a line that was not (the order loop's TAXED_PRICE).
     */
    #[Groups([self::GROUP_ADMIN_READ, Order::GROUP_ADMIN_READ_SINGLE, Order::GROUP_FRONT_READ_SINGLE, self::GROUP_FRONT_READ])]
    public ?float $unitTaxedPriceBeforePromotion = null;

    /**
     * The taxed promotional price of one unit, whether or not the line was bought on promotion
     * (the order loop's TAXED_PROMO_PRICE).
     */
    #[Groups([self::GROUP_ADMIN_READ, Order::GROUP_ADMIN_READ_SINGLE, Order::GROUP_FRONT_READ_SINGLE, self::GROUP_FRONT_READ])]
    public ?float $taxedPromoPrice = null;

    /**
     * What the line was charged without tax, for its whole quantity: the promotional price when
     * the line was bought on promotion, built the way the rounding mode of the order builds the
     * order total (the order product loop's REAL_TOTAL_PRICE). A service line, a gift wrapping,
     * is stated with it, and a theme never multiplies a unit price by a quantity.
     */
    #[Groups([self::GROUP_ADMIN_READ, Order::GROUP_ADMIN_READ_SINGLE, Order::GROUP_FRONT_READ_SINGLE, self::GROUP_FRONT_READ])]
    public ?float $lineTotalWithoutTaxes = null;

    /**
     * The same with its tax: what the buyer paid for the line (REAL_TOTAL_TAXED_PRICE).
     */
    #[Groups([self::GROUP_ADMIN_READ, Order::GROUP_ADMIN_READ_SINGLE, Order::GROUP_FRONT_READ_SINGLE, self::GROUP_FRONT_READ])]
    public ?float $lineTotalWithTaxes = null;

    #[Groups([self::GROUP_ADMIN_READ,
        self::GROUP_ADMIN_WRITE,
        Order::GROUP_ADMIN_READ_SINGLE,
        Order::GROUP_FRONT_READ_SINGLE,
        Order::GROUP_ADMIN_WRITE,
        self::GROUP_FRONT_READ_SINGLE,
    ])]
    #[Type(type: 'bool', groups: [Order::GROUP_ADMIN_WRITE])]
    #[NotNull(groups: [Order::GROUP_ADMIN_WRITE])]
    public bool $wasNew;

    #[Groups([
        self::GROUP_ADMIN_READ,
        self::GROUP_ADMIN_WRITE,
        Order::GROUP_ADMIN_READ_SINGLE,
        Order::GROUP_FRONT_READ_SINGLE,
        Order::GROUP_ADMIN_WRITE,
        self::GROUP_FRONT_READ_SINGLE,
    ])]
    #[Type(type: 'bool', groups: [Order::GROUP_ADMIN_WRITE])]
    #[NotNull(groups: [Order::GROUP_ADMIN_WRITE])]
    public bool $wasInPromo;

    #[Groups([
        self::GROUP_ADMIN_READ,
        self::GROUP_ADMIN_WRITE,
        Order::GROUP_ADMIN_READ_SINGLE,
        Order::GROUP_FRONT_READ_SINGLE,
        Order::GROUP_ADMIN_WRITE,
        self::GROUP_FRONT_READ_SINGLE,
    ])]
    public ?string $weight = null;

    #[Groups([
        self::GROUP_ADMIN_READ,
        self::GROUP_ADMIN_WRITE,
        Order::GROUP_ADMIN_READ_SINGLE,
        Order::GROUP_FRONT_READ_SINGLE,
        Order::GROUP_ADMIN_WRITE,
        self::GROUP_FRONT_READ_SINGLE,
    ])]
    public ?string $eanCode = null;

    /** The manufacturer part number of the combination as it was when the order was placed. */
    #[Groups([
        self::GROUP_ADMIN_READ,
        self::GROUP_ADMIN_WRITE,
        Order::GROUP_ADMIN_READ_SINGLE,
        Order::GROUP_FRONT_READ_SINGLE,
        Order::GROUP_ADMIN_WRITE,
        self::GROUP_FRONT_READ_SINGLE,
    ])]
    public ?string $mpn = null;

    /**
     * The unit cost excluding taxes, in the default currency, frozen when the order was
     * placed; null when unknown, never zero. Read only, for the administrators who hold the
     * right on the purchase prices and margins: no customer group ever carries it.
     */
    #[Groups([self::GROUP_ADMIN_READ, Order::GROUP_ADMIN_READ_SINGLE])]
    #[ApiProperty(
        description: 'Unit cost excluding taxes in the default currency, frozen when the order was placed. Null: unknown. Needs the right on the purchase prices and margins.',
        writable: false,
        security: 'is_granted("'.PurchasePriceVoter::VIEW.'")',
    )]
    public ?string $unitCost = null;

    /** Whether the line was sold above the physical stock. Read only: frozen when the order is placed. */
    #[Groups([
        self::GROUP_ADMIN_READ,
        Order::GROUP_ADMIN_READ_SINGLE,
        Order::GROUP_FRONT_READ_SINGLE,
        self::GROUP_FRONT_READ_SINGLE,
    ])]
    public bool $isPreorder = false;

    /** The date the stock of the combination was expected again when the line was ordered. Read only, frozen on preorder lines. */
    #[Groups([
        self::GROUP_ADMIN_READ,
        Order::GROUP_ADMIN_READ_SINGLE,
        Order::GROUP_FRONT_READ_SINGLE,
        self::GROUP_FRONT_READ_SINGLE,
    ])]
    public ?\DateTime $restockDate = null;

    /**
     * The unit of measure the combination was sold in, frozen when the order was placed
     * ("kg"); null for a line sold without a unit, and for every line placed before.
     */
    #[Groups([
        self::GROUP_ADMIN_READ,
        Order::GROUP_ADMIN_READ_SINGLE,
        Order::GROUP_FRONT_READ_SINGLE,
        self::GROUP_FRONT_READ,
        OrderShipment::GROUP_ADMIN_READ_SINGLE,
        OrderShipment::GROUP_FRONT_READ_SINGLE,
    ])]
    public ?string $unitCode = null;

    /**
     * The decimals the quantity was sold with, frozen when the order was placed: 2 writes
     * 1.25 kg as "1,25 kg", 0 sells by the piece, as every line placed before.
     */
    #[Groups([
        self::GROUP_ADMIN_READ,
        Order::GROUP_ADMIN_READ_SINGLE,
        Order::GROUP_FRONT_READ_SINGLE,
        self::GROUP_FRONT_READ,
        OrderShipment::GROUP_ADMIN_READ_SINGLE,
        OrderShipment::GROUP_FRONT_READ_SINGLE,
    ])]
    public int $quantityDecimals = 0;

    #[Groups([
        self::GROUP_ADMIN_READ,
        self::GROUP_ADMIN_WRITE,
        Order::GROUP_ADMIN_WRITE,
        self::GROUP_FRONT_READ_SINGLE,
    ])]
    public ?string $taxRuleTitle = null;

    #[Groups([self::GROUP_ADMIN_READ, self::GROUP_ADMIN_WRITE, Order::GROUP_ADMIN_WRITE, self::GROUP_FRONT_READ_SINGLE])]
    public ?string $taxRuleDescription = null;

    /**
     * The id of the bundle line this line is a component of; null on every other line. The
     * front reads it to group the components under their pack, and cannot write it.
     */
    #[Groups([self::GROUP_ADMIN_READ, self::GROUP_ADMIN_WRITE, Order::GROUP_ADMIN_WRITE, Order::GROUP_FRONT_READ_SINGLE, self::GROUP_FRONT_READ_SINGLE])]
    public ?int $parent = null;

    #[Groups([
        self::GROUP_ADMIN_READ,
        self::GROUP_ADMIN_WRITE,
        Order::GROUP_ADMIN_WRITE,
        Order::GROUP_FRONT_READ_SINGLE,
        self::GROUP_FRONT_READ_SINGLE,
    ])]
    #[Type(type: 'bool', groups: [Order::GROUP_ADMIN_WRITE])]
    #[NotNull(groups: [Order::GROUP_ADMIN_WRITE])]
    public bool $virtual;

    #[Groups([
        self::GROUP_ADMIN_READ,
        self::GROUP_ADMIN_WRITE,
        Order::GROUP_ADMIN_WRITE,
        Order::GROUP_FRONT_READ_SINGLE,
        self::GROUP_FRONT_READ_SINGLE,
    ])]
    public ?string $virtualDocument = null;

    /**
     * Whether a promotion offered this line. Read only: the order says what the cart
     * said when it was placed, and no caller gets to turn a paid line into a gift.
     */
    #[Groups([self::GROUP_ADMIN_READ, Order::GROUP_FRONT_READ_SINGLE, self::GROUP_FRONT_READ_SINGLE])]
    public bool $isOffered = false;

    /**
     * What the line stands for: a good taken off the catalogue, a service the shop
     * invoiced beside them, a bundle or one of its components. Read only, for the reason
     * isOffered is: the order says what was sold, and no caller turns a wrapping into a
     * product after the fact.
     *
     * A theme reads it to leave the service lines out of the list of things to ship, and
     * to state them where it states the postage instead.
     */
    #[Groups([self::GROUP_ADMIN_READ, Order::GROUP_FRONT_READ_SINGLE, self::GROUP_FRONT_READ_SINGLE])]
    public string $lineType = OrderProductModel::LINE_TYPE_PRODUCT;

    #[Groups([self::GROUP_ADMIN_READ, self::GROUP_FRONT_READ_SINGLE])]
    public ?\DateTime $createdAt = null;

    #[Groups([self::GROUP_ADMIN_READ])]
    public ?\DateTime $updatedAt = null;

    #[Relation(targetResource: OrderProductTax::class)]
    #[Groups([
        self::GROUP_ADMIN_READ_SINGLE,
        Order::GROUP_ADMIN_READ_SINGLE,
        Order::GROUP_FRONT_READ_SINGLE,
        Order::GROUP_ADMIN_WRITE,
        self::GROUP_FRONT_READ_SINGLE,
    ])]
    #[NotBlank(groups: [Order::GROUP_ADMIN_WRITE])]
    public array $orderProductTaxes = [];

    #[Groups([
        Order::GROUP_FRONT_READ_SINGLE,
        self::GROUP_FRONT_READ,
    ])]
    public function getProductId(): ?int
    {
        if (null === $this->getProductRef()) {
            return null;
        }

        return ProductQuery::create()->findOneByRef($this->getProductRef())?->getId();
    }

    #[Groups([
        Order::GROUP_FRONT_READ_SINGLE,
        self::GROUP_FRONT_READ,
    ])]
    public function getAttribute(): ?array
    {
        $pseId = $this->getProductSaleElementsId();

        if (!$pseId) {
            return null;
        }

        return array_map(
            static fn (AttributeCombination $attributeCombination) => [$attributeCombination->getAttribute()->getTitle() => $attributeCombination->getAttributeAv()->getTitle()],
            AttributeCombinationQuery::create()->filterByProductSaleElementsId($pseId)->find()->getData(),
        );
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

    public function getOrder(): Order
    {
        return $this->order;
    }

    public function setOrder(Order $order): self
    {
        $this->order = $order;

        return $this;
    }

    public function getProductRef(): string
    {
        return $this->productRef;
    }

    public function setProductRef(string $productRef): self
    {
        $this->productRef = $productRef;

        return $this;
    }

    public function getProductSaleElementsRef(): string
    {
        return $this->productSaleElementsRef;
    }

    public function setProductSaleElementsRef(string $productSaleElementsRef): self
    {
        $this->productSaleElementsRef = $productSaleElementsRef;

        return $this;
    }

    public function getProductSaleElementsId(): ?int
    {
        return $this->productSaleElementsId;
    }

    public function setProductSaleElementsId(?int $productSaleElementsId): self
    {
        $this->productSaleElementsId = $productSaleElementsId;

        return $this;
    }

    public function getTitle(): ?string
    {
        return $this->title;
    }

    public function setTitle(?string $title): self
    {
        $this->title = $title;

        return $this;
    }

    public function getChapo(): ?string
    {
        return $this->chapo;
    }

    public function setChapo(?string $chapo): self
    {
        $this->chapo = $chapo;

        return $this;
    }

    public function getDescription(): ?string
    {
        return $this->description;
    }

    public function setDescription(?string $description): self
    {
        $this->description = $description;

        return $this;
    }

    public function getPostscriptum(): ?string
    {
        return $this->postscriptum;
    }

    public function setPostscriptum(?string $postscriptum): self
    {
        $this->postscriptum = $postscriptum;

        return $this;
    }

    public function getQuantity(): float
    {
        return $this->quantity;
    }

    public function setQuantity(float $quantity): self
    {
        $this->quantity = $quantity;

        return $this;
    }

    public function getPrice(): float
    {
        return $this->unitAmount($this->price);
    }

    public function setPrice(float $price): self
    {
        $this->price = $price;

        return $this;
    }

    public function getPromoPrice(): ?float
    {
        return null === $this->promoPrice ? null : $this->unitAmount($this->promoPrice);
    }

    public function setPromoPrice(?float $promoPrice): self
    {
        $this->promoPrice = $promoPrice;

        return $this;
    }

    public function getUnitTaxedPrice(): ?float
    {
        return null === $this->unitTaxedPrice ? null : $this->unitAmount($this->unitTaxedPrice);
    }

    public function getUnitTaxedPriceBeforePromotion(): ?float
    {
        return null === $this->unitTaxedPriceBeforePromotion ? null : $this->unitAmount($this->unitTaxedPriceBeforePromotion);
    }

    public function getTaxedPromoPrice(): ?float
    {
        return null === $this->taxedPromoPrice ? null : $this->unitAmount($this->taxedPromoPrice);
    }

    /**
     * Exposes a unit amount with the precision the order total was built from: the reading
     * of {@see OrderProductModel::roundUnitAmount()}, for a line that is not saved yet too.
     */
    private function unitAmount(float $amount): float
    {
        $propelModel = $this->getPropelModel();

        return ($propelModel instanceof OrderProductModel ? $propelModel : new OrderProductModel())->roundUnitAmount($amount);
    }

    public function isWasNew(): bool
    {
        return $this->wasNew;
    }

    public function setWasNew(bool $wasNew): self
    {
        $this->wasNew = $wasNew;

        return $this;
    }

    public function isWasInPromo(): bool
    {
        return $this->wasInPromo;
    }

    public function setWasInPromo(bool $wasInPromo): self
    {
        $this->wasInPromo = $wasInPromo;

        return $this;
    }

    public function getWeight(): ?string
    {
        return $this->weight;
    }

    public function setWeight(?string $weight): self
    {
        $this->weight = $weight;

        return $this;
    }

    public function getEanCode(): ?string
    {
        return $this->eanCode;
    }

    public function setEanCode(?string $eanCode): self
    {
        $this->eanCode = $eanCode;

        return $this;
    }

    public function getIsPreorder(): bool
    {
        return $this->isPreorder;
    }

    public function setIsPreorder(bool $isPreorder): self
    {
        $this->isPreorder = $isPreorder;

        return $this;
    }

    public function getRestockDate(): ?\DateTime
    {
        return $this->restockDate;
    }

    public function setRestockDate(?\DateTime $restockDate): self
    {
        $this->restockDate = $restockDate;

        return $this;
    }

    public function getUnitCost(): ?string
    {
        return $this->unitCost;
    }

    public function setUnitCost(?string $unitCost): self
    {
        $this->unitCost = $unitCost;

        return $this;
    }

    public function getMpn(): ?string
    {
        return $this->mpn;
    }

    public function setMpn(?string $mpn): self
    {
        $this->mpn = $mpn;

        return $this;
    }

    public function getUnitCode(): ?string
    {
        return $this->unitCode;
    }

    public function setUnitCode(?string $unitCode): self
    {
        $this->unitCode = $unitCode;

        return $this;
    }

    public function getQuantityDecimals(): int
    {
        return $this->quantityDecimals;
    }

    public function setQuantityDecimals(?int $quantityDecimals): self
    {
        $this->quantityDecimals = $quantityDecimals ?? 0;

        return $this;
    }

    public function getTaxRuleTitle(): ?string
    {
        return $this->taxRuleTitle;
    }

    public function setTaxRuleTitle(?string $taxRuleTitle): self
    {
        $this->taxRuleTitle = $taxRuleTitle;

        return $this;
    }

    public function getTaxRuleDescription(): ?string
    {
        return $this->taxRuleDescription;
    }

    public function setTaxRuleDescription(?string $taxRuleDescription): self
    {
        $this->taxRuleDescription = $taxRuleDescription;

        return $this;
    }

    public function getParent(): ?int
    {
        return $this->parent;
    }

    public function setParent(?int $parent): self
    {
        $this->parent = $parent;

        return $this;
    }

    public function isVirtual(): bool
    {
        return $this->virtual;
    }

    public function setVirtual(bool $virtual): self
    {
        $this->virtual = $virtual;

        return $this;
    }

    public function getVirtualDocument(): ?string
    {
        return $this->virtualDocument;
    }

    public function isOffered(): bool
    {
        return $this->isOffered;
    }

    public function getLineType(): string
    {
        return $this->lineType;
    }

    public function setLineType(string $lineType): self
    {
        $this->lineType = $lineType;

        return $this;
    }

    public function setIsOffered(bool $isOffered): self
    {
        $this->isOffered = $isOffered;

        return $this;
    }

    public function setVirtualDocument(?string $virtualDocument): self
    {
        $this->virtualDocument = $virtualDocument;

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

    public function getOrderProductTaxes(): array
    {
        return $this->orderProductTaxes;
    }

    public function setOrderProductTaxes(array $orderProductTaxes): self
    {
        $this->orderProductTaxes = $orderProductTaxes;

        return $this;
    }

    public function afterModelToResource(array $context): void
    {
        $operation = $context['operation'] ?? null;

        if (!$operation instanceof Get && !$operation instanceof GetCollection) {
            return;
        }

        $propelModel = $this->getPropelModel();

        if (!$propelModel instanceof OrderProductModel) {
            return;
        }

        // The taxes are read from the model, not from $orderProductTaxes: that
        // relation belongs to the single read only, while unitTaxedPrice is
        // returned by the collections too. A line with no tax row is taxed at
        // its price, not unknown.
        $this->unitTaxedPrice = $propelModel->getTaxedUnitPrice((bool) $propelModel->getWasInPromo());
        $this->unitTaxedPriceBeforePromotion = $propelModel->getTaxedUnitPrice(false);

        if (null !== $propelModel->getPromoPrice()) {
            $this->taxedPromoPrice = $propelModel->getTaxedUnitPrice(true);
        }

        $chargedTotals = $propelModel->getChargedLineTotals();
        $this->lineTotalWithoutTaxes = $chargedTotals['untaxed'];
        $this->lineTotalWithTaxes = $chargedTotals['taxed'];
    }

    public static function getPropelRelatedTableMap(): ?TableMap
    {
        return new OrderProductTableMap();
    }
}
