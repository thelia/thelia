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

namespace Thelia\Api\Bridge\Propel\Extension;

use ApiPlatform\Metadata\HttpOperation;
use ApiPlatform\Metadata\Operation;
use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\ActiveQuery\ModelCriteria;
use Thelia\Api\Resource\ModuleConfig;
use Thelia\Api\Resource\SaleUnitModuleConfig;
use Thelia\Api\Security\AdminApiModuleAccess;
use Thelia\Model\Map\ModuleConfigTableMap;
use Thelia\Model\Map\SaleUnitModuleConfigTableMap;

/**
 * Keeps in the lists of module settings of the admin API the settings of the modules the
 * administrator may view. The list of the modules stays whole, as on the module screen of
 * the back office, and so does the list of their images, which the front API publishes.
 */
final readonly class ModuleSettingsAccessExtension implements QueryCollectionExtensionInterface
{
    private const array MODULE_COLUMNS = [
        ModuleConfig::class => ModuleConfigTableMap::COL_MODULE_ID,
        SaleUnitModuleConfig::class => SaleUnitModuleConfigTableMap::COL_MODULE_ID,
    ];

    public function __construct(private AdminApiModuleAccess $moduleAccess)
    {
    }

    public function applyToCollection(ModelCriteria $query, string $resourceClass, ?Operation $operation = null, array $context = []): void
    {
        $column = self::MODULE_COLUMNS[$resourceClass] ?? null;

        if (null === $column || !$operation instanceof HttpOperation || !str_starts_with($operation->getUriTemplate() ?? '', '/admin')) {
            return;
        }

        $moduleIds = $this->moduleAccess->viewableModuleIds();

        if (null !== $moduleIds) {
            $query->addAnd($column, $moduleIds, Criteria::IN);
        }
    }
}
