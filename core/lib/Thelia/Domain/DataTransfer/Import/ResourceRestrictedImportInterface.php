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

/**
 * An import that writes data the right to run imports does not cover: running it also needs
 * the update right on the resource it names. The back office checks it before launching the
 * import, and ResourceRestrictedImportGuard refuses it when it begins for an administrator who
 * lacks it.
 */
interface ResourceRestrictedImportInterface
{
    /**
     * @return string an admin resource code, see {@see \Thelia\Core\Security\Resource\AdminResources}
     */
    public function requiredResource(): string;
}
