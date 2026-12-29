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

namespace Thelia\Domain\OrderReturn\Service;

use Propel\Runtime\Connection\ConnectionInterface;
use Thelia\Domain\OrderReturn\Exception\ReturnNotAllowedException;
use Thelia\Model\Customer;
use Thelia\Model\Lang;
use Thelia\Model\Order;
use Thelia\Model\OrderProduct;
use Thelia\Model\OrderProductQuery;
use Thelia\Model\OrderReturn;
use Thelia\Model\OrderReturnLine;
use Thelia\Model\OrderReturnReason;
use Thelia\Model\OrderReturnReasonI18nQuery;
use Thelia\Model\OrderReturnStatus;
use Thelia\Model\OrderReturnStatusQuery;

/**
 * The rules that decide what a return being opened is worth and whether it may
 * be opened at all, with no opinion on who writes the row.
 *
 * There are two ways into a return - the API, which hydrates a resource the
 * bridge then persists, and the ORDER_RETURN_CREATE event, which writes the
 * Propel model - and they must not each hold their own copy of the rules. What
 * they share is here; what differs is only where the computed values are set.
 *
 * Meant to be called inside the transaction that writes the return, opened by
 * OrderReturnWriteTransaction::run(): it locks the order and every order
 * product line it checks, and a lock outside a transaction is released as soon
 * as it is taken.
 */
final readonly class OrderReturnComposer
{
    public function __construct(
        private ReturnEligibilityChecker $eligibility,
        private RefundAmountCalculator $refundCalculator,
    ) {
    }

    /**
     * The status a return is opened in.
     */
    public function initialStatusId(): ?int
    {
        return OrderReturnStatusQuery::create()->findIdByCode(OrderReturnStatus::CODE_REQUESTED);
    }

    /**
     * Assert every requested line and return what each is worth, in the order
     * they were given.
     *
     * The eligibility gate reads what other returns hold from the database,
     * where the lines of the request being checked are not written yet: without
     * the running total, one ordered unit split over ten lines passes the gate
     * ten times and comes back ten times.
     *
     * @param list<array{order_product: OrderProduct, quantity: float}> $lines
     *
     * @return list<float>
     *
     * @throws ReturnNotAllowedException
     */
    public function priceRequestedLines(Order $order, Customer $customer, array $lines): array
    {
        return $this->priceRequestedReturn($order, $customer, $lines)['lines'];
    }

    /**
     * Assert every requested line and return what each is worth, in the order
     * they were given, and what the return refunds for them, the postage left
     * out: the refunds of all the returns of an order product never add up to
     * more than it cost (RefundAmountCalculator::cappedRefunds()).
     *
     * @param list<array{order_product: OrderProduct, quantity: float}> $lines
     *
     * @return array{lines: list<float>, total: float}
     *
     * @throws ReturnNotAllowedException
     */
    public function priceRequestedReturn(Order $order, Customer $customer, array $lines): array
    {
        // Every line is locked before any is checked, in the one order every
        // path takes them in. Inside OrderReturnWriteTransaction::run(), which
        // locked them already, this costs nothing.
        $this->eligibility->lockLines($order, array_column($lines, 'order_product'));

        $claimedByOrderProduct = [];

        foreach ($lines as $line) {
            $orderProduct = $line['order_product'];
            $orderProductId = (int) $orderProduct->getId();
            $claimed = ($claimedByOrderProduct[$orderProductId] ?? 0.0) + $line['quantity'];

            $this->eligibility->assertReturnable($order, $customer, $orderProduct, $claimed);

            $claimedByOrderProduct[$orderProductId] = $claimed;
        }

        return $this->refundCalculator->cappedRefunds($order, $lines, $this->refundHeldElsewhere($lines, null), $this->orderRefundLeft($order, null));
    }

    /**
     * Price again the lines of a written return - on the received quantities
     * at the reception, on the requested ones otherwise - and return what the
     * return refunds, the postage included. The amount of each line is set on
     * it, for the caller to save: what a line refunds is what the next return
     * on the same order product is capped by.
     *
     * Meant to be called with the lines of the return locked, as every return
     * write holds them.
     */
    public function repriceReturn(OrderReturn $return, bool $useReceivedQuantity, ?ConnectionInterface $connection = null): float
    {
        $priced = $this->priceWrittenReturn($return, $useReceivedQuantity, $connection);

        foreach ($priced['return_lines'] as $index => $returnLine) {
            $returnLine->setRefundAmount(number_format($priced['lines'][$index], 6, '.', ''));
        }

        return $priced['total'];
    }

    /**
     * What a written return refunds, the postage included, on the received
     * quantities or on the requested ones. The figure to show: it is capped as
     * repriceReturn() caps it, and nothing is changed on the return.
     */
    public function refundOf(OrderReturn $return, bool $useReceivedQuantity = false): float
    {
        return $this->priceWrittenReturn($return, $useReceivedQuantity)['total'];
    }

    /**
     * @return array{return_lines: list<OrderReturnLine>, lines: list<float>, total: float}
     */
    private function priceWrittenReturn(OrderReturn $return, bool $useReceivedQuantity, ?ConnectionInterface $connection = null): array
    {
        $returnLines = [];
        $lines = [];

        foreach ($return->getOrderReturnLines(null, $connection) as $returnLine) {
            $orderProduct = $returnLine->getOrderProduct($connection);

            if (!$orderProduct instanceof OrderProduct) {
                continue;
            }

            $returnLines[] = $returnLine;
            $lines[] = [
                'order_product' => $orderProduct,
                'quantity' => $useReceivedQuantity ? (float) $returnLine->getQuantityReceived() : (float) $returnLine->getQuantity(),
            ];
        }

        $order = $return->getOrder($connection);
        $priced = $this->refundCalculator->cappedRefunds(
            $order,
            $lines,
            $this->refundHeldElsewhere($lines, (int) $return->getId()),
            $this->orderRefundLeft($order, (int) $return->getId(), $connection),
        );

        $total = $priced['total'];

        if ($return->getIncludePostage()) {
            // Stored tax included, like the postage of a cart.
            $total += (float) $order->getPostage();
        }

        return ['return_lines' => $returnLines, 'lines' => $priced['lines'], 'total' => $total];
    }

    /**
     * What the returnable lines of the order still refund once the other open
     * returns are taken off, or null when the shop does not count the returns
     * cumulatively. The lines are added up before being rounded, as the order
     * charged them; a line that cannot be returned - a virtual product, a
     * service - is left out, or it would leave room for a cent nobody paid.
     */
    private function orderRefundLeft(Order $order, ?int $excludeReturnId, ?ConnectionInterface $connection = null): ?float
    {
        $held = $this->eligibility->linesRefundHeldByOtherReturns($order, $excludeReturnId);

        if (null === $held) {
            return null;
        }

        $returnableLines = [];

        foreach (OrderProductQuery::create()->filterByOrderId((int) $order->getId())->find($connection) as $orderProduct) {
            if ($this->eligibility->isProductReturnable($orderProduct)) {
                $returnableLines[] = ['order_product' => $orderProduct, 'quantity' => (float) $orderProduct->getQuantity()];
            }
        }

        return $this->refundCalculator->linesRefund($order, $returnableLines) - $held;
    }

    /**
     * @param list<array{order_product: OrderProduct, quantity: float}> $lines
     *
     * @return array<int, float>
     */
    private function refundHeldElsewhere(array $lines, ?int $excludeReturnId): array
    {
        $held = [];

        foreach ($lines as $line) {
            $orderProductId = (int) $line['order_product']->getId();

            if (\array_key_exists($orderProductId, $held)) {
                continue;
            }

            $refund = $this->eligibility->refundHeldByOtherReturns($line['order_product'], $excludeReturnId);

            if (null !== $refund) {
                $held[$orderProductId] = $refund;
            }
        }

        return $held;
    }

    /**
     * What carrying the postage back adds to the refund, once it is established
     * no other open return already carries it.
     *
     * @throws ReturnNotAllowedException
     */
    public function postageRefund(Order $order): float
    {
        $this->eligibility->assertPostageNotAlreadyReturned($order);

        // Stored tax included, like the postage of a cart.
        return (float) $order->getPostage();
    }

    /**
     * The wording of the reason as it is kept on the return.
     *
     * `reason_id` is set to NULL when the merchant deletes the reason, so this
     * snapshot is the only place the customer's answer survives: an empty one
     * loses it for good. A merchant who adds a reason without translating it
     * into every language of the shop must not produce returns with no reason,
     * so the wording is looked up in the language of the order, then in the
     * default language of the shop, then in whichever language the reason does
     * have - anything rather than nothing.
     */
    public function reasonTitleFor(OrderReturnReason $reason, Order $order): ?string
    {
        $locales = [$order->getLang()?->getLocale()];

        try {
            $locales[] = Lang::getDefaultLanguage()->getLocale();
        } catch (\RuntimeException) {
            // A shop with no default language is a broken install, not a reason
            // to lose the wording: the last fallback below still answers.
        }

        foreach (array_filter($locales) as $locale) {
            $title = $reason->setLocale($locale)->getTitle();

            if (null !== $title && '' !== trim($title)) {
                return $title;
            }
        }

        foreach (OrderReturnReasonI18nQuery::create()->filterById($reason->getId())->orderByLocale()->find() as $translation) {
            $title = $translation->getTitle();

            if (null !== $title && '' !== trim($title)) {
                return $title;
            }
        }

        return null;
    }
}
