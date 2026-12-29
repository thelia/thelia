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

namespace Thelia\Domain\Pricing\Rule\Exception;

use Thelia\Domain\Shared\Translation\RefusalMessage;

/**
 * A rule definition the shop refuses to store. The message is meant for the
 * merchant who typed it.
 */
class InvalidCatalogPriceRuleException extends \InvalidArgumentException
{
    /**
     * @param array<string, scalar|null> $parameters the values of the placeholders of the message
     */
    public function __construct(string $message = '', int $code = 0, ?\Throwable $previous = null, array $parameters = [])
    {
        parent::__construct(RefusalMessage::translate($message, $parameters), $code, $previous);
    }
}
