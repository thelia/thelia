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

namespace Thelia\Domain\Purchasing\Exception;

/**
 * A coefficient or a markup rate that cannot give a price: not a number, a coefficient that is
 * not above zero, a markup rate below zero or of 100 % and more. The message is meant for the
 * administrator.
 */
final class InvalidPriceTargetException extends \InvalidArgumentException
{
}
