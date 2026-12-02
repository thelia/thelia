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
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\Regex;
use Symfony\Component\Validator\Context\ExecutionContextInterface;
use Thelia\Api\Bridge\Propel\Filter\BooleanFilter;
use Thelia\Api\Bridge\Propel\Filter\OrderFilter;
use Thelia\Api\Bridge\Propel\Filter\SearchFilter;
use Thelia\Model\Map\QuantityRuleTableMap;
use Thelia\Model\QuantityRuleQuery;

/**
 * A named set of quantity lines (minimum, step, maximum, packaging) for products and
 * combinations, applied to the customers, companies and groups it is assigned to.
 *
 * Administration only: who buys by which quantities is never disclosed to the storefront.
 */
#[ApiResource(
    operations: [
        new Post(uriTemplate: '/admin/quantity_rules'),
        new GetCollection(uriTemplate: '/admin/quantity_rules'),
        new Get(uriTemplate: '/admin/quantity_rules/{id}'),
        new Put(uriTemplate: '/admin/quantity_rules/{id}'),
        new Patch(uriTemplate: '/admin/quantity_rules/{id}'),
        new Delete(uriTemplate: '/admin/quantity_rules/{id}'),
    ],
    normalizationContext: ['groups' => [self::GROUP_ADMIN_READ]],
    denormalizationContext: ['groups' => [self::GROUP_ADMIN_WRITE]],
)]
#[ApiFilter(
    filterClass: SearchFilter::class,
    properties: [
        'id',
        'code' => 'exact',
    ],
)]
#[ApiFilter(
    filterClass: BooleanFilter::class,
    properties: [
        'active',
    ],
)]
#[ApiFilter(
    filterClass: OrderFilter::class,
    properties: [
        'priority',
        'code',
    ],
)]
class QuantityRule extends AbstractTranslatableResource
{
    public const GROUP_ADMIN_READ = 'admin:quantity_rule:read';
    public const GROUP_ADMIN_WRITE = 'admin:quantity_rule:write';

    public const CODE_PATTERN = '/^[A-Za-z0-9._-]{1,64}$/';

    #[Groups([self::GROUP_ADMIN_READ])]
    public ?int $id = null;

    #[Groups([self::GROUP_ADMIN_READ, self::GROUP_ADMIN_WRITE])]
    #[NotBlank(groups: [self::GROUP_ADMIN_WRITE])]
    #[Length(max: 64, groups: [self::GROUP_ADMIN_WRITE])]
    #[Regex(
        pattern: self::CODE_PATTERN,
        message: 'The code is made of letters, digits, dots, dashes and underscores, 64 characters at most.',
        groups: [self::GROUP_ADMIN_WRITE],
    )]
    public ?string $code = null;

    /**
     * Lowest first: the rule with the smallest priority is looked up first.
     */
    #[Groups([self::GROUP_ADMIN_READ, self::GROUP_ADMIN_WRITE])]
    public ?int $priority = null;

    #[Groups([self::GROUP_ADMIN_READ, self::GROUP_ADMIN_WRITE])]
    public ?bool $active = null;

    #[Groups([self::GROUP_ADMIN_READ])]
    public ?\DateTime $createdAt = null;

    #[Groups([self::GROUP_ADMIN_READ])]
    public ?\DateTime $updatedAt = null;

    #[Groups([self::GROUP_ADMIN_READ, self::GROUP_ADMIN_WRITE])]
    public I18nCollection $i18ns;

    #[Callback(groups: [self::GROUP_ADMIN_WRITE])]
    public function validateCodeUniqueness(ExecutionContextInterface $context): void
    {
        if (null === $this->code || '' === $this->code) {
            return;
        }

        $query = QuantityRuleQuery::create()->filterByCode($this->code);

        if (null !== $this->id) {
            $query->filterById($this->id, '<>');
        }

        if ($query->exists()) {
            $context->buildViolation('This code is already used by another quantity rule.')
                ->atPath('code')
                ->addViolation();
        }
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

    public function getCode(): ?string
    {
        return $this->code;
    }

    public function setCode(?string $code): self
    {
        $this->code = $code;

        return $this;
    }

    public function getPriority(): ?int
    {
        return $this->priority;
    }

    public function setPriority(?int $priority): self
    {
        $this->priority = $priority;

        return $this;
    }

    public function getActive(): ?bool
    {
        return $this->active;
    }

    public function setActive(?bool $active): self
    {
        $this->active = $active;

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
        return new QuantityRuleTableMap();
    }

    public static function getI18nResourceClass(): string
    {
        return QuantityRuleI18n::class;
    }
}
