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
 * An administrator started acting on behalf of a customer: the customer is in the session, the
 * log line is written. Dispatched by its class name.
 */
final class ImpersonationStartedEvent extends Event
{
    public function __construct(public readonly ImpersonationMarker $marker)
    {
    }
}
