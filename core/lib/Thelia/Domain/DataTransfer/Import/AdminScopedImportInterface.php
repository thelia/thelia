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

namespace Thelia\Domain\DataTransfer\Import;

use Thelia\Model\Admin;

/**
 * An import whose rows depend on the rights of the administrator who launched it: the import
 * handler hands it that administrator before the first row, null when the import runs from the
 * console, where nobody is signed in.
 */
interface AdminScopedImportInterface
{
    public function setAdmin(?Admin $admin): void;

    public function getAdmin(): ?Admin;
}
