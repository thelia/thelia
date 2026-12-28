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

/**
 * A resource with properties a write must not empty by leaving them out: a PUT, or an element sent
 * inside its parent, builds the resource from the body, where a value left out and an explicit null
 * would otherwise read the same.
 */
interface KeepsUnsentPropertiesInterface
{
    /**
     * Whether the stored value of the property stays as it is, because the body did not carry it.
     */
    public function keepsStoredValueOf(string $property): bool;
}
