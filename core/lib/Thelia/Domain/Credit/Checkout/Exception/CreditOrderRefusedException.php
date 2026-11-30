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

namespace Thelia\Domain\Credit\Checkout\Exception;

use Thelia\Domain\Checkout\Exception\CheckoutException;

/**
 * The credit account of the buyer does not let them pay this order on account. The messages say
 * nothing of the limit nor of the outstanding: they would let the buyer deduce the limit.
 */
abstract class CreditOrderRefusedException extends CheckoutException
{
}
