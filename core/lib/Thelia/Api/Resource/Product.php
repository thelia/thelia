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
use ApiPlatform\OpenApi\Model\Parameter;
use Propel\Runtime\Map\TableMap;
use Symfony\Component\Serializer\Annotation\Groups;
use Symfony\Component\Validator\Constraints\Callback;
use Symfony\Component\Validator\Constraints\Choice;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\PositiveOrZero;
use Symfony\Component\Validator\Context\ExecutionContextInterface;
use Thelia\Api\Bridge\Propel\Attribute\Column;
use Thelia\Api\Bridge\Propel\Attribute\Relation;
use Thelia\Api\Bridge\Propel\Filter\BooleanFilter;
use Thelia\Api\Bridge\Propel\Filter\CustomFilters\ProductFilter\DepthProductFilter;
use Thelia\Api\Bridge\Propel\Filter\CustomFilters\ProductFilter\ProductPriceOrderFilter;
use Thelia\Api\Bridge\Propel\Filter\CustomFilters\ProductFilter\ProductTitleOrderFilter;
use Thelia\Api\Bridge\Propel\Filter\CustomFilters\TheliaFilter;
use Thelia\Api\Bridge\Propel\Filter\DateFilter;
use Thelia\Api\Bridge\Propel\Filter\NotInFilter;
use Thelia\Api\Bridge\Propel\Filter\OrderFilter;
use Thelia\Api\Bridge\Propel\Filter\PromotionFilter;
use Thelia\Api\Bridge\Propel\Filter\RangeFilter;
use Thelia\Api\Bridge\Propel\Filter\SearchFilter;
use Thelia\Api\Bridge\Propel\Validator\BundleSettingsConstraint;
use Thelia\Api\Bridge\Propel\Validator\I18nConstraint;
use Thelia\Api\EventListener\ProductSearchSubmittedListener;
use Thelia\Api\State\Processor\ProductStockProcessor;
use Thelia\Core\Translation\Translator;
use Thelia\Model\Map\ProductTableMap;
use Thelia\Model\ProductQuery;
use Thelia\Model\Tools\UrlRewritingTrait;

#[ApiResource(
    operations: [
        new Post(
            uriTemplate: '/admin/products',
        ),
        new GetCollection(
            uriTemplate: '/admin/products',
        ),
        new Get(
            uriTemplate: '/admin/products/{id}',
            normalizationContext: ['groups' => [self::GROUP_ADMIN_READ, self::GROUP_ADMIN_READ_SINGLE]],
        ),
        new Put(
            uriTemplate: '/admin/products/{id}',
            denormalizationContext: ['groups' => [self::GROUP_ADMIN_WRITE, self::GROUP_ADMIN_WRITE_UPDATE]],
            processor: ProductStockProcessor::class,
        ),
        new Patch(
            uriTemplate: '/admin/products/{id}',
            denormalizationContext: ['groups' => [self::GROUP_ADMIN_WRITE, self::GROUP_ADMIN_WRITE_UPDATE]],
            processor: ProductStockProcessor::class,
        ),
        new Delete(
            uriTemplate: '/admin/products/{id}',
        ),
    ],
    normalizationContext: ['groups' => [self::GROUP_ADMIN_READ]],
    denormalizationContext: ['groups' => [self::GROUP_ADMIN_WRITE]],
)]
#[ApiResource(
    operations: [
        new GetCollection(
            uriTemplate: '/front/products',
            openapi: new OpenApiOperation(
                parameters: [
                    new Parameter(
                        name: ProductSearchSubmittedListener::PARAMETER,
                        in: 'query',
                        description: 'Set by a storefront on the first page of a search the shopper submitted with the `title` filter, so the search log records it once. Suggestions shown while typing leave it out.',
                        required: false,
                        schema: ['type' => 'boolean'],
                    ),
                ],
            ),
        ),
        new Get(
            uriTemplate: '/front/products/{id}',
            normalizationContext: ['groups' => [self::GROUP_FRONT_READ, self::GROUP_FRONT_READ_SINGLE]],
        ),
    ],
    normalizationContext: ['groups' => [self::GROUP_FRONT_READ]],
)]
#[QueryParameter(key: 'id', filter: SearchFilter::class, property: 'id')]
#[QueryParameter(key: 'id[]', filter: SearchFilter::class, property: 'id')]
#[QueryParameter(key: 'ref', filter: SearchFilter::class, property: 'ref')]
#[QueryParameter(key: 'ref[]', filter: SearchFilter::class, property: 'ref')]
#[QueryParameter(key: 'productCategories.category.id', filter: SearchFilter::class, property: 'productCategories.category.id')]
#[QueryParameter(key: 'productCategories.category.id[]', filter: SearchFilter::class, property: 'productCategories.category.id')]
#[QueryParameter(key: 'title', filter: SearchFilter::class, property: 'title', filterContext: 'word_start')]
#[QueryParameter(key: 'locale', filter: SearchFilter::class, property: 'title', filterContext: 'word_start')]
#[QueryParameter(key: 'brand.id', filter: SearchFilter::class, property: 'brand.id')]
#[QueryParameter(key: 'brand.id[]', filter: SearchFilter::class, property: 'brand.id')]
#[QueryParameter(key: 'productAssociatedContents.content.id', filter: SearchFilter::class, property: 'productAssociatedContents.content.id')]
#[QueryParameter(key: 'productAssociatedContents.content.id[]', filter: SearchFilter::class, property: 'productAssociatedContents.content.id')]
#[QueryParameter(key: 'productSaleElements.productPrices.currency.id', filter: SearchFilter::class, property: 'productSaleElements.productPrices.currency.id')]
#[QueryParameter(key: 'productSaleElements.productPrices.currency.id[]', filter: SearchFilter::class, property: 'productSaleElements.productPrices.currency.id')]
#[QueryParameter(key: 'productSaleElements.eanCode', filter: SearchFilter::class, property: 'productSaleElements.eanCode', filterContext: 'exact')]
#[QueryParameter(key: 'productSaleElements.eanCode[]', filter: SearchFilter::class, property: 'productSaleElements.eanCode', filterContext: 'exact')]
#[QueryParameter(key: 'productSaleElements.mpn', filter: SearchFilter::class, property: 'productSaleElements.mpn', filterContext: 'exact')]
#[QueryParameter(key: 'productSaleElements.mpn[]', filter: SearchFilter::class, property: 'productSaleElements.mpn', filterContext: 'exact')]
#[QueryParameter(key: 'taxRule.id', filter: SearchFilter::class, property: 'taxRule.id')]
#[QueryParameter(key: 'taxRule.id[]', filter: SearchFilter::class, property: 'taxRule.id')]
#[QueryParameter(key: 'featureProducts.feature.id', filter: SearchFilter::class, property: 'featureProducts.feature.id')]
#[QueryParameter(key: 'featureProducts.feature.id[]', filter: SearchFilter::class, property: 'featureProducts.feature.id')]
#[QueryParameter(key: 'featureProducts.featureAv.id', filter: SearchFilter::class, property: 'featureProducts.featureAv.id')]
#[QueryParameter(key: 'featureProducts.featureAv.id[]', filter: SearchFilter::class, property: 'featureProducts.featureAv.id')]
#[QueryParameter(key: 'visible', filter: BooleanFilter::class, property: 'visible')]
#[QueryParameter(key: 'virtual', filter: BooleanFilter::class, property: 'virtual')]
#[QueryParameter(key: 'productCategories.defaultCategory', filter: BooleanFilter::class, property: 'productCategories.defaultCategory')]
#[QueryParameter(key: 'productSaleElements.isDefault', filter: BooleanFilter::class, property: 'productSaleElements.isDefault')]
#[QueryParameter(key: 'productSaleElements.newness', filter: BooleanFilter::class, property: 'productSaleElements.newness')]
#[QueryParameter(key: 'productSaleElements.promo', filter: PromotionFilter::class, property: 'productSaleElements.promo')]
#[QueryParameter(key: 'order[ref]', filter: OrderFilter::class, property: 'ref')]
#[QueryParameter(key: 'order[position]', filter: OrderFilter::class, property: 'position')]
#[QueryParameter(key: 'order[productCategories.position]', filter: OrderFilter::class, property: 'productCategories.position')]
#[QueryParameter(key: 'order[productCategories.createdAt]', filter: OrderFilter::class, property: 'productCategories.createdAt')]
#[QueryParameter(key: 'order[createdAt]', filter: OrderFilter::class, property: 'createdAt')]
#[QueryParameter(key: 'order[updatedAt]', filter: OrderFilter::class, property: 'updatedAt')]
#[QueryParameter(key: 'tfilters', filter: TheliaFilter::class, openApi: false, hydra: false)]
#[QueryParameter(key: 'not_in[id]', filter: NotInFilter::class, property: 'id')]
#[QueryParameter(key: 'not_in[ref]', filter: NotInFilter::class, property: 'ref')]
#[QueryParameter(key: 'not_in[productCategories.category.id]', filter: NotInFilter::class, property: 'productCategories.category.id')]
#[QueryParameter(key: 'not_in[taxRule.id]', filter: NotInFilter::class, property: 'taxRule.id')]
#[QueryParameter(key: 'untaxed_price_order', filter: ProductPriceOrderFilter::class)]
#[QueryParameter(key: 'order[title]', filter: ProductTitleOrderFilter::class)]
#[QueryParameter(key: 'depth', filter: DepthProductFilter::class)]
#[QueryParameter(key: 'productSaleElements.productPrices.price[gt]', filter: RangeFilter::class, property: 'productSaleElements.productPrices.price')]
#[QueryParameter(key: 'productSaleElements.productPrices.price[gte]', filter: RangeFilter::class, property: 'productSaleElements.productPrices.price')]
#[QueryParameter(key: 'productSaleElements.productPrices.price[lt]', filter: RangeFilter::class, property: 'productSaleElements.productPrices.price')]
#[QueryParameter(key: 'productSaleElements.productPrices.price[lte]', filter: RangeFilter::class, property: 'productSaleElements.productPrices.price')]
#[QueryParameter(key: 'productSaleElements.productPrices.promoPrice[gt]', filter: RangeFilter::class, property: 'productSaleElements.productPrices.promoPrice')]
#[QueryParameter(key: 'productSaleElements.productPrices.promoPrice[gte]', filter: RangeFilter::class, property: 'productSaleElements.productPrices.promoPrice')]
#[QueryParameter(key: 'productSaleElements.productPrices.promoPrice[lt]', filter: RangeFilter::class, property: 'productSaleElements.productPrices.promoPrice')]
#[QueryParameter(key: 'productSaleElements.productPrices.promoPrice[lte]', filter: RangeFilter::class, property: 'productSaleElements.productPrices.promoPrice')]
#[QueryParameter(key: 'productSaleElements.weight[gt]', filter: RangeFilter::class, property: 'productSaleElements.weight')]
#[QueryParameter(key: 'productSaleElements.weight[gte]', filter: RangeFilter::class, property: 'productSaleElements.weight')]
#[QueryParameter(key: 'productSaleElements.weight[lt]', filter: RangeFilter::class, property: 'productSaleElements.weight')]
#[QueryParameter(key: 'productSaleElements.weight[lte]', filter: RangeFilter::class, property: 'productSaleElements.weight')]
#[QueryParameter(key: 'productSaleElements.quantity[gt]', filter: RangeFilter::class, property: 'productSaleElements.quantity')]
#[QueryParameter(key: 'productSaleElements.quantity[gte]', filter: RangeFilter::class, property: 'productSaleElements.quantity')]
#[QueryParameter(key: 'productSaleElements.quantity[lt]', filter: RangeFilter::class, property: 'productSaleElements.quantity')]
#[QueryParameter(key: 'productSaleElements.quantity[lte]', filter: RangeFilter::class, property: 'productSaleElements.quantity')]
#[QueryParameter(key: 'createdAt[before]', filter: DateFilter::class, property: 'createdAt', filterContext: 'include_null_before_and_after')]
#[QueryParameter(key: 'createdAt[strictly_before]', filter: DateFilter::class, property: 'createdAt', filterContext: 'include_null_before_and_after')]
#[QueryParameter(key: 'createdAt[after]', filter: DateFilter::class, property: 'createdAt', filterContext: 'include_null_before_and_after')]
#[QueryParameter(key: 'createdAt[strictly_after]', filter: DateFilter::class, property: 'createdAt', filterContext: 'include_null_before_and_after')]
#[QueryParameter(key: 'updatedAt[before]', filter: DateFilter::class, property: 'updatedAt', filterContext: 'include_null_before_and_after')]
#[QueryParameter(key: 'updatedAt[strictly_before]', filter: DateFilter::class, property: 'updatedAt', filterContext: 'include_null_before_and_after')]
#[QueryParameter(key: 'updatedAt[after]', filter: DateFilter::class, property: 'updatedAt', filterContext: 'include_null_before_and_after')]
#[QueryParameter(key: 'updatedAt[strictly_after]', filter: DateFilter::class, property: 'updatedAt', filterContext: 'include_null_before_and_after')]
#[BundleSettingsConstraint(groups: [self::GROUP_ADMIN_WRITE])]
class Product extends AbstractTranslatableResource
{
    use UrlRewritingTrait;

    public const GROUP_ADMIN_READ = 'admin:product:read';
    public const GROUP_ADMIN_READ_SINGLE = 'admin:product:read:single';
    public const GROUP_ADMIN_WRITE = 'admin:product:write';
    public const GROUP_ADMIN_WRITE_UPDATE = 'admin:product:write:update';
    public const GROUP_FRONT_READ = 'front:product:read';
    public const GROUP_FRONT_READ_SINGLE = 'front:product:read:single';

    #[Groups(
        [
            self::GROUP_ADMIN_READ,
            self::GROUP_FRONT_READ,
            ProductCategory::GROUP_ADMIN_READ,
            OrderProduct::GROUP_ADMIN_READ,
            ProductAssociatedContent::GROUP_ADMIN_READ,
            FeatureProduct::GROUP_ADMIN_READ_SINGLE,
            ProductSaleElements::GROUP_ADMIN_READ,
            ProductSaleElements::GROUP_FRONT_READ,
            ProductSaleElements::GROUP_FRONT_READ_SINGLE,
            ProductSaleElements::GROUP_ADMIN_WRITE,
            ProductImage::GROUP_ADMIN_READ_SINGLE,
            ProductDocument::GROUP_ADMIN_READ_SINGLE,
            CartItem::GROUP_FRONT_READ_SINGLE,
            ProductAssociation::GROUP_ADMIN_READ,
            ProductAssociation::GROUP_FRONT_READ,
        ],
    )]
    public ?int $id = null;

    #[Relation(targetResource: TaxRule::class)]
    #[Groups([self::GROUP_ADMIN_READ_SINGLE, self::GROUP_FRONT_READ_SINGLE, self::GROUP_ADMIN_WRITE])]
    #[NotBlank(groups: [self::GROUP_ADMIN_WRITE])]
    public TaxRule $taxRule;

    #[Groups([self::GROUP_ADMIN_READ, self::GROUP_ADMIN_WRITE, self::GROUP_FRONT_READ, ProductAssociation::GROUP_ADMIN_READ, ProductAssociation::GROUP_FRONT_READ])]
    #[NotBlank(groups: [self::GROUP_ADMIN_WRITE])]
    public string $ref;

    #[Groups([self::GROUP_ADMIN_READ, self::GROUP_ADMIN_WRITE, self::GROUP_FRONT_READ, ProductAssociation::GROUP_ADMIN_READ, ProductAssociation::GROUP_FRONT_READ])]
    public bool $visible;

    #[Groups([self::GROUP_ADMIN_READ, self::GROUP_ADMIN_WRITE, self::GROUP_FRONT_READ])]
    public ?int $position = null;

    #[Relation(targetResource: Template::class)]
    #[Groups([self::GROUP_ADMIN_READ_SINGLE, self::GROUP_ADMIN_WRITE])]
    public ?Template $template = null;

    #[Relation(targetResource: Brand::class)]
    #[Groups([self::GROUP_ADMIN_READ_SINGLE, self::GROUP_ADMIN_WRITE, self::GROUP_FRONT_READ_SINGLE])]
    public ?Brand $brand = null;

    #[Groups([self::GROUP_ADMIN_READ, self::GROUP_ADMIN_WRITE, self::GROUP_FRONT_READ])]
    public bool $virtual = false;

    /**
     * Shipping rules of the product, written by the back office and by a catalogue
     * import. No default of their own: a PUT that leaves them out keeps what is stored.
     */
    #[Groups([self::GROUP_ADMIN_READ_SINGLE, self::GROUP_ADMIN_WRITE])]
    #[ApiProperty(description: 'Fixed amount added to the carrier postage, untaxed, in the default currency')]
    #[PositiveOrZero]
    public ?float $shippingSurcharge = null;

    #[Groups([self::GROUP_ADMIN_READ_SINGLE, self::GROUP_ADMIN_WRITE])]
    #[ApiProperty(description: '0: the surcharge is charged once per cart line, 1: once per unit')]
    #[Choice(choices: [0, 1])]
    public ?int $shippingSurchargeMode = null;

    #[Groups([self::GROUP_ADMIN_READ_SINGLE, self::GROUP_ADMIN_WRITE])]
    #[ApiProperty(description: 'The product is left out of the postage the carrier quotes')]
    public ?bool $freeShipping = null;

    /**
     * A bundle is a product sold as a composition of the sale elements of other products
     * (see ProductBundleItem). Null leaves what is stored: a PUT that leaves these out
     * does not turn a bundle back into a product.
     */
    #[Groups([self::GROUP_ADMIN_READ, self::GROUP_ADMIN_WRITE, self::GROUP_FRONT_READ])]
    #[ApiProperty(description: 'The product is a bundle: a sellable product made of the sale elements of other products')]
    public ?bool $isBundle = null;

    #[Groups([self::GROUP_ADMIN_READ_SINGLE, self::GROUP_ADMIN_WRITE, self::GROUP_FRONT_READ_SINGLE])]
    #[ApiProperty(description: 'fixed: the price is the one of the bundle sale element, computed: the sum of the components less the discount')]
    #[Choice(choices: ['fixed', 'computed'])]
    public ?string $bundlePriceMode = null;

    #[Groups([self::GROUP_ADMIN_READ_SINGLE, self::GROUP_ADMIN_WRITE, self::GROUP_FRONT_READ_SINGLE])]
    #[ApiProperty(description: 'Discount of a computed bundle, in percent or in the default currency (see bundleDiscountType)')]
    #[PositiveOrZero]
    public ?float $bundleDiscount = null;

    #[Groups([self::GROUP_ADMIN_READ_SINGLE, self::GROUP_ADMIN_WRITE, self::GROUP_FRONT_READ_SINGLE])]
    #[ApiProperty(description: 'percent or amount')]
    #[Choice(choices: ['percent', 'amount'])]
    public ?string $bundleDiscountType = null;

    #[Groups([self::GROUP_ADMIN_READ_SINGLE, self::GROUP_FRONT_READ])]
    public ?\DateTime $createdAt = null;

    #[Groups([self::GROUP_ADMIN_READ_SINGLE, self::GROUP_FRONT_READ])]
    public ?\DateTime $updatedAt = null;

    #[Relation(targetResource: ProductCategory::class)]
    #[Groups([
        self::GROUP_ADMIN_READ_SINGLE,
        self::GROUP_ADMIN_WRITE,
        self::GROUP_FRONT_READ_SINGLE,
        self::GROUP_FRONT_READ,
    ])]
    public array $productCategories = [];

    #[Column(propelFieldName: 'productSaleElementss')]
    #[Relation(targetResource: ProductSaleElements::class)]
    #[Groups([
        self::GROUP_ADMIN_READ_SINGLE,
        self::GROUP_ADMIN_WRITE,
        self::GROUP_FRONT_READ_SINGLE,
        self::GROUP_ADMIN_WRITE_UPDATE,
        self::GROUP_FRONT_READ,
        ProductAssociation::GROUP_ADMIN_READ,
        ProductAssociation::GROUP_FRONT_READ,
    ])]
    public array $productSaleElements = [];

    #[Relation(targetResource: FeatureProduct::class)]
    #[Groups([self::GROUP_ADMIN_READ_SINGLE, self::GROUP_FRONT_READ_SINGLE])]
    public array $featureProducts = [];

    #[Groups([self::GROUP_ADMIN_READ_SINGLE, self::GROUP_FRONT_READ_SINGLE])]
    #[Relation(targetResource: ProductAssociatedContent::class, excludedGroups: [ProductImage::GROUP_ADMIN_READ, ProductImage::GROUP_FRONT_READ])]
    public array $productAssociatedContents;

    #[I18nConstraint(groups: [self::GROUP_ADMIN_WRITE])]
    #[Groups([
        self::GROUP_ADMIN_READ,
        self::GROUP_ADMIN_WRITE,
        self::GROUP_FRONT_READ,
        CartItem::GROUP_FRONT_READ_SINGLE,
        ProductAssociation::GROUP_ADMIN_READ,
        ProductAssociation::GROUP_FRONT_READ,
    ])]
    public I18nCollection $i18ns;

    public function __construct()
    {
        parent::__construct();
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

    public function getTaxRule(): ?TaxRule
    {
        return $this->taxRule;
    }

    public function setTaxRule(?TaxRule $taxRule): self
    {
        $this->taxRule = $taxRule;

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

    public function isVisible(): bool
    {
        return $this->visible;
    }

    public function setVisible(bool $visible): self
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

    public function getTemplate(): ?Template
    {
        return $this->template;
    }

    public function setTemplate(?Template $template): self
    {
        $this->template = $template;

        return $this;
    }

    public function getBrand(): ?Brand
    {
        return $this->brand;
    }

    public function setBrand(?Brand $brand): self
    {
        $this->brand = $brand;

        return $this;
    }

    public function isVirtual(): bool
    {
        return $this->virtual;
    }

    public function getShippingSurcharge(): ?float
    {
        return $this->shippingSurcharge;
    }

    public function setShippingSurcharge(?float $shippingSurcharge): self
    {
        $this->shippingSurcharge = $shippingSurcharge;

        return $this;
    }

    public function getShippingSurchargeMode(): ?int
    {
        return $this->shippingSurchargeMode;
    }

    public function setShippingSurchargeMode(?int $shippingSurchargeMode): self
    {
        $this->shippingSurchargeMode = $shippingSurchargeMode;

        return $this;
    }

    public function getIsBundle(): ?bool
    {
        return $this->isBundle;
    }

    public function setIsBundle(?bool $isBundle): self
    {
        $this->isBundle = $isBundle;

        return $this;
    }

    public function getBundlePriceMode(): ?string
    {
        return $this->bundlePriceMode;
    }

    public function setBundlePriceMode(?string $bundlePriceMode): self
    {
        $this->bundlePriceMode = $bundlePriceMode;

        return $this;
    }

    public function getBundleDiscount(): ?float
    {
        return $this->bundleDiscount;
    }

    public function setBundleDiscount(?float $bundleDiscount): self
    {
        $this->bundleDiscount = $bundleDiscount;

        return $this;
    }

    public function getBundleDiscountType(): ?string
    {
        return $this->bundleDiscountType;
    }

    public function setBundleDiscountType(?string $bundleDiscountType): self
    {
        $this->bundleDiscountType = $bundleDiscountType;

        return $this;
    }

    public function isFreeShipping(): ?bool
    {
        return $this->freeShipping;
    }

    public function setFreeShipping(?bool $freeShipping): self
    {
        $this->freeShipping = $freeShipping;

        return $this;
    }

    public function setVirtual(bool $virtual): self
    {
        $this->virtual = $virtual;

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

    public function getProductCategories(): array
    {
        return $this->productCategories;
    }

    public function setProductCategories(array $productCategories): self
    {
        $this->productCategories = $productCategories;

        return $this;
    }

    public function getProductSaleElements(): array
    {
        return $this->productSaleElements;
    }

    public function setProductSaleElements(array $productSaleElements): self
    {
        $this->productSaleElements = $productSaleElements;

        return $this;
    }

    public function getFeatureProducts(): array
    {
        return $this->featureProducts;
    }

    public function setFeatureProducts(array $featureProducts): self
    {
        $this->featureProducts = $featureProducts;

        return $this;
    }

    public function getProductAssociatedContents(): array
    {
        return $this->productAssociatedContents;
    }

    public function setProductAssociatedContents(array $productAssociatedContents): self
    {
        $this->productAssociatedContents = $productAssociatedContents;

        return $this;
    }

    public static function getPropelRelatedTableMap(): ?TableMap
    {
        return new ProductTableMap();
    }

    public static function getI18nResourceClass(): string
    {
        return ProductI18n::class;
    }

    #[Callback(groups: [self::GROUP_ADMIN_WRITE])]
    public function checkDuplicateRef(ExecutionContextInterface $context): void
    {
        $resource = $context->getRoot();

        if (!isset($resource->ref)) {
            return;
        }

        $product = ProductQuery::create()->filterByRef($resource->ref)->findOne();

        if ($product && $product->getId() !== $this->getId()) {
            $context->addViolation(
                Translator::getInstance()->trans(
                    'A product with reference %ref already exists. Please choose another reference.',
                    ['%ref' => $resource->ref],
                    null,
                    'en_US',
                ),
            );
        }
    }

    #[Callback(groups: [self::GROUP_ADMIN_WRITE])]
    public function checkDefaultCategoryNotBlank(ExecutionContextInterface $context): void
    {
        $resource = $context->getRoot();
        $defaultCategory = [];

        /** @var ProductCategory $productCategory */
        foreach ($resource->getProductCategories() as $productCategory) {
            $defaultCategory[] = $productCategory->getDefaultCategory();
        }

        if (!\in_array(true, $defaultCategory, true)) {
            $context->addViolation(
                Translator::getInstance()->trans(
                    'There is no default category defined.',
                    [],
                    null,
                    'en_US',
                ),
            );
        }
    }

    #[Groups([
        self::GROUP_ADMIN_READ,
        self::GROUP_ADMIN_WRITE,
        self::GROUP_FRONT_READ,
        CartItem::GROUP_FRONT_READ_SINGLE,
        ProductAssociation::GROUP_ADMIN_READ,
        ProductAssociation::GROUP_FRONT_READ,
    ])]
    public function getPublicUrl()
    {
        /** @var \Thelia\Model\Category $propelModel */
        $propelModel = $this->getPropelModel();

        if (!$locale = $propelModel?->getLocale()) {
            $locale = $this->getDefaultLocale();
        }

        return $this->getUrl($locale);
    }

    public function getRewrittenUrlViewName(): string
    {
        /** @var \Thelia\Model\Category $propelModel */
        $propelModel = $this->getPropelModel();

        return $propelModel?->getRewrittenUrlViewName() ?: '';
    }
}
