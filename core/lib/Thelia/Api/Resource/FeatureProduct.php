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

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\QueryParameter;
use Propel\Runtime\Map\TableMap;
use Symfony\Component\Serializer\Annotation\Groups;
use Thelia\Api\Bridge\Propel\Attribute\Relation;
use Thelia\Api\Bridge\Propel\Filter\OrderFilter;
use Thelia\Api\State\Processor\FeatureProductProcessor;
use Thelia\Model\FeatureAvI18nQuery;
use Thelia\Model\FeatureProduct as FeatureProductModel;
use Thelia\Model\Lang;
use Thelia\Model\Map\FeatureProductTableMap;

/**
 * A value of a feature on a product: either one of the values the feature
 * lists, or a free text of the product's own.
 *
 * The admin API writes one value at a time, through the same events as the
 * back office. A free text is stored as a translation, in the `locale` the
 * payload names or the shop's default language; writing it in another
 * language adds that translation and keeps the others.
 */
#[ApiResource(
    operations: [
        new Post(
            uriTemplate: '/admin/feature_products',
            normalizationContext: ['groups' => [self::GROUP_ADMIN_READ, self::GROUP_ADMIN_READ_SINGLE]],
            denormalizationContext: ['groups' => [self::GROUP_ADMIN_WRITE, self::GROUP_ADMIN_CREATE]],
            processor: FeatureProductProcessor::class,
        ),
        new Patch(
            uriTemplate: '/admin/feature_products/{id}',
            normalizationContext: ['groups' => [self::GROUP_ADMIN_READ, self::GROUP_ADMIN_READ_SINGLE]],
            processor: FeatureProductProcessor::class,
        ),
        new Delete(
            uriTemplate: '/admin/feature_products/{id}',
            processor: FeatureProductProcessor::class,
        ),
        new Get(
            uriTemplate: '/admin/feature_products/{id}',
            normalizationContext: ['groups' => [self::GROUP_ADMIN_READ, self::GROUP_ADMIN_READ_SINGLE]],
        ),
        new Get(
            uriTemplate: '/admin/feature_products/{product}/features/{feature}/feature_avs/{featureAv}',
            normalizationContext: ['groups' => [self::GROUP_ADMIN_READ, self::GROUP_ADMIN_READ_SINGLE]],
        ),
    ],
    normalizationContext: ['groups' => [self::GROUP_ADMIN_READ]],
    denormalizationContext: ['groups' => [self::GROUP_ADMIN_WRITE]],
)]
#[ApiResource(
    operations: [
        new GetCollection(
            uriTemplate: '/front/feature_products',
            normalizationContext: ['groups' => [self::GROUP_FRONT_READ]],
        ),
        new Get(
            uriTemplate: '/front/feature_products/{id}',
            normalizationContext: ['groups' => [self::GROUP_FRONT_READ, self::GROUP_FRONT_READ_SINGLE]],
        ),
        new Get(
            uriTemplate: '/front/feature_products/{product}/features/{feature}/feature_avs/{featureAv}',
            normalizationContext: ['groups' => [self::GROUP_FRONT_READ, self::GROUP_FRONT_READ_SINGLE]],
        ),
    ],
    normalizationContext: ['groups' => [self::GROUP_FRONT_READ]],
)]
#[QueryParameter(key: 'order[position]', filter: OrderFilter::class, property: 'position')]
#[QueryParameter(key: 'order[product.id]', filter: OrderFilter::class, property: 'product.id')]
#[QueryParameter(key: 'order[feature.id]', filter: OrderFilter::class, property: 'feature.id')]
#[QueryParameter(key: 'order[featureAv.id]', filter: OrderFilter::class, property: 'featureAv.id')]
class FeatureProduct implements PropelResourceInterface
{
    use PropelResourceTrait;

    public const GROUP_ADMIN_READ = 'admin:feature_product:read';
    public const GROUP_ADMIN_READ_SINGLE = 'admin:feature_product:read:single';
    public const GROUP_ADMIN_WRITE = 'admin:feature_product:write';
    public const GROUP_ADMIN_CREATE = 'admin:feature_product:create';
    public const GROUP_FRONT_READ = 'front:feature_product:read';
    public const GROUP_FRONT_READ_SINGLE = 'front:feature_product:read:single';

    #[Groups([
        self::GROUP_ADMIN_READ,
        self::GROUP_FRONT_READ,
        Product::GROUP_ADMIN_READ_SINGLE,
        Product::GROUP_FRONT_READ_SINGLE,
    ])]
    public ?int $id = null;

    #[Relation(targetResource: Product::class)]
    #[Groups([self::GROUP_ADMIN_READ_SINGLE, self::GROUP_FRONT_READ_SINGLE, self::GROUP_ADMIN_CREATE])]
    public Product $product;

    #[Relation(targetResource: Feature::class)]
    #[Groups([
        self::GROUP_ADMIN_READ_SINGLE,
        self::GROUP_ADMIN_CREATE,
        self::GROUP_FRONT_READ,
        Product::GROUP_ADMIN_READ_SINGLE,
        Product::GROUP_FRONT_READ_SINGLE,
    ])]
    public Feature $feature;

    #[Relation(targetResource: FeatureAv::class)]
    #[Groups([
        self::GROUP_ADMIN_READ_SINGLE,
        self::GROUP_ADMIN_CREATE,
        self::GROUP_FRONT_READ,
        Product::GROUP_ADMIN_READ_SINGLE,
        Product::GROUP_FRONT_READ_SINGLE,
    ])]
    public FeatureAv $featureAv;

    #[Groups([
        self::GROUP_ADMIN_READ,
        self::GROUP_FRONT_READ,
        self::GROUP_ADMIN_WRITE,
        Product::GROUP_ADMIN_READ_SINGLE,
        Product::GROUP_FRONT_READ_SINGLE,
    ])]
    public string $free_text_value;

    #[Groups([
        self::GROUP_ADMIN_READ,
        self::GROUP_FRONT_READ,
        self::GROUP_ADMIN_CREATE,
        Product::GROUP_ADMIN_READ_SINGLE,
        Product::GROUP_FRONT_READ_SINGLE,
    ])]
    public ?bool $is_free_text = false;

    /**
     * The language a free text is written in, the shop's default language when
     * left out. Write-only.
     */
    #[Groups([self::GROUP_ADMIN_WRITE])]
    public ?string $locale = null;

    #[Groups([self::GROUP_ADMIN_READ, self::GROUP_FRONT_READ])]
    public ?int $position = null;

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

    public function getProduct(): Product
    {
        return $this->product;
    }

    public function setProduct(Product $product): self
    {
        $this->product = $product;

        return $this;
    }

    public function getFeature(): Feature
    {
        return $this->feature;
    }

    public function setFeature(Feature $feature): self
    {
        $this->feature = $feature;

        return $this;
    }

    public function getFeatureAv(): FeatureAv
    {
        return $this->featureAv;
    }

    public function setFeatureAv(FeatureAv $featureAv): self
    {
        $this->featureAv = $featureAv;

        return $this;
    }

    public function getFreeTextValue(): string
    {
        return $this->free_text_value;
    }

    public function setFreeTextValue(string $free_text_value): self
    {
        $this->free_text_value = $free_text_value;

        return $this;
    }

    public function getIsFreeText(): ?bool
    {
        return $this->is_free_text;
    }

    public function setIsFreeText(?bool $is_free_text): self
    {
        $this->is_free_text = $is_free_text;

        return $this;
    }

    public function getLocale(): ?string
    {
        return $this->locale;
    }

    public function setLocale(?string $locale): self
    {
        $this->locale = $locale;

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

    /**
     * The two free text fields are filled by hand: their snake_case names match
     * no getter the transformer looks for. A free text is not stored on the row
     * but as the translated title of a value of its own: it is read back from
     * that translation, in the language the request asks for, the shop's
     * default language otherwise.
     */
    public function afterModelToResource(array $context): void
    {
        $model = $this->getPropelModel();

        if (!$model instanceof FeatureProductModel) {
            return;
        }

        $this->setIsFreeText((bool) $model->getIsFreeText());

        if (!$model->getIsFreeText()) {
            return;
        }

        $requestedLocale = $context['filters']['locale'] ?? null;
        $locale = \is_string($requestedLocale) && '' !== $requestedLocale
            ? $requestedLocale
            : (string) Lang::getDefaultLanguage()->getLocale();

        $translation = FeatureAvI18nQuery::create()
            ->filterById((int) $model->getFeatureAvId())
            ->filterByLocale($locale)
            ->findOne();

        $this->setFreeTextValue((string) $translation?->getTitle());
    }

    public static function getPropelRelatedTableMap(): ?TableMap
    {
        return new FeatureProductTableMap();
    }
}
