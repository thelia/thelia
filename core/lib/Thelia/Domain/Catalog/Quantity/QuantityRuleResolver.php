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

namespace Thelia\Domain\Catalog\Quantity;

use Propel\Runtime\Propel;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\Service\ResetInterface;
use Thelia\Domain\Customer\Service\CustomerGroupResolver;
use Thelia\Domain\Pricing\CatalogActivityProbe;
use Thelia\Model\Customer;
use Thelia\Model\Map\ProductTableMap;
use Thelia\Model\Map\QuantityRuleTableMap;
use Thelia\Model\ProductQuery;
use Thelia\Model\ProductSaleElements;

class QuantityRuleResolver implements ResetInterface
{
    /** @var array<string, list<int>> */
    private array $applicableRuleIds = [];

    /** @var array<string, bool> */
    private array $ruledAlone = [];

    /** @var array<string, array<int, ?QuantityConstraints>> */
    private array $overrides = [];

    public function __construct(
        private readonly CustomerGroupResolver $customerGroupResolver,
        private readonly CatalogActivityProbe $catalogActivityProbe,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * @throws InvalidQuantityRuleException
     */
    public function ruleFor(ProductSaleElements $productSaleElements, ?Customer $customer): QuantityRule
    {
        return $this->rulesFor([$productSaleElements], $customer)[(int) $productSaleElements->getId()];
    }

    /**
     * @param iterable<ProductSaleElements> $productSaleElements
     *
     * @return array<int, QuantityRule>
     *
     * @throws InvalidQuantityRuleException
     */
    public function rulesFor(iterable $productSaleElements, ?Customer $customer): array
    {
        $byId = [];

        foreach ($productSaleElements as $saleElements) {
            $byId[(int) $saleElements->getId()] = $saleElements;
        }

        if ([] === $byId) {
            return [];
        }

        $this->warmProducts($byId);
        $overrides = $this->overridesFor(array_map(static fn (ProductSaleElements $saleElements): int => (int) $saleElements->getProductId(), $byId), $customer);
        $rules = [];

        foreach ($byId as $id => $saleElements) {
            $rules[$id] = $this->ruleOf($saleElements, $overrides[$id] ?? null);
        }

        return $rules;
    }

    /**
     * Reads, for a whole page, the lines of the rules of the customer that target its
     * combinations, so that resolving each of them afterwards costs no query.
     *
     * @param array<int, int> $productIdBySaleElementsId
     */
    public function preload(array $productIdBySaleElementsId, ?Customer $customer): void
    {
        if ([] !== $productIdBySaleElementsId) {
            $this->overridesFor($productIdBySaleElementsId, $customer);
        }
    }

    public function hasRulesFor(?Customer $customer): bool
    {
        return $this->catalogActivityProbe->read()->hasQuantityRules && [] !== $this->applicableRuleIdsFor($customer);
    }

    public function customerIsRuledAlone(?Customer $customer): bool
    {
        if (null === $customer || !$this->catalogActivityProbe->read()->hasQuantityRules) {
            return false;
        }

        $this->applicableRuleIdsFor($customer);

        return $this->ruledAlone[$this->keyOf($customer)] ?? false;
    }

    public function reset(): void
    {
        $this->applicableRuleIds = [];
        $this->ruledAlone = [];
        $this->overrides = [];
    }

    private function ruleOf(ProductSaleElements $saleElements, ?QuantityConstraints $override): QuantityRule
    {
        if (null !== $override) {
            try {
                return QuantityRule::measureOf($saleElements)->withConstraints($override->over(QuantityRule::catalogConstraintsOf($saleElements)));
            } catch (InvalidQuantityRuleException $exception) {
                $this->logger?->warning('A quantity rule of a customer does not fit the combination it targets, the catalog rule applies.', [
                    'product_sale_elements_id' => $saleElements->getId(),
                    'reason' => $exception->getMessage(),
                ]);
            }
        }

        return QuantityRule::ofCatalog($saleElements);
    }

    /**
     * @param array<int, ProductSaleElements> $byId
     */
    private function warmProducts(array $byId): void
    {
        if (\count($byId) < 2) {
            return;
        }

        $missing = [];

        foreach ($byId as $saleElements) {
            $productId = (int) $saleElements->getProductId();

            if ($productId > 0 && null === ProductTableMap::getInstanceFromPool((string) $productId)) {
                $missing[$productId] = $productId;
            }
        }

        if (\count($missing) > 1 && Propel::isInstancePoolingEnabled()) {
            ProductQuery::create()->filterById(array_values($missing))->find();
        }
    }

    /**
     * @param array<int, int> $byId the product of each combination, by combination
     *
     * @return array<int, ?QuantityConstraints>
     */
    private function overridesFor(array $byId, ?Customer $customer): array
    {
        if (!$this->catalogActivityProbe->read()->hasQuantityRules) {
            return [];
        }

        $ruleIds = $this->applicableRuleIdsFor($customer);

        if ([] === $ruleIds) {
            return [];
        }

        $key = implode(',', $ruleIds);
        $known = $this->overrides[$key] ?? [];
        $missing = array_diff_key($byId, $known);

        if ([] !== $missing) {
            $known += $this->readOverrides($ruleIds, $missing);
            $this->overrides[$key] = $known;
        }

        return array_intersect_key($known, $byId);
    }

    /**
     * @param list<int>       $ruleIds
     * @param array<int, int> $byId    the product of each combination, by combination
     *
     * @return array<int, ?QuantityConstraints>
     */
    private function readOverrides(array $ruleIds, array $byId): array
    {
        $productIds = array_unique(array_values($byId));

        $statement = Propel::getConnection(QuantityRuleTableMap::DATABASE_NAME)->prepare(\sprintf(
            'SELECT quantity_rule_id, product_id, product_sale_elements_id, min_quantity, quantity_step, max_quantity, packaging_quantity, packaging_code
             FROM `quantity_rule_item`
             WHERE quantity_rule_id IN (%s) AND (product_sale_elements_id IN (%s) OR product_id IN (%s))',
            implode(',', $ruleIds),
            implode(',', array_keys($byId)),
            implode(',', $productIds),
        ));
        $statement->execute();

        $bySaleElements = [];
        $byProduct = [];

        foreach ($statement->fetchAll(\PDO::FETCH_ASSOC) ?: [] as $row) {
            $constraints = QuantityConstraints::fromRow($row);

            if (null !== $row['product_sale_elements_id']) {
                $bySaleElements[(int) $row['quantity_rule_id']][(int) $row['product_sale_elements_id']] = $constraints;
            } else {
                $byProduct[(int) $row['quantity_rule_id']][(int) $row['product_id']] = $constraints;
            }
        }

        $overrides = [];

        foreach ($byId as $id => $productId) {
            $overrides[$id] = null;

            foreach ($ruleIds as $ruleId) {
                $found = $bySaleElements[$ruleId][$id] ?? $byProduct[$ruleId][$productId] ?? null;

                if (null !== $found) {
                    $overrides[$id] = $found;

                    break;
                }
            }
        }

        return $overrides;
    }

    /**
     * @return list<int>
     */
    private function applicableRuleIdsFor(?Customer $customer): array
    {
        $customerId = self::assignableCustomerId($customer);
        $groupId = $this->customerGroupResolver->groupIdOf($customer);
        $key = $this->keyOf($customer);

        if (isset($this->applicableRuleIds[$key])) {
            return $this->applicableRuleIds[$key];
        }

        $statement = Propel::getConnection(QuantityRuleTableMap::DATABASE_NAME)->prepare(
            'SELECT quantity_rule.id AS id,
                    MAX(assignment.customer_id IS NOT NULL) AS by_customer,
                    MAX(assignment.company_id IS NOT NULL) AS by_company
             FROM `quantity_rule` quantity_rule
             INNER JOIN `quantity_rule_assignment` assignment ON assignment.quantity_rule_id = quantity_rule.id
             WHERE quantity_rule.active = 1
               AND (
                   assignment.customer_group_id = :group_id
                   OR assignment.customer_id = :customer_id
                   OR assignment.company_id = (SELECT company_customer.company_id FROM `company_customer` company_customer WHERE company_customer.customer_id = :member_id LIMIT 1)
               )
             GROUP BY quantity_rule.id, quantity_rule.priority
             ORDER BY quantity_rule.priority ASC, by_customer DESC, by_company DESC, quantity_rule.id ASC'
        );
        $statement->execute(['group_id' => $groupId, 'customer_id' => $customerId, 'member_id' => $customerId]);

        $rows = $statement->fetchAll(\PDO::FETCH_ASSOC) ?: [];
        $this->ruledAlone[$key] = [] !== array_filter($rows, static fn (array $row): bool => 1 === (int) $row['by_customer'] || 1 === (int) $row['by_company']);

        return $this->applicableRuleIds[$key] = array_map(static fn (array $row): int => (int) $row['id'], $rows);
    }

    private function keyOf(?Customer $customer): string
    {
        return self::assignableCustomerId($customer).'|'.$this->customerGroupResolver->groupIdOf($customer);
    }

    private static function assignableCustomerId(?Customer $customer): int
    {
        return null === $customer || $customer->isNew() || 1 === (int) $customer->getIsGuest() ? 0 : (int) $customer->getId();
    }
}
