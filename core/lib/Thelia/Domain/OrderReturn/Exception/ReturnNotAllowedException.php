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

namespace Thelia\Domain\OrderReturn\Exception;

use Thelia\Domain\Shared\Translation\RefusalMessage;

/**
 * Thrown when a return, or one of its lines, breaks an eligibility rule: the
 * order does not belong to the customer, the product is not returnable, or the
 * requested quantity exceeds what is still returnable.
 *
 * The customer and the merchant read its message: it is worded in their language, from the
 * English text given here, a key of the core catalog.
 */
class ReturnNotAllowedException extends \RuntimeException
{
    /**
     * @param array<string, scalar|null> $parameters the values of the placeholders of the message
     */
    public function __construct(string $message = '', int $code = 0, ?\Throwable $previous = null, array $parameters = [])
    {
        parent::__construct(RefusalMessage::translate($message, $parameters), $code, $previous);
    }
}
