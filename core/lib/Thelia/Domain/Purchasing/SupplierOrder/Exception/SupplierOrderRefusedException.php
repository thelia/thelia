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

use Thelia\Domain\Catalog\Quantity\QuantityRefusedException;
use Thelia\Domain\Catalog\Quantity\UnreadableQuantityException;
use Thelia\Domain\Purchasing\Enum\SupplierOrderState;
use Thelia\Domain\Shared\Contract\RefusalReasonInterface;

/**
 * A change of a supplier order that its state, or its lines, do not allow. The reason is a stable
 * code the back office and the API translate; the message is for the logs.
 */
final class SupplierOrderRefusedException extends \DomainException implements RefusalReasonInterface
{
    public const string NOT_FOUND = 'not_found';
    public const string SUPPLIER_NOT_FOUND = 'supplier_not_found';
    public const string TRANSITION_REFUSED = 'transition_refused';
    public const string NOT_EDITABLE = 'not_editable';
    public const string LINE_NOT_FOUND = 'line_not_found';
    public const string SALE_ELEMENT_NOT_FOUND = 'sale_element_not_found';
    public const string INVALID_QUANTITY = 'invalid_quantity';
    public const string TOO_MANY_DECIMALS = 'too_many_decimals';
    public const string INVALID_PRICE = 'invalid_price';
    public const string LINE_RECEIVED = 'line_received';
    public const string NOTHING_TO_RECEIVE = 'nothing_to_receive';
    public const string SALE_ELEMENT_DELETED = 'sale_element_deleted';
    public const string NO_RECEPTION = 'no_reception';
    public const string EMPTY_ORDER = 'empty_order';
    public const string RECEPTION_CHANGED = 'reception_changed';
    public const string ALREADY_SENT = 'already_sent';
    public const string NOT_ORDERED_FROM = 'not_ordered_from';
    public const string BUNDLE_NOT_ORDERED = 'bundle_not_ordered';

    private function __construct(private readonly string $reason, string $message, ?\Throwable $previous = null)
    {
        parent::__construct($message, previous: $previous);
    }

    public static function notFound(int $supplierOrderId): self
    {
        return new self(self::NOT_FOUND, \sprintf('Supplier order %d does not exist.', $supplierOrderId));
    }

    public static function supplierNotFound(int $supplierId): self
    {
        return new self(self::SUPPLIER_NOT_FOUND, \sprintf('Supplier %d does not exist.', $supplierId));
    }

    public static function transitionRefused(SupplierOrderState $from, SupplierOrderState $to): self
    {
        return new self(self::TRANSITION_REFUSED, \sprintf('A supplier order cannot go from %s to %s.', $from->value, $to->value));
    }

    public static function notEditable(SupplierOrderState $state): self
    {
        return new self(self::NOT_EDITABLE, \sprintf('A supplier order in state %s cannot be changed.', $state->value));
    }

    public static function lineNotFound(int $lineId): self
    {
        return new self(self::LINE_NOT_FOUND, \sprintf('Supplier order line %d does not exist on this order.', $lineId));
    }

    public static function saleElementNotFound(int $productSaleElementsId): self
    {
        return new self(self::SALE_ELEMENT_NOT_FOUND, \sprintf('Product sale element %d does not exist.', $productSaleElementsId));
    }

    public static function invalidQuantity(float $quantity): self
    {
        return new self(self::INVALID_QUANTITY, \sprintf('A quantity must be a finite number above zero, %s given.', $quantity));
    }

    /** 2.5 of a combination sold by the piece: the message is the one the product sheet gives. */
    public static function quantityDoesNotFit(QuantityRefusedException|UnreadableQuantityException $refusal, ?string $reference = null): self
    {
        return new self(self::TOO_MANY_DECIMALS, (null === $reference ? '' : $reference.': ').$refusal->getMessage(), $refusal);
    }

    public static function invalidPrice(string $price): self
    {
        return new self(self::INVALID_PRICE, \sprintf('A unit price must be a decimal of zero or more, "%s" given.', $price));
    }

    public static function lineReceived(int $lineId): self
    {
        return new self(self::LINE_RECEIVED, \sprintf('Supplier order line %d was received and cannot be removed or lowered under what was received.', $lineId));
    }

    public static function nothingToReceive(int $supplierOrderId): self
    {
        return new self(self::NOTHING_TO_RECEIVE, \sprintf('Supplier order %d has nothing left to receive.', $supplierOrderId));
    }

    public static function saleElementDeleted(int $lineId): self
    {
        return new self(self::SALE_ELEMENT_DELETED, \sprintf('The product sale element of supplier order line %d was deleted: the line cannot be received.', $lineId));
    }

    public static function noReception(int $supplierOrderId): self
    {
        return new self(self::NO_RECEPTION, \sprintf('Supplier order %d has no reception to cancel.', $supplierOrderId));
    }

    public static function emptyOrder(int $supplierOrderId): self
    {
        return new self(self::EMPTY_ORDER, \sprintf('Supplier order %d has no line.', $supplierOrderId));
    }

    public static function receptionChanged(int $lineId): self
    {
        return new self(self::RECEPTION_CHANGED, \sprintf('Supplier order line %d was received meanwhile: what was entered was read before, nothing is received.', $lineId));
    }

    public static function alreadySent(int $supplierOrderId): self
    {
        return new self(self::ALREADY_SENT, \sprintf('Supplier order %d was sent and has not changed since.', $supplierOrderId));
    }

    public static function notOrderedFrom(int $supplierId, int $productSaleElementsId): self
    {
        return new self(self::NOT_ORDERED_FROM, \sprintf('Product sale element %d is not replenished from supplier %d: the supplier is not linked to it, inactive, or not ordered from again, or the article is not replenished.', $productSaleElementsId, $supplierId));
    }

    /** The stock of a bundle is the one of its components: goods received on it would never be sold. */
    public static function bundleNotOrdered(string $reference): self
    {
        return new self(self::BUNDLE_NOT_ORDERED, \sprintf('"%s" is a bundle: its components are ordered from the supplier, not the bundle.', $reference));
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
