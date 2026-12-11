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

namespace Thelia\Domain\Sales\Impersonation\Exception;

/**
 * An impersonation that may not start: no right, a customer out of the portfolio, a token that
 * is not valid any more, an impersonation already running. The message names no customer.
 */
final class ImpersonationRefusedException extends \RuntimeException
{
}
