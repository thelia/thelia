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

namespace Thelia\Domain\Sales\Impersonation\Event;

use Symfony\Contracts\EventDispatcher\Event;
use Thelia\Domain\Sales\Impersonation\ImpersonationMarker;

/**
 * An administrator stopped acting on behalf of a customer, for the reason the log keeps
 * (resumed, out_of_portfolio, admin_logout, expired). Dispatched by its class name, after the
 * session is given back.
 */
final class ImpersonationEndedEvent extends Event
{
    public function __construct(
        public readonly ImpersonationMarker $marker,
        public readonly string $reason,
    ) {
    }
}
