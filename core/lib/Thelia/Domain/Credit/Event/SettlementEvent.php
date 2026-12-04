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

namespace Thelia\Domain\Credit\Event;

use Symfony\Contracts\EventDispatcher\Event;
use Thelia\Model\OrderSettlement;

/**
 * A settlement of an order was recorded or cancelled, and the change is committed.
 */
final class SettlementEvent extends Event
{
    public function __construct(private readonly OrderSettlement $settlement)
    {
    }

    public function getSettlement(): OrderSettlement
    {
        return $this->settlement;
    }
}
