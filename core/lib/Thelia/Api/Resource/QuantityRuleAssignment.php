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
use Symfony\Component\Validator\Constraints\NotNull;
use Symfony\Component\Validator\Context\ExecutionContextInterface;
use Thelia\Api\Bridge\Propel\Attribute\Relation;
use Thelia\Api\Bridge\Propel\Filter\SearchFilter;
use Thelia\Model\Map\QuantityRuleAssignmentTableMap;
use Thelia\Model\QuantityRuleAssignmentQuery;

/**
 * The customer group or the customer a price list is assigned to: exactly one of the two.
 *
 * Administration only: who is on which quantity rule is never disclosed to the storefront.
 */
#[ApiResource(
    operations: [
        new Post(uriTemplate: '/admin/quantity_rule_assignments'),
        new GetCollection(uriTemplate: '/admin/quantity_rule_assignments'),
        new Get(uriTemplate: '/admin/quantity_rule_assignments/{id}'),
        new Put(uriTemplate: '/admin/quantity_rule_assignments/{id}'),
        new Patch(uriTemplate: '/admin/quantity_rule_assignments/{id}'),
        new Delete(uriTemplate: '/admin/quantity_rule_assignments/{id}'),
    ],
    normalizationContext: ['groups' => [self::GROUP_ADMIN_READ]],
    denormalizationContext: ['groups' => [self::GROUP_ADMIN_WRITE]],
)]
#[ApiFilter(
    filterClass: SearchFilter::class,
    properties: [
        'id',
        'quantityRule.id' => [
            'strategy' => 'exact',
            'fieldPath' => 'quantity_rule_assignment.quantity_rule_id',
        ],
        'customerGroup.id' => [
            'strategy' => 'exact',
            'fieldPath' => 'quantity_rule_assignment.customer_group_id',
        ],
        'customer.id' => [
            'strategy' => 'exact',
            'fieldPath' => 'quantity_rule_assignment.customer_id',
        ],
        'company.id' => [
            'strategy' => 'exact',
            'fieldPath' => 'quantity_rule_assignment.company_id',
        ],
    ],
)]
class QuantityRuleAssignment implements PropelResourceInterface
{
    use PropelResourceTrait;

    public const GROUP_ADMIN_READ = 'admin:quantity_rule_assignment:read';
    public const GROUP_ADMIN_WRITE = 'admin:quantity_rule_assignment:write';

    #[Groups([self::GROUP_ADMIN_READ])]
    public ?int $id = null;

    #[Relation(targetResource: QuantityRule::class)]
    #[Groups([self::GROUP_ADMIN_READ, self::GROUP_ADMIN_WRITE])]
    #[NotNull(groups: [self::GROUP_ADMIN_WRITE])]
    public QuantityRule $quantityRule;

    #[Relation(targetResource: CustomerGroup::class)]
    #[Groups([self::GROUP_ADMIN_READ, self::GROUP_ADMIN_WRITE])]
    public ?CustomerGroup $customerGroup = null;

    #[Relation(targetResource: Customer::class)]
    #[Groups([self::GROUP_ADMIN_READ, self::GROUP_ADMIN_WRITE])]
    public ?Customer $customer = null;

    #[Relation(targetResource: Company::class)]
    #[Groups([self::GROUP_ADMIN_READ, self::GROUP_ADMIN_WRITE])]
    public ?Company $company = null;

    #[Callback(groups: [self::GROUP_ADMIN_WRITE])]
    public function validateOneScope(ExecutionContextInterface $context): void
    {
        $scopes = array_filter(['customerGroup' => $this->customerGroup, 'customer' => $this->customer, 'company' => $this->company]);

        if ([] === $scopes) {
            $context->buildViolation('An assignment needs a customer group, a customer or a company.')
                ->atPath('customerGroup')
                ->addViolation();

            return;
        }

        if (\count($scopes) > 1) {
            $context->buildViolation('An assignment targets one of a customer group, a customer or a company.')
                ->atPath(array_keys($scopes)[1])
                ->addViolation();
        }
    }

    #[Callback(groups: [self::GROUP_ADMIN_WRITE])]
    public function validateUniqueness(ExecutionContextInterface $context): void
    {
        $scopes = array_filter(['customerGroup' => $this->customerGroup, 'customer' => $this->customer, 'company' => $this->company]);

        if (!isset($this->quantityRule) || 1 !== \count($scopes)) {
            return;
        }

        $query = QuantityRuleAssignmentQuery::create()->filterByQuantityRuleId($this->quantityRule->getId());
        $path = array_key_first($scopes);
        $target = $scopes[$path]->getId();

        match ($path) {
            'customerGroup' => $query->filterByCustomerGroupId($target),
            'customer' => $query->filterByCustomerId($target),
            'company' => $query->filterByCompanyId($target),
        };

        if (null !== $this->id) {
            $query->filterById($this->id, '<>');
        }

        if ($query->exists()) {
            $context->buildViolation('This quantity rule is already assigned to this customer group, customer or company.')
                ->atPath($path)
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

    public function getQuantityRule(): QuantityRule
    {
        return $this->quantityRule;
    }

    public function setQuantityRule(QuantityRule $quantityRule): self
    {
        $this->quantityRule = $quantityRule;

        return $this;
    }

    public function getCustomerGroup(): ?CustomerGroup
    {
        return $this->customerGroup;
    }

    public function setCustomerGroup(?CustomerGroup $customerGroup): self
    {
        $this->customerGroup = $customerGroup;

        return $this;
    }

    public function getCustomer(): ?Customer
    {
        return $this->customer;
    }

    public function setCustomer(?Customer $customer): self
    {
        $this->customer = $customer;

        return $this;
    }

    public function getCompany(): ?Company
    {
        return $this->company;
    }

    public function setCompany(?Company $company): self
    {
        $this->company = $company;

        return $this;
    }

    public static function getPropelRelatedTableMap(): ?TableMap
    {
        return new QuantityRuleAssignmentTableMap();
    }
}
