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

namespace Thelia\Domain\DataTransfer\Export;

/**
 * An export that holds data the right to run exports does not cover: the back office asks the
 * administrator for the resource it names, on top of the right on the exports, to list it, open
 * it and launch it.
 */
interface ResourceRestrictedExportInterface
{
    /**
     * @return string an admin resource code, see {@see \Thelia\Core\Security\Resource\AdminResources}
     */
    public function requiredResource(): string;
}
