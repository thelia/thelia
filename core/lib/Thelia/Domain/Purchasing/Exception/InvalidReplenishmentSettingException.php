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
 * A replenishment duration was given a number of days it cannot take. The message names the
 * setting and is meant for the administrator.
 */
final class InvalidReplenishmentSettingException extends \InvalidArgumentException
{
    public function __construct(
        string $message,
        private readonly string $setting,
    ) {
        parent::__construct($message);
    }

    public function getSetting(): string
    {
        return $this->setting;
    }
}
