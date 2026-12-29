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

namespace Thelia\Tests\Unit\Domain\Shipping\Service;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Thelia\Core\HttpFoundation\Session\Session;
use Thelia\Domain\Shipping\Service\DeliverySessionStorage;

/**
 * What a delivery module keeps for the order in progress is gone once the order is placed.
 */
final class DeliverySessionStorageTest extends TestCase
{
    public function testTheChoicesOfADeliveryAreReadThenForgottenTogether(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $session->set('unrelated', 'kept');
        $storage = new DeliverySessionStorage($session);
        $storage->setDeliveryData('pickup_point', 'P123');
        $storage->setDeliveryData('phone', '0400000000');

        self::assertSame(['pickup_point' => 'P123', 'phone' => '0400000000'], $storage->getAllDeliveryData());

        $storage->clearDeliveryData();

        self::assertSame([], $storage->getAllDeliveryData());
        self::assertNull($storage->getDeliveryData('pickup_point'));
        self::assertSame('kept', $session->get('unrelated'));
    }
}
