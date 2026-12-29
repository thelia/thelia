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

namespace Thelia\Domain\Company\Exception;

use Thelia\Domain\Shared\Contract\RefusalReasonInterface;
use Thelia\Domain\Shared\Translation\RefusalMessage;

/**
 * A company operation the shop refuses, its message in the language of its reader when the
 * English text given here is a key of the core catalog.
 */
class CompanyException extends \RuntimeException implements RefusalReasonInterface
{
    /**
     * @param array<string, scalar|null> $parameters the values of the placeholders of the message
     */
    public function __construct(string $message = '', int $code = 0, ?\Throwable $previous = null, array $parameters = [])
    {
        parent::__construct(RefusalMessage::translate($message, $parameters), $code, $previous);
    }

    /** The name of the class: "company_has_orders" for CompanyHasOrdersException. */
    public function reason(): string
    {
        $name = preg_replace('/Exception$/', '', (new \ReflectionClass($this))->getShortName());

        return strtolower((string) preg_replace('/(?<!^)[A-Z]/', '_$0', (string) $name));
    }
}
