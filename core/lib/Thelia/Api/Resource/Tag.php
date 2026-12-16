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
use ApiPlatform\Metadata\Put;
use ApiPlatform\Metadata\QueryParameter;
use Propel\Runtime\Map\TableMap;
use Symfony\Component\Serializer\Annotation\Groups;
use Symfony\Component\Validator\Constraints\Callback;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\Regex;
use Symfony\Component\Validator\Context\ExecutionContextInterface;
use Thelia\Api\Bridge\Propel\Filter\OrderFilter;
use Thelia\Api\Bridge\Propel\Filter\SearchFilter;
use Thelia\Model\Map\TagTableMap;
use Thelia\Model\Tag as TagModel;
use Thelia\Model\TagQuery;

/**
 * A free-text marker an administrator puts on a shop object.
 *
 * Administration only: tags are internal, so this resource declares no /front
 * operation. Its reach is guarded by AdminApiPermissionListener through the
 * AdminResources code mapped in AdminApiResourcePermissions.
 */
#[ApiResource(
    operations: [
        new Post(uriTemplate: '/admin/tags'),
        new GetCollection(uriTemplate: '/admin/tags'),
        new Get(
            uriTemplate: '/admin/tags/{id}',
            normalizationContext: ['groups' => [self::GROUP_ADMIN_READ, self::GROUP_ADMIN_READ_SINGLE]],
        ),
        // Not a standard PUT: the resource the validator sees is the row the URI
        // names, populated with the body, so verifyLabelIsNotAlreadyUsed() can tell
        // a tag saved back under its own label from a collision with another one.
        // A standard PUT validates a fresh object that carries no id, and every
        // write on an existing tag is then refused as a collision with itself.
        new Put(uriTemplate: '/admin/tags/{id}', extraProperties: ['standard_put' => false]),
        new Patch(uriTemplate: '/admin/tags/{id}'),
        new Delete(uriTemplate: '/admin/tags/{id}'),
    ],
    normalizationContext: ['groups' => [self::GROUP_ADMIN_READ]],
    denormalizationContext: ['groups' => [self::GROUP_ADMIN_WRITE]],
)]
#[QueryParameter(key: 'id', filter: SearchFilter::class, property: 'id')]
#[QueryParameter(key: 'id[]', filter: SearchFilter::class, property: 'id')]
#[QueryParameter(key: 'label', filter: SearchFilter::class, property: 'label', filterContext: 'partial')]
#[QueryParameter(key: 'order[id]', filter: OrderFilter::class, property: 'id')]
#[QueryParameter(key: 'order[label]', filter: OrderFilter::class, property: 'label')]
class Tag implements PropelResourceInterface
{
    use PropelResourceTrait;

    public const GROUP_ADMIN_READ = 'admin:tag:read';
    public const GROUP_ADMIN_READ_SINGLE = 'admin:tag:read:single';
    public const GROUP_ADMIN_WRITE = 'admin:tag:write';

    #[Groups([self::GROUP_ADMIN_READ, TagElement::GROUP_ADMIN_READ])]
    public ?int $id = null;

    /**
     * Free text, so bounded and escaped at rendering. Uniqueness is the unique
     * index on the column, which under utf8mb4_general_ci also folds case and
     * Latin accents: "vip" resolves to an existing "VIP" rather than to a
     * second tag.
     */
    #[Groups([self::GROUP_ADMIN_READ, self::GROUP_ADMIN_WRITE, TagElement::GROUP_ADMIN_READ])]
    // The trim normalizer is what makes NotBlank see a label of spaces as blank:
    // without it "   " passes validation, Tag::preSave() then reduces it to an empty
    // string, and the API creates a tag with no label at all. TagService refuses that
    // case, but the API never goes through the service — it saves the model directly.
    #[NotBlank(normalizer: 'trim')]
    #[Length(max: 100)]
    public string $label;

    /**
     * Hexadecimal colour, validated against a strict format rather than trusted:
     * this value reaches a style attribute in the back-office.
     */
    #[Groups([self::GROUP_ADMIN_READ, self::GROUP_ADMIN_WRITE, TagElement::GROUP_ADMIN_READ])]
    #[Regex(pattern: '/^#[0-9A-Fa-f]{6}$/', message: 'The colour must be a hexadecimal code, for instance #1A2B3C.')]
    public ?string $colorCode = null;

    #[Groups([self::GROUP_ADMIN_READ])]
    public ?\DateTime $createdAt = null;

    #[Groups([self::GROUP_ADMIN_READ])]
    public ?\DateTime $updatedAt = null;

    /**
     * The collision is looked up rather than left to the unique index, as
     * TagService::create() and rename() do for the back-office: the index
     * answers with a PropelException the client reads as a server fault, and
     * under utf8mb4_general_ci it fires on a spelling the caller never typed
     * ("vip" onto "VIP"), so the refusal has to name the tag standing in the way.
     */
    #[Callback]
    public function verifyLabelIsNotAlreadyUsed(ExecutionContextInterface $context): void
    {
        if (!isset($this->label)) {
            return;
        }

        $normalizedLabel = TagModel::normalizeLabel($this->label);

        if ('' === $normalizedLabel) {
            return;
        }

        $conflicting = TagQuery::create()->findOneByLabel($normalizedLabel);

        if (!$conflicting instanceof TagModel || $conflicting->getId() === $this->id) {
            return;
        }

        $context->buildViolation('Another tag already carries this label: "{{ label }}".')
            ->setParameter('{{ label }}', (string) $conflicting->getLabel())
            ->atPath('label')
            ->addViolation();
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

    public function getLabel(): string
    {
        return $this->label;
    }

    public function setLabel(string $label): self
    {
        $this->label = $label;

        return $this;
    }

    public function getColorCode(): ?string
    {
        return $this->colorCode;
    }

    public function setColorCode(?string $colorCode): self
    {
        $this->colorCode = $colorCode;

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
        return new TagTableMap();
    }
}
