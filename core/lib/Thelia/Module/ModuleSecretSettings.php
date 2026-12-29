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

namespace Thelia\Module;

use Thelia\Model\ModuleQuery;

/**
 * The settings a module declares as secrets (BaseModule::getSecretConfigNames()), read
 * once per module and process.
 */
final class ModuleSecretSettings
{
    /** @var array<int, list<string>> */
    private static array $namesByModuleId = [];

    public static function isSecret(int $moduleId, string $name): bool
    {
        return \in_array($name, self::namesOf($moduleId), true);
    }

    /**
     * @return list<string>
     */
    public static function namesOf(int $moduleId): array
    {
        if (\array_key_exists($moduleId, self::$namesByModuleId)) {
            return self::$namesByModuleId[$moduleId];
        }

        $class = (string) ModuleQuery::create()->findPk($moduleId)?->getFullNamespace();
        $names = '' !== $class && class_exists($class) && is_subclass_of($class, BaseModule::class)
            ? array_values(array_filter($class::getSecretConfigNames(), is_string(...)))
            : [];

        return self::$namesByModuleId[$moduleId] = $names;
    }

    /**
     * @internal
     */
    public static function reset(): void
    {
        self::$namesByModuleId = [];
    }
}
