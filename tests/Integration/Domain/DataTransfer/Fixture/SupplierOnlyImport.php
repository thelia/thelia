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

namespace Thelia\Tests\Integration\Domain\DataTransfer\Fixture;

use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Domain\DataTransfer\Import\AbstractImport;
use Thelia\Domain\DataTransfer\Import\ResourceRestrictedImportInterface;

/**
 * Names a resource without asking for the administrator.
 */
final class SupplierOnlyImport extends AbstractImport implements ResourceRestrictedImportInterface
{
    /** @var list<string> */
    public static array $rows = [];

    protected array $mandatoryColumns = ['ref'];

    public function importData(array $data): ?string
    {
        self::$rows[] = (string) $data['ref'];

        return null;
    }

    public function requiredResource(): string
    {
        return AdminResources::SUPPLIER;
    }
}
