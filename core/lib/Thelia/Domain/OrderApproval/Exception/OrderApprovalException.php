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

namespace Thelia\Domain\OrderApproval\Exception;

use Thelia\Core\Translation\Translator;

/**
 * A refusal on an order approval request, with a message the buyer, the approver or the
 * administrator can read, and a stable code a theme or a client branches on.
 */
abstract class OrderApprovalException extends \RuntimeException
{
    /**
     * @param array<string, scalar|null> $parameters
     */
    public function __construct(string $message, array $parameters = [], ?\Throwable $previous = null)
    {
        parent::__construct(Translator::getInstance()->trans($message, $parameters), 0, $previous);
    }

    abstract public function errorCode(): string;
}
