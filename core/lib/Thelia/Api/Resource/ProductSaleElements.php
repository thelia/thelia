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

use ApiPlatform\Metadata\ApiFilter;
use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\Put;
use Propel\Runtime\Map\TableMap;
use Symfony\Component\Serializer\Annotation\Groups;
use Symfony\Component\Validator\Constraints\Callback;
use Symfony\Component\Validator\Constraints\Choice;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\NotNull;
use Symfony\Component\Validator\Constraints\Positive;
use Symfony\Component\Validator\Constraints\PositiveOrZero;
use Symfony\Component\Validator\Constraints\Range;
use Symfony\Component\Validator\Context\ExecutionContextInterface;
use Thelia\Api\Bridge\Propel\Attribute\Relation;
use Thelia\Api\Bridge\Propel\Filter\BooleanFilter;
use Thelia\Api\Bridge\Propel\Filter\OrderFilter;
use Thelia\Api\Bridge\Propel\Filter\PromotionFilter;
use Thelia\Api\Bridge\Propel\Filter\SearchFilter;
use Thelia\Api\Bridge\Propel\Validator\GtinConstraint;
use Thelia\Api\State\Processor\ProductSaleElementsStockProcessor;
use Thelia\Domain\Catalog\Product\Identifier\InvalidMpnException;
use Thelia\Domain\Catalog\Quantity\InvalidQuantityRuleException;
use Thelia\Domain\Catalog\Quantity\PackagingCode;
use Thelia\Domain\Catalog\Quantity\QuantityConstraints;
use Thelia\Domain\Catalog\Quantity\QuantityRule;
use Thelia\Domain\Catalog\Quantity\QuantityScale;
use Thelia\Domain\Catalog\Quantity\UnitCode;
use Thelia\Domain\Catalog\Stock\OutOfStockPolicy;
use Thelia\Model\Map\ProductSaleElementsTableMap;
use Thelia\Model\ProductQuery as ProductModelQuery;
use Thelia\Model\ProductSaleElementsQuery;

#[ApiResource(
    operations: [
        new Post(
            uriTemplate: '/admin/product_sale_elements',
        ),
        new GetCollection(
            uriTemplate: '/admin/product_sale_elements',
        ),
        new Get(
            uriTemplate: '/admin/product_sale_elements/{id}',
            normalizationContext: ['groups' => [self::GROUP_ADMIN_READ, self::GROUP_ADMIN_READ_SINGLE]],
        ),
        new Put(
            uriTemplate: '/admin/product_sale_elements/{id}',
            processor: ProductSaleElementsStockProcessor::class,
        ),
        new Patch(
            uriTemplate: '/admin/product_sale_elements/{id}',
            processor: ProductSaleElementsStockProcessor::class,
        ),
        new Delete(
            uriTemplate: '/admin/product_sale_elements/{id}',
        ),
    ],
    normalizationContext: ['groups' => [self::GROUP_ADMIN_READ]],
    denormalizationContext: ['groups' => [self::GROUP_ADMIN_WRITE]],
)]
#[ApiResource(
    operations: [
        new GetCollection(
            uriTemplate: '/front/product_sale_elements',
        ),
        new Get(
            uriTemplate: '/front/product_sale_elements/{id}',
            normalizationContext: ['groups' => [self::GROUP_FRONT_READ, self::GROUP_FRONT_READ_SINGLE]],
        ),
    ],
    normalizationContext: ['groups' => [self::GROUP_FRONT_READ]],
)]
#[ApiFilter(
    filterClass: SearchFilter::class,
    properties: [
        'ref',
        'eanCode' => 'exact',
        'mpn' => 'exact',
        'product.id' => [
            'strategy' => 'exact',
            'fieldPath' => 'product_sale_elements.product_id',
        ],
    ],
)]
#[ApiFilter(
    filterClass: BooleanFilter::class,
    properties: [
        'isDefault',
        'newness',
        'visible',
    ],
)]
#[ApiFilter(
    filterClass: PromotionFilter::class,
    properties: ['promo'],
)]
#[ApiFilter(
    filterClass: OrderFilter::class,
    properties: [
        'ref',
        'position',
    ],
)]
class ProductSaleElements implements PropelResourceInterface
{
    use PropelResourceTrait;

    public const GROUP_ADMIN_READ = 'admin:product_sale_elements:read';
    public const GROUP_ADMIN_READ_SINGLE = 'admin:product_sale_elements:read:single';
    public const GROUP_ADMIN_WRITE = 'admin:product_sale_elements:write';
    public const GROUP_FRONT_READ = 'front:product_sale_elements:read';
    public const GROUP_FRONT_READ_SINGLE = 'front:product_sale_elements:read:single';

    #[Groups([
        self::GROUP_ADMIN_READ,
        self::GROUP_FRONT_READ,
        CartItem::GROUP_ADMIN_READ,
        CartItem::GROUP_FRONT_READ,
        ProductPrice::GROUP_ADMIN_READ,
        Product::GROUP_ADMIN_READ_SINGLE,
        Product::GROUP_FRONT_READ_SINGLE,
        Product::GROUP_ADMIN_WRITE_UPDATE,
        Product::GROUP_FRONT_READ,
        ProductAssociation::GROUP_ADMIN_READ,
        ProductAssociation::GROUP_FRONT_READ,
        Product::GROUP_ADMIN_WRITE_UPDATE,
    ])]
    public ?int $id = null;

    #[Relation(targetResource: Product::class)]
    #[Groups([self::GROUP_ADMIN_READ, self::GROUP_FRONT_READ_SINGLE, self::GROUP_ADMIN_WRITE])]
    #[NotBlank(groups: [self::GROUP_ADMIN_WRITE])]
    public Product $product;

    #[Groups([
        self::GROUP_ADMIN_READ,
        self::GROUP_FRONT_READ,
        self::GROUP_ADMIN_WRITE,
        Product::GROUP_ADMIN_READ_SINGLE,
        Product::GROUP_FRONT_READ_SINGLE,
        Product::GROUP_ADMIN_WRITE,
        CartItem::GROUP_ADMIN_READ,
        CartItem::GROUP_FRONT_READ,
        Product::GROUP_FRONT_READ,
        ProductAssociation::GROUP_ADMIN_READ,
        ProductAssociation::GROUP_FRONT_READ,
    ])]
    #[NotBlank(groups: [self::GROUP_ADMIN_WRITE])]
    public string $ref;

    #[Groups([
        self::GROUP_ADMIN_READ,
        self::GROUP_FRONT_READ,
        self::GROUP_ADMIN_WRITE,
        Product::GROUP_ADMIN_READ_SINGLE,
        Product::GROUP_FRONT_READ_SINGLE,
        Product::GROUP_ADMIN_WRITE,
        CartItem::GROUP_ADMIN_READ,
        CartItem::GROUP_FRONT_READ,
        Product::GROUP_FRONT_READ,
        ProductAssociation::GROUP_ADMIN_READ,
        ProductAssociation::GROUP_FRONT_READ,
    ])]
    #[NotNull(groups: [self::GROUP_ADMIN_WRITE])]
    #[ApiProperty(description: 'The stock of the combination. A number with decimals for a combination sold by measure.')]
    public float $quantity;

    #[Groups([
        self::GROUP_ADMIN_READ,
        self::GROUP_FRONT_READ,
        self::GROUP_ADMIN_WRITE,
        Product::GROUP_ADMIN_READ_SINGLE,
        Product::GROUP_FRONT_READ_SINGLE,
        Product::GROUP_ADMIN_WRITE,
        CartItem::GROUP_ADMIN_READ,
        CartItem::GROUP_FRONT_READ,
        Product::GROUP_FRONT_READ,
        ProductAssociation::GROUP_ADMIN_READ,
        ProductAssociation::GROUP_FRONT_READ,
    ])]
    public ?bool $visible = null;

    #[Groups([self::GROUP_ADMIN_READ, self::GROUP_ADMIN_WRITE, self::GROUP_FRONT_READ])]
    public ?int $position = null;

    #[Groups([
        self::GROUP_ADMIN_READ,
        self::GROUP_FRONT_READ,
        self::GROUP_ADMIN_WRITE,
        Product::GROUP_ADMIN_READ_SINGLE,
        Product::GROUP_FRONT_READ_SINGLE,
        Product::GROUP_ADMIN_WRITE,
        CartItem::GROUP_ADMIN_READ,
        CartItem::GROUP_FRONT_READ,
        Product::GROUP_FRONT_READ,
        ProductAssociation::GROUP_ADMIN_READ,
        ProductAssociation::GROUP_FRONT_READ,
    ])]
    public ?bool $promo = null;

    /**
     * Whether the catalog price is to be shown struck through next to the promo
     * price. Answered by the catalog price rule or the reserved operation pricing
     * the sale element on this read; null when the catalog's own promo price stands.
     */
    #[Groups([
        self::GROUP_FRONT_READ,
        CartItem::GROUP_FRONT_READ,
        Product::GROUP_FRONT_READ,
        ProductAssociation::GROUP_FRONT_READ,
    ])]
    public ?bool $displayInitialPrice = null;

    /**
     * Who is shown the prices of the product of this sale element: visible, logged_in (identified
     * customers only) or on_request (nobody; the theme offers a price request). The mode of the
     * product, else the one of the shop. Set on a front read; the prices are null when the caller
     * is not shown them.
     */
    #[Groups([
        self::GROUP_FRONT_READ,
        CartItem::GROUP_FRONT_READ,
        Product::GROUP_FRONT_READ,
        ProductAssociation::GROUP_FRONT_READ,
    ])]
    #[ApiProperty(description: 'visible, logged_in or on_request: who is shown the prices of the product. Front reads only.')]
    public ?string $priceDisplayMode = null;

    /**
     * Whether the caller may put this sale element in a cart: the mode lets them see the price,
     * and no exclusive price list leaves the sale element unpriced. A cart refuses the addition
     * of a sale element for which this is false.
     */
    #[Groups([
        self::GROUP_FRONT_READ,
        CartItem::GROUP_FRONT_READ,
        Product::GROUP_FRONT_READ,
        ProductAssociation::GROUP_FRONT_READ,
    ])]
    #[ApiProperty(description: 'Whether the caller may add the sale element to a cart. Front reads only.')]
    public ?bool $purchasable = null;

    /**
     * The tiers of the price list that prices this sale element for the caller, the smallest
     * minimum quantity first: `price` and `promoPrice` are untaxed, `taxedPrice` and
     * `taxedPromoPrice` carry the taxes, as the prices of the sale element do. A price list line
     * is final, so the promotional price is the price. Empty when no price list applies, and
     * when the caller is not shown the prices.
     *
     * @var list<array{minQuantity: int, price: float, promoPrice: float, taxedPrice: float|null, taxedPromoPrice: float|null}>
     */
    #[Groups([
        self::GROUP_FRONT_READ,
        CartItem::GROUP_FRONT_READ,
        Product::GROUP_FRONT_READ,
        ProductAssociation::GROUP_FRONT_READ,
    ])]
    #[ApiProperty(description: 'The quantity tiers of the price list that prices the sale element for the caller, [{minQuantity, price, promoPrice, taxedPrice, taxedPromoPrice}]. Front reads only.')]
    public array $priceTiers = [];

    #[Groups([
        self::GROUP_ADMIN_READ,
        self::GROUP_FRONT_READ,
        self::GROUP_ADMIN_WRITE,
        Product::GROUP_ADMIN_READ_SINGLE,
        Product::GROUP_FRONT_READ_SINGLE,
        Product::GROUP_ADMIN_WRITE,
        CartItem::GROUP_ADMIN_READ,
        CartItem::GROUP_FRONT_READ,
        Product::GROUP_FRONT_READ,
        ProductAssociation::GROUP_ADMIN_READ,
        ProductAssociation::GROUP_FRONT_READ,
    ])]
    public ?bool $newness = null;

    #[Groups([
        self::GROUP_ADMIN_READ,
        self::GROUP_FRONT_READ,
        self::GROUP_ADMIN_WRITE,
        Product::GROUP_ADMIN_READ_SINGLE,
        Product::GROUP_FRONT_READ_SINGLE,
        Product::GROUP_ADMIN_WRITE,
        CartItem::GROUP_ADMIN_READ,
        CartItem::GROUP_FRONT_READ,
        Product::GROUP_FRONT_READ,
        ProductAssociation::GROUP_ADMIN_READ,
        ProductAssociation::GROUP_FRONT_READ,
    ])]
    public ?float $weight = null;

    #[Groups([
        self::GROUP_ADMIN_READ,
        self::GROUP_FRONT_READ,
        self::GROUP_ADMIN_WRITE,
        Product::GROUP_ADMIN_WRITE,
        Product::GROUP_ADMIN_READ_SINGLE,
        Product::GROUP_FRONT_READ_SINGLE,
        Product::GROUP_FRONT_READ,
        ProductAssociation::GROUP_ADMIN_READ,
        ProductAssociation::GROUP_FRONT_READ,
    ])]
    public ?bool $isDefault = null;

    #[Groups([
        self::GROUP_ADMIN_READ,
        self::GROUP_FRONT_READ,
        self::GROUP_ADMIN_WRITE,
        Product::GROUP_ADMIN_WRITE,
        Product::GROUP_ADMIN_READ_SINGLE,
        Product::GROUP_FRONT_READ_SINGLE,
    ])]
    #[ApiProperty(description: 'The GTIN of the combination: EAN-8, UPC-A, EAN-13 (ISBN-13 included) or GTIN-14. Spaces and hyphens are dropped, the check digit is verified. Kept under this name for the clients that already write it.')]
    #[GtinConstraint(groups: [self::GROUP_ADMIN_WRITE, Product::GROUP_ADMIN_WRITE])]
    public ?string $eanCode = null;

    #[Groups([
        self::GROUP_ADMIN_READ,
        self::GROUP_FRONT_READ,
        self::GROUP_ADMIN_WRITE,
        Product::GROUP_ADMIN_WRITE,
        Product::GROUP_ADMIN_READ_SINGLE,
        Product::GROUP_FRONT_READ_SINGLE,
    ])]
    #[ApiProperty(description: 'The manufacturer part number, as the merchant feeds ask for it beside the GTIN.')]
    #[Length(max: InvalidMpnException::MAXIMUM_LENGTH, groups: [self::GROUP_ADMIN_WRITE, Product::GROUP_ADMIN_WRITE])]
    public ?string $mpn = null;

    #[Groups([
        self::GROUP_FRONT_READ,
        Product::GROUP_FRONT_READ_SINGLE,
        Product::GROUP_FRONT_READ,
        CartItem::GROUP_FRONT_READ,
        ProductAssociation::GROUP_FRONT_READ,
    ])]
    #[ApiProperty(description: 'Units the visitor may still buy: the stock plus what the sale mode allows below zero, less what other carts reserve. Null: no limit.')]
    public ?float $availableQuantity = null;

    #[Groups([
        self::GROUP_FRONT_READ,
        Product::GROUP_FRONT_READ_SINGLE,
        Product::GROUP_FRONT_READ,
        ProductAssociation::GROUP_FRONT_READ,
    ])]
    #[ApiProperty(description: 'Whether the next unit the visitor buys is sold below zero stock (a preorder): nothing physical is left once other carts have taken theirs, and the sale mode still sells.')]
    public ?bool $isPreorder = null;

    #[Groups([
        self::GROUP_ADMIN_READ,
        self::GROUP_FRONT_READ,
        self::GROUP_ADMIN_WRITE,
        Product::GROUP_ADMIN_WRITE,
        Product::GROUP_ADMIN_READ_SINGLE,
        Product::GROUP_FRONT_READ_SINGLE,
        Product::GROUP_FRONT_READ,
    ])]
    #[ApiProperty(description: 'What happens when the combination is asked above its stock: 0 refuse the sale (default), 1 sell without limit, 2 sell up to preorderLimit units below zero.')]
    #[Choice(choices: [0, 1, 2], groups: [self::GROUP_ADMIN_WRITE, Product::GROUP_ADMIN_WRITE])]
    #[NotNull(groups: [self::GROUP_ADMIN_WRITE, Product::GROUP_ADMIN_WRITE])]
    public ?int $outOfStockPolicy = OutOfStockPolicy::Refuse->value;

    #[Groups([
        self::GROUP_ADMIN_READ,
        self::GROUP_FRONT_READ,
        self::GROUP_ADMIN_WRITE,
        Product::GROUP_ADMIN_WRITE,
        Product::GROUP_ADMIN_READ_SINGLE,
        Product::GROUP_FRONT_READ_SINGLE,
    ])]
    #[ApiProperty(description: 'Units that can be sold below zero stock when outOfStockPolicy is 2.')]
    #[PositiveOrZero(groups: [self::GROUP_ADMIN_WRITE, Product::GROUP_ADMIN_WRITE])]
    public ?float $preorderLimit = null;

    #[Groups([
        self::GROUP_ADMIN_READ,
        self::GROUP_FRONT_READ,
        self::GROUP_ADMIN_WRITE,
        Product::GROUP_ADMIN_WRITE,
        Product::GROUP_ADMIN_READ_SINGLE,
        Product::GROUP_FRONT_READ_SINGLE,
        Product::GROUP_FRONT_READ,
    ])]
    #[ApiProperty(description: 'Date the stock is expected again, shown on preorders.')]
    public ?\DateTime $restockDate = null;

    #[Groups([
        self::GROUP_ADMIN_READ,
        self::GROUP_ADMIN_WRITE,
        Product::GROUP_ADMIN_WRITE,
        Product::GROUP_ADMIN_READ_SINGLE,
    ])]
    #[ApiProperty(description: 'Stock level at or under which the shop owner is alerted. Null: the shop-wide threshold applies. Never exposed to the front.')]
    #[PositiveOrZero(groups: [self::GROUP_ADMIN_WRITE, Product::GROUP_ADMIN_WRITE])]
    public ?float $lowStockThreshold = null;

    #[Relation(targetResource: Brand::class, relationAlias: 'ManufacturerBrand')]
    #[Groups([
        self::GROUP_ADMIN_READ,
        self::GROUP_FRONT_READ_SINGLE,
        self::GROUP_ADMIN_WRITE,
        Product::GROUP_ADMIN_WRITE,
        Product::GROUP_ADMIN_READ_SINGLE,
        Product::GROUP_FRONT_READ_SINGLE,
    ])]
    #[ApiProperty(description: 'The brand that makes the combination, when it is not the brand of the product. Null means the brand of the product.')]
    public ?Brand $manufacturerBrand = null;

    #[Groups([
        self::GROUP_ADMIN_READ,
        self::GROUP_FRONT_READ,
        self::GROUP_ADMIN_WRITE,
        Product::GROUP_ADMIN_READ_SINGLE,
        Product::GROUP_FRONT_READ_SINGLE,
        Product::GROUP_ADMIN_WRITE,
        CartItem::GROUP_ADMIN_READ,
        CartItem::GROUP_FRONT_READ,
        Product::GROUP_FRONT_READ,
        ProductAssociation::GROUP_ADMIN_READ,
        ProductAssociation::GROUP_FRONT_READ,
    ])]
    #[ApiProperty(description: 'The smallest quantity a cart line of the combination may hold. Written: null takes the one of the product, then 1. Read by the shop: the one that applies to the caller.')]
    #[Positive(groups: [self::GROUP_ADMIN_WRITE, Product::GROUP_ADMIN_WRITE])]
    public ?float $minQuantity = null;

    #[Groups([
        self::GROUP_ADMIN_READ,
        self::GROUP_FRONT_READ,
        self::GROUP_ADMIN_WRITE,
        Product::GROUP_ADMIN_READ_SINGLE,
        Product::GROUP_FRONT_READ_SINGLE,
        Product::GROUP_ADMIN_WRITE,
        CartItem::GROUP_ADMIN_READ,
        CartItem::GROUP_FRONT_READ,
        Product::GROUP_FRONT_READ,
        ProductAssociation::GROUP_ADMIN_READ,
        ProductAssociation::GROUP_FRONT_READ,
    ])]
    #[ApiProperty(description: 'Every quantity of a cart line is a multiple of this step: 6 sells by six, 0.25 by quarters. Written: null takes the one of the product, then 1. Read by the shop: the one that applies to the caller.')]
    #[Positive(groups: [self::GROUP_ADMIN_WRITE, Product::GROUP_ADMIN_WRITE])]
    public ?float $quantityStep = null;

    #[Groups([
        self::GROUP_ADMIN_READ,
        self::GROUP_FRONT_READ,
        self::GROUP_ADMIN_WRITE,
        Product::GROUP_ADMIN_READ_SINGLE,
        Product::GROUP_FRONT_READ_SINGLE,
        Product::GROUP_ADMIN_WRITE,
        CartItem::GROUP_ADMIN_READ,
        CartItem::GROUP_FRONT_READ,
        Product::GROUP_FRONT_READ,
        ProductAssociation::GROUP_ADMIN_READ,
        ProductAssociation::GROUP_FRONT_READ,
    ])]
    #[ApiProperty(description: 'How many decimals a quantity may carry, from 0 to 3: 0 sells by the piece, more sells by measure. 0 by default.')]
    #[Range(min: 0, max: QuantityScale::MAXIMUM_DECIMALS, groups: [self::GROUP_ADMIN_WRITE, Product::GROUP_ADMIN_WRITE])]
    public int $quantityDecimals = 0;

    #[Groups([
        self::GROUP_ADMIN_READ,
        self::GROUP_FRONT_READ,
        self::GROUP_ADMIN_WRITE,
        Product::GROUP_ADMIN_READ_SINGLE,
        Product::GROUP_FRONT_READ_SINGLE,
        Product::GROUP_ADMIN_WRITE,
        CartItem::GROUP_ADMIN_READ,
        CartItem::GROUP_FRONT_READ,
        Product::GROUP_FRONT_READ,
        ProductAssociation::GROUP_ADMIN_READ,
        ProductAssociation::GROUP_FRONT_READ,
    ])]
    #[ApiProperty(description: 'What one unit sold contains, in unitCode: 0.75 for a 75 cl bottle sold in litres. With referenceUnitQuantity and unitCode it gives the reference price. Null when no reference price is shown.')]
    #[Positive(groups: [self::GROUP_ADMIN_WRITE, Product::GROUP_ADMIN_WRITE])]
    public ?float $unitQuantity = null;

    #[Groups([
        self::GROUP_ADMIN_READ,
        self::GROUP_FRONT_READ,
        self::GROUP_ADMIN_WRITE,
        Product::GROUP_ADMIN_READ_SINGLE,
        Product::GROUP_FRONT_READ_SINGLE,
        Product::GROUP_ADMIN_WRITE,
        CartItem::GROUP_ADMIN_READ,
        CartItem::GROUP_FRONT_READ,
        Product::GROUP_FRONT_READ,
        ProductAssociation::GROUP_ADMIN_READ,
        ProductAssociation::GROUP_FRONT_READ,
    ])]
    #[ApiProperty(description: 'The quantity of unitCode the reference price is given for: 1 for a price per litre.')]
    #[Positive(groups: [self::GROUP_ADMIN_WRITE, Product::GROUP_ADMIN_WRITE])]
    public ?float $referenceUnitQuantity = null;

    #[Groups([
        self::GROUP_ADMIN_READ,
        self::GROUP_FRONT_READ,
        self::GROUP_ADMIN_WRITE,
        Product::GROUP_ADMIN_READ_SINGLE,
        Product::GROUP_FRONT_READ_SINGLE,
        Product::GROUP_ADMIN_WRITE,
        CartItem::GROUP_ADMIN_READ,
        CartItem::GROUP_FRONT_READ,
        Product::GROUP_FRONT_READ,
        ProductAssociation::GROUP_ADMIN_READ,
        ProductAssociation::GROUP_FRONT_READ,
    ])]
    #[ApiProperty(description: 'The unit of measure of the combination: pc, kg, g, l, ml, m, cm, m2 or m3. Null when it has none.')]
    #[Choice(callback: [UnitCode::class, 'values'], groups: [self::GROUP_ADMIN_WRITE, Product::GROUP_ADMIN_WRITE])]
    public ?string $unitCode = null;

    #[Groups([
        self::GROUP_ADMIN_READ,
        self::GROUP_FRONT_READ,
        self::GROUP_ADMIN_WRITE,
        Product::GROUP_ADMIN_READ_SINGLE,
        Product::GROUP_FRONT_READ_SINGLE,
        Product::GROUP_ADMIN_WRITE,
        CartItem::GROUP_ADMIN_READ,
        CartItem::GROUP_FRONT_READ,
        Product::GROUP_FRONT_READ,
        ProductAssociation::GROUP_ADMIN_READ,
        ProductAssociation::GROUP_FRONT_READ,
    ])]
    #[ApiProperty(description: 'The largest quantity a cart line of the combination may hold. Written: null takes the one of the product, then no limit. Read by the shop: the one that applies to the caller.')]
    #[Positive(groups: [self::GROUP_ADMIN_WRITE, Product::GROUP_ADMIN_WRITE])]
    public ?float $maxQuantity = null;

    #[Groups([
        self::GROUP_ADMIN_READ,
        self::GROUP_FRONT_READ,
        self::GROUP_ADMIN_WRITE,
        Product::GROUP_ADMIN_READ_SINGLE,
        Product::GROUP_FRONT_READ_SINGLE,
        Product::GROUP_ADMIN_WRITE,
        CartItem::GROUP_ADMIN_READ,
        CartItem::GROUP_FRONT_READ,
        Product::GROUP_FRONT_READ,
        ProductAssociation::GROUP_ADMIN_READ,
        ProductAssociation::GROUP_FRONT_READ,
    ])]
    #[ApiProperty(description: 'How many units sold one package holds: 12 for a carton of twelve. Written: null takes the one of the product. Read by the shop: the one that applies to the caller.')]
    #[Positive(groups: [self::GROUP_ADMIN_WRITE, Product::GROUP_ADMIN_WRITE])]
    public ?float $packagingQuantity = null;

    #[Groups([
        self::GROUP_ADMIN_READ,
        self::GROUP_FRONT_READ,
        self::GROUP_ADMIN_WRITE,
        Product::GROUP_ADMIN_READ_SINGLE,
        Product::GROUP_FRONT_READ_SINGLE,
        Product::GROUP_ADMIN_WRITE,
        CartItem::GROUP_ADMIN_READ,
        CartItem::GROUP_FRONT_READ,
        Product::GROUP_FRONT_READ,
        ProductAssociation::GROUP_ADMIN_READ,
        ProductAssociation::GROUP_FRONT_READ,
    ])]
    #[ApiProperty(description: 'The kind of package: box, carton, pack, case, bag, crate or pallet. Written: null takes the one of the product. Read by the shop: the one that applies to the caller.')]
    #[Choice(callback: [PackagingCode::class, 'values'], groups: [self::GROUP_ADMIN_WRITE, Product::GROUP_ADMIN_WRITE])]
    public ?string $packagingCode = null;

    /**
     * The other combinations of the shop carrying the same GTIN, for the back office to
     * warn about: a duplicate is allowed, as two combinations may be the same physical
     * item, so it is reported rather than refused. Admin reads only.
     *
     * @var list<int>
     */
    #[Groups([self::GROUP_ADMIN_READ])]
    #[ApiProperty(readable: true, writable: false, description: 'Ids of the other combinations carrying the same GTIN. A duplicate is saved and reported, never refused.')]
    public array $gtinSharedWith = [];

    #[Relation(targetResource: ProductPrice::class)]
    #[Groups([
        self::GROUP_ADMIN_READ,
        self::GROUP_FRONT_READ,
        self::GROUP_ADMIN_WRITE,
        Product::GROUP_ADMIN_WRITE,
        Product::GROUP_ADMIN_READ_SINGLE,
        Product::GROUP_FRONT_READ_SINGLE,
        Product::GROUP_FRONT_READ,
        ProductAssociation::GROUP_ADMIN_READ,
        ProductAssociation::GROUP_FRONT_READ,
    ])]
    public array $productPrices = [];

    #[Relation(targetResource: AttributeCombination::class)]
    #[Groups([
        self::GROUP_ADMIN_READ_SINGLE,
        self::GROUP_FRONT_READ_SINGLE,
        self::GROUP_ADMIN_WRITE,
        Product::GROUP_ADMIN_READ_SINGLE,
        Product::GROUP_FRONT_READ_SINGLE,
        Product::GROUP_ADMIN_WRITE,
    ])]
    public array $attributeCombinations = [];

    #[Groups([self::GROUP_ADMIN_READ, self::GROUP_FRONT_READ])]
    public ?\DateTime $createdAt = null;

    #[Groups([self::GROUP_ADMIN_READ, self::GROUP_FRONT_READ])]
    public ?\DateTime $updatedAt = null;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function setId(?int $id): self
    {
        $this->id = $id;

        return $this;
    }

    public function getProduct(): ?Product
    {
        return $this->product;
    }

    public function setProduct(?Product $product): self
    {
        $this->product = $product;

        return $this;
    }

    public function getRef(): string
    {
        return $this->ref;
    }

    public function setRef(string $ref): self
    {
        $this->ref = $ref;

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

    public function getPromo(): ?bool
    {
        return $this->promo;
    }

    public function setPromo(?bool $promo): self
    {
        $this->promo = $promo;

        return $this;
    }

    public function getDisplayInitialPrice(): ?bool
    {
        return $this->displayInitialPrice;
    }

    public function setDisplayInitialPrice(?bool $displayInitialPrice): self
    {
        $this->displayInitialPrice = $displayInitialPrice;

        return $this;
    }

    public function getPriceDisplayMode(): ?string
    {
        return $this->priceDisplayMode;
    }

    public function setPriceDisplayMode(?string $priceDisplayMode): self
    {
        $this->priceDisplayMode = $priceDisplayMode;

        return $this;
    }

    public function getPurchasable(): ?bool
    {
        return $this->purchasable;
    }

    public function setPurchasable(?bool $purchasable): self
    {
        $this->purchasable = $purchasable;

        return $this;
    }

    /**
     * @return list<array{minQuantity: int, price: float, promoPrice: float, taxedPrice: float|null, taxedPromoPrice: float|null}>
     */
    public function getPriceTiers(): array
    {
        return $this->priceTiers;
    }

    /**
     * @param list<array{minQuantity: int, price: float, promoPrice: float, taxedPrice: float|null, taxedPromoPrice: float|null}> $priceTiers
     */
    public function setPriceTiers(array $priceTiers): self
    {
        $this->priceTiers = $priceTiers;

        return $this;
    }

    public function isVisible(): ?bool
    {
        return $this->visible;
    }

    public function setVisible(?bool $visible): self
    {
        $this->visible = $visible;

        return $this;
    }

    public function getPosition(): ?int
    {
        return $this->position;
    }

    public function setPosition(?int $position): self
    {
        $this->position = $position;

        return $this;
    }

    public function getNewness(): ?bool
    {
        return $this->newness;
    }

    public function setNewness(?bool $newness): self
    {
        $this->newness = $newness;

        return $this;
    }

    public function getWeight(): ?float
    {
        return $this->weight;
    }

    public function setWeight(?float $weight): self
    {
        $this->weight = $weight;

        return $this;
    }

    public function getIsDefault(): ?bool
    {
        return $this->isDefault;
    }

    public function setIsDefault(?bool $isDefault): self
    {
        $this->isDefault = $isDefault;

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

    public function getMpn(): ?string
    {
        return $this->mpn;
    }

    public function setMpn(?string $mpn): self
    {
        $this->mpn = $mpn;

        return $this;
    }

    public function getOutOfStockPolicy(): ?int
    {
        return $this->outOfStockPolicy;
    }

    public function setOutOfStockPolicy(?int $outOfStockPolicy): self
    {
        $this->outOfStockPolicy = $outOfStockPolicy;

        return $this;
    }

    public function getPreorderLimit(): ?float
    {
        return $this->preorderLimit;
    }

    public function setPreorderLimit(?float $preorderLimit): self
    {
        $this->preorderLimit = $preorderLimit;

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

    public function getLowStockThreshold(): ?float
    {
        return $this->lowStockThreshold;
    }

    public function setLowStockThreshold(?float $lowStockThreshold): self
    {
        $this->lowStockThreshold = $lowStockThreshold;

        return $this;
    }

    public function getManufacturerBrand(): ?Brand
    {
        return $this->manufacturerBrand;
    }

    public function setManufacturerBrand(?Brand $manufacturerBrand): self
    {
        $this->manufacturerBrand = $manufacturerBrand;

        return $this;
    }

    public function getMinQuantity(): ?float
    {
        return $this->minQuantity;
    }

    public function setMinQuantity(float|string|null $minQuantity): self
    {
        $this->minQuantity = null === $minQuantity ? null : (float) $minQuantity;

        return $this;
    }

    public function getQuantityStep(): ?float
    {
        return $this->quantityStep;
    }

    public function setQuantityStep(float|string|null $quantityStep): self
    {
        $this->quantityStep = null === $quantityStep ? null : (float) $quantityStep;

        return $this;
    }

    public function getMaxQuantity(): ?float
    {
        return $this->maxQuantity;
    }

    public function setMaxQuantity(float|string|null $maxQuantity): self
    {
        $this->maxQuantity = null === $maxQuantity ? null : (float) $maxQuantity;

        return $this;
    }

    public function getPackagingQuantity(): ?float
    {
        return $this->packagingQuantity;
    }

    public function setPackagingQuantity(float|string|null $packagingQuantity): self
    {
        $this->packagingQuantity = null === $packagingQuantity ? null : (float) $packagingQuantity;

        return $this;
    }

    public function getPackagingCode(): ?string
    {
        return $this->packagingCode;
    }

    public function setPackagingCode(?string $packagingCode): self
    {
        $this->packagingCode = $packagingCode;

        return $this;
    }

    public function applyQuantityRule(QuantityRule $rule): self
    {
        $this->minQuantity = $rule->minQuantity;
        $this->quantityStep = $rule->step;
        $this->maxQuantity = $rule->maxQuantity;
        $this->packagingQuantity = $rule->packagingQuantity;
        $this->packagingCode = $rule->packagingCode?->value;

        return $this;
    }

    public function getQuantityDecimals(): int
    {
        return $this->quantityDecimals;
    }

    public function setQuantityDecimals(int $quantityDecimals): self
    {
        $this->quantityDecimals = $quantityDecimals;

        return $this;
    }

    public function getUnitQuantity(): ?float
    {
        return $this->unitQuantity;
    }

    public function setUnitQuantity(?float $unitQuantity): self
    {
        $this->unitQuantity = $unitQuantity;

        return $this;
    }

    public function getReferenceUnitQuantity(): ?float
    {
        return $this->referenceUnitQuantity;
    }

    public function setReferenceUnitQuantity(?float $referenceUnitQuantity): self
    {
        $this->referenceUnitQuantity = $referenceUnitQuantity;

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

    /**
     * A step or a minimum is a quantity: it cannot carry more decimals than the quantities
     * of the combination, or no quantity would ever be a multiple of it. The stock neither:
     * 12.5 of a combination sold by the piece is a unit it does not sell in. The stock is
     * held to no minimum nor step, and may be zero or below.
     *
     * Each value of the rules is judged by a QuantityRule carrying it alone, on its own
     * property: what the rule refuses here (a minimum below the millionth a quantity is
     * counted in) never reaches a cart that could not read it. Zero and below are left to
     * #[Positive].
     */
    #[Callback(groups: [self::GROUP_ADMIN_WRITE, Product::GROUP_ADMIN_WRITE])]
    public function validateQuantityRules(ExecutionContextInterface $context): void
    {
        if ($this->quantityDecimals < 0 || $this->quantityDecimals > QuantityScale::MAXIMUM_DECIMALS) {
            return;
        }

        $rules = [
            'minQuantity' => [$this->minQuantity, fn (): QuantityRule => new QuantityRule(minQuantity: $this->minQuantity, decimals: $this->quantityDecimals)],
            'quantityStep' => [$this->quantityStep, fn (): QuantityRule => new QuantityRule(step: $this->quantityStep, decimals: $this->quantityDecimals)],
            'unitQuantity' => [$this->unitQuantity, fn (): QuantityRule => new QuantityRule(unitQuantity: $this->unitQuantity)],
            'referenceUnitQuantity' => [$this->referenceUnitQuantity, fn (): QuantityRule => new QuantityRule(referenceUnitQuantity: $this->referenceUnitQuantity)],
            'packagingQuantity' => [$this->packagingQuantity, fn (): QuantityRule => new QuantityRule(decimals: $this->quantityDecimals, packagingQuantity: $this->packagingQuantity)],
            'maxQuantity' => [$this->maxQuantity, fn (): QuantityRule => $this->effectiveQuantityRule()],
        ];

        foreach ($rules as $property => [$value, $rule]) {
            if (null === $value || $value <= 0) {
                continue;
            }

            try {
                $rule();
            } catch (InvalidQuantityRuleException $invalid) {
                $context->buildViolation($invalid->getMessage())
                    ->atPath($property)
                    ->addViolation();
            }
        }

        if (isset($this->quantity) && !QuantityScale::fits($this->quantity, $this->quantityDecimals) && !$this->keepsTheStoredStock()) {
            $context->buildViolation('The stock cannot carry more decimals than quantityDecimals ({{ decimals }}).')
                ->setParameter('{{ decimals }}', (string) $this->quantityDecimals)
                ->atPath('quantity')
                ->addViolation();
        }
    }

    /**
     * @throws InvalidQuantityRuleException
     */
    private function effectiveQuantityRule(): QuantityRule
    {
        $productId = isset($this->product) ? $this->product->getId() : null;
        $product = null === $productId ? null : ProductModelQuery::create()->findPk($productId);
        $constraints = (new QuantityConstraints($this->minQuantity, $this->quantityStep, $this->maxQuantity, $this->packagingQuantity, PackagingCode::tryFrom((string) $this->packagingCode)))
            ->over(null === $product ? new QuantityConstraints() : QuantityConstraints::fromProduct($product));

        return new QuantityRule(
            minQuantity: $constraints->minQuantity ?? 1.0,
            step: $constraints->step ?? 1.0,
            decimals: $this->quantityDecimals,
            maxQuantity: $constraints->maxQuantity,
            packagingQuantity: $constraints->packagingQuantity,
        );
    }

    /**
     * A stock left as it is stored is not judged on the decimals the write gives: a
     * combination holding 37.75 can be sold by the piece from then on.
     */
    private function keepsTheStoredStock(): bool
    {
        if (null === $this->id) {
            return false;
        }

        $stored = ProductSaleElementsQuery::create()->findPk($this->id);

        return null !== $stored && QuantityScale::isTheSameQuantity($this->quantity, $stored->getQuantity() ?? 0.0);
    }

    /**
     * @return list<int>
     */
    public function getGtinSharedWith(): array
    {
        return $this->gtinSharedWith;
    }

    /**
     * @param list<int> $gtinSharedWith
     */
    public function setGtinSharedWith(array $gtinSharedWith): self
    {
        $this->gtinSharedWith = $gtinSharedWith;

        return $this;
    }

    public function getAttributeCombinations(): array
    {
        return $this->attributeCombinations;
    }

    public function setAttributeCombinations(array $attributeCombinations): self
    {
        $this->attributeCombinations = $attributeCombinations;

        return $this;
    }

    public function getProductPrices(): array
    {
        return $this->productPrices;
    }

    public function setProductPrices(array $productPrices): self
    {
        $this->productPrices = $productPrices;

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

    public static function getPropelRelatedTableMap(): ?TableMap
    {
        return new ProductSaleElementsTableMap();
    }
}
