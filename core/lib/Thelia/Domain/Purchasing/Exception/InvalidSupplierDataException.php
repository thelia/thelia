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
 * A supplier, a contact, a closure or a link was given a value it cannot take. The
 * message names the field and is meant for the administrator.
 */
final class InvalidSupplierDataException extends \InvalidArgumentException
{
    public function __construct(
        string $message,
        private readonly string $field,
    ) {
        parent::__construct($message);
    }

    public function getField(): string
    {
        return $this->field;
    }
}
