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

namespace Thelia\Tests\Unit\Api\Resource;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Serializer\Mapping\Factory\ClassMetadataFactory;
use Symfony\Component\Serializer\Mapping\Loader\AttributeLoader;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Serializer;
use Thelia\Api\Resource\DeliveryPickupLocation;
use Thelia\Api\Resource\PickupLocationAddress;

/**
 * The distance of a pickup point to the searched address is optional: a carrier that does not give it leaves it null.
 */
final class DeliveryPickupLocationTest extends TestCase
{
    public function testTheDistanceIsSerializedWhenSet(): void
    {
        $data = $this->normalize($this->location()->setDistance(1250));

        self::assertSame(1250, $data['distance']);
    }

    public function testTheDistanceIsNullWhenTheCarrierDoesNotGiveIt(): void
    {
        $location = $this->location();

        self::assertNull($location->getDistance());
        $data = $this->normalize($location);

        self::assertArrayHasKey('distance', $data);
        self::assertNull($data['distance']);
    }

    public function testTheDistanceSetterIsFluentAndAcceptsNull(): void
    {
        $location = $this->location();

        self::assertSame($location, $location->setDistance(300));
        self::assertSame(300, $location->getDistance());
        self::assertNull($location->setDistance(null)->getDistance());
    }

    private function location(): DeliveryPickupLocation
    {
        return (new DeliveryPickupLocation())
            ->setId('123456')
            ->setAddress(new PickupLocationAddress());
    }

    /**
     * @return array<string, mixed>
     */
    private function normalize(DeliveryPickupLocation $location): array
    {
        $serializer = new Serializer([new ObjectNormalizer(new ClassMetadataFactory(new AttributeLoader()))]);

        return $serializer->normalize($location, null, ['groups' => [DeliveryPickupLocation::GROUP_FRONT_READ]]);
    }
}
