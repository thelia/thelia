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

namespace Thelia\Api\Security;

use ApiPlatform\Metadata\Exception\ItemNotFoundException;
use ApiPlatform\Metadata\Operation;
use Propel\Runtime\ActiveQuery\ModelCriteria;
use Thelia\Api\Bridge\Propel\Attribute\Relation;
use Thelia\Api\Bridge\Propel\Extension\AdminSaleUnitScopeExtension;
use Thelia\Api\Bridge\Propel\Extension\SalesRepPortfolioExtension;
use Thelia\Api\Resource\PropelResourceInterface;

/**
 * Holds the resources a body names by their bare id, {"id": 12}, to what the administrator may
 * read. One named by its IRI is read through the same extensions, and answers "Item not found"
 * when it is out of reach; the bare id would otherwise go straight to the row.
 */
final readonly class NestedResourceReach
{
    public function __construct(
        private SalesRepPortfolioExtension $portfolio,
        private AdminSaleUnitScopeExtension $saleUnitScope,
    ) {
    }

    /**
     * @throws ItemNotFoundException when a nested resource is out of the reach of the current administrator
     */
    public function check(PropelResourceInterface $data, Operation $operation): void
    {
        $visited = [spl_object_id($data) => true];
        $this->checkNested($data, $operation, $visited);
    }

    /**
     * @param array<int, true> $visited
     */
    private function checkNested(PropelResourceInterface $parent, Operation $operation, array &$visited): void
    {
        foreach ((new \ReflectionClass($parent))->getProperties() as $property) {
            if ([] === $property->getAttributes(Relation::class) || !$property->isInitialized($parent)) {
                continue;
            }

            $value = $property->getValue($parent);

            foreach (\is_array($value) ? $value : [$value] as $nested) {
                if (!$nested instanceof PropelResourceInterface || isset($visited[spl_object_id($nested)])) {
                    continue;
                }

                $visited[spl_object_id($nested)] = true;

                if (!$this->isReached($nested, $operation)) {
                    throw new ItemNotFoundException('Item not found.');
                }

                $this->checkNested($nested, $operation, $visited);
            }
        }
    }

    private function isReached(PropelResourceInterface $nested, Operation $operation): bool
    {
        $id = method_exists($nested, 'getId') ? $nested->getId() : null;
        $loaded = $nested->getPropelModel();

        // Read from the database under the same bounds, or a row to create.
        if (null === $id || (null !== $loaded && method_exists($loaded, 'getId') && (int) $loaded->getId() === (int) $id)) {
            return true;
        }

        $tableMap = $nested::getPropelRelatedTableMap();

        if (null === $tableMap) {
            return true;
        }

        /** @var class-string<ModelCriteria> $queryClass */
        $queryClass = $tableMap->getClassName().'Query';
        $query = $queryClass::create();
        $this->portfolio->applyToItem($query, $nested::class, $operation);
        $this->saleUnitScope->applyToItem($query, $nested::class, $operation);

        return [] === $query->getMap() || $query->filterByPrimaryKey($id)->exists();
    }
}
