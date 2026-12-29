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

namespace Thelia\Domain\Purchasing\SupplierOrder\Exception;

use Thelia\Domain\Shared\Contract\RefusalReasonInterface;

/**
 * The purchase order could not be e-mailed: the order is left as it was, nothing marked as sent.
 */
final class SupplierOrderNotSentException extends \RuntimeException implements RefusalReasonInterface
{
    public const string NO_ADDRESS = 'no_address';
    public const string NO_SHOP_ADDRESS = 'no_shop_address';
    public const string INVALID_ADDRESS = 'invalid_address';
    public const string DOCUMENT_NOT_RENDERED = 'document_not_rendered';
    public const string MAIL_FAILED = 'mail_failed';

    private function __construct(private readonly string $reason, string $message, ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }

    public static function noAddress(): self
    {
        return new self(self::NO_ADDRESS, 'The supplier has no address to send its orders to.');
    }

    public static function noShopAddress(): self
    {
        return new self(self::NO_SHOP_ADDRESS, 'The shop has no e-mail address to send the order from (store_email).');
    }

    public static function invalidAddress(string $address): self
    {
        return new self(self::INVALID_ADDRESS, \sprintf('"%s" is not an e-mail address the order can be sent to.', $address));
    }

    public static function documentNotRendered(?\Throwable $previous = null): self
    {
        return new self(self::DOCUMENT_NOT_RENDERED, 'The purchase order document could not be rendered: the active PDF template has no supplier_order template.', $previous);
    }

    public static function mailFailed(\Throwable $previous): self
    {
        // What the mail server answered names its host and its account: it stays in the log.
        return new self(self::MAIL_FAILED, 'The purchase order could not be e-mailed.', $previous);
    }

    public function getReason(): string
    {
        return $this->reason;
    }

    public function reason(): string
    {
        return $this->reason;
    }
}
