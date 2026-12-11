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

namespace Thelia\Tests\Support\SalesRep;

use Thelia\Module\DeferredPaymentModuleInterface;

/**
 * A payment module class that takes no payment at the order, for a fixture module row to point
 * at: what a deferred payment module is, is read from the class the row names.
 */
abstract class DeferredPaymentFixture implements DeferredPaymentModuleInterface
{
}
