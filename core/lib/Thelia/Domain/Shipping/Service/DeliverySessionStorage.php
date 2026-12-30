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

namespace Thelia\Domain\Shipping\Service;

use Thelia\Core\HttpFoundation\Session\Session;

final readonly class DeliverySessionStorage
{
    public const string SESSION_PREFIX = 'thelia.delivery.';

    public function __construct(private Session $session)
    {
    }

    public function setDeliveryData(string $key, mixed $value): void
    {
        $this->session->set(self::SESSION_PREFIX.$key, $value);
    }

    public function getDeliveryData(string $key, mixed $default = null): mixed
    {
        return $this->session->get(self::SESSION_PREFIX.$key, $default);
    }

    public function getAllDeliveryData(): array
    {
        $deliveryData = [];

        foreach ($this->session->all() as $key => $value) {
            if (str_starts_with((string) $key, self::SESSION_PREFIX)) {
                $deliveryData[substr((string) $key, \strlen(self::SESSION_PREFIX))] = $value;
            }
        }

        return $deliveryData;
    }

    public function clearDeliveryData(): void
    {
        foreach (array_keys($this->getAllDeliveryData()) as $key) {
            $this->session->remove(self::SESSION_PREFIX.$key);
        }
    }
}
