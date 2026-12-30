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

use Thelia\Core\File\HiddenDocument;
use Thelia\Core\HttpFoundation\RequestSecretMasker;
use Thelia\Domain\Order\Enum\OrderHistoryActorType;
use Thelia\Domain\OrderReturn\Service\RefundAmountCalculator;
use Thelia\Domain\Payment\Enum\PaymentTransactionState;
use Thelia\Domain\Payment\Enum\PaymentTransactionType;
use Thelia\Domain\Payment\Service\PaymentRefundService;
use Thelia\Model\Map\OrderPaymentPartTableMap;
use Thelia\Model\Map\OrderPaymentTransactionTableMap;
use Thelia\Model\Map\OrderProductTableMap;
use Thelia\Model\Map\OrderProductTaxTableMap;
use Thelia\Model\Map\OrderReturnLineTableMap;
use Thelia\Model\Map\OrderReturnTableMap;
use Thelia\Model\Map\OrderTableMap;
use Thelia\Model\OrderPaymentPartQuery;
use Thelia\Model\OrderPaymentTransaction;
use Thelia\Model\OrderProductQuery;
use Thelia\Model\OrderQuery;
use Thelia\Model\OrderReturnQuery;
use Thelia\Module\InstantPaymentModuleInterface;
use Thelia\Tools\TerminalText;

$pdo = $database->getConnection();

// `admin_log`.`request` keeps the request behind each entry. The forms that carry a
// password, a key or a token used to be written there as they were sent: the entries
// written before are masked the way the new ones are.
//
// A masked entry stays as it is, so replaying this script changes nothing. Read by the
// primary key and a few at a time: the table may hold several hundred thousand rows.

$read = $pdo->prepare('SELECT `id`, `request` FROM `admin_log` WHERE `id` > :id AND `request` IS NOT NULL ORDER BY `id` LIMIT 200');
$write = $pdo->prepare('UPDATE `admin_log` SET `request` = :request WHERE `id` = :id');
$lastId = 0;

do {
    $read->execute(['id' => $lastId]);
    $entries = $read->fetchAll(PDO::FETCH_ASSOC);

    foreach ($entries as $entry) {
        $lastId = (int) $entry['id'];
        $masked = RequestSecretMasker::mask((string) $entry['request']);

        if ($masked !== $entry['request']) {
            $write->execute(['request' => $masked, 'id' => $lastId]);
        }
    }
} while ($entries !== []);

// The public document cache holds the copies of the shown documents alone: the copies of the
// hidden ones, and those of the files replaced since, are removed. The others stay, their
// addresses are in pages, mails and search engines. Replaying this script changes nothing.
//
// A copy that cannot be removed does not stop the update: the shop is told which one it is.
// Nothing is removed from a public folder that is also where the documents are stored.

try {
    $messages = HiddenDocument::withdrawEveryUnusedCopy();
} catch (Throwable $throwable) {
    $messages = [sprintf('The public copies of hidden or replaced documents could not be checked (%s). Look for them in the document cache directory.', $throwable->getMessage())];
}

foreach ($messages as $message) {
    $this->setMessage($message, 'warning');
}

// The payment journal came with 3.4.0, and refunds read it to know what an order collected.
// Orders paid before it have none: each paid, processing or sent order without a journal
// gets the capture it was paid with, what its provider charged under the reference the provider gave it.
// Refunded and cancelled orders are left alone: what they collected was given back, or
// never taken.
//
// The provider charged the total Order computes, with the rounding of the order, or the primary
// part of an order paid with several means (3.3.0): the gift cards paid the others, and nothing is
// left to a provider when the primary part is one of them. No capture is added to an order that
// already has a line, so replaying this script changes nothing.
//
// An order flagged `outstanding` is left alone: the flag comes with 3.5.0, so only a replay meets one,
// and it ships before its customer pays. Its capture is written once it is settled.

// What the provider of an order paid with several means charged: its part, or nothing when the
// primary part is a gift card too. Null for an order with no part.
$chargedByTheProvider = static function (int $orderId): ?string {
    $primaryPart = OrderPaymentPartQuery::create()->filterByOrderId($orderId)->filterByIsPrimary(1)->findOne();

    if ($primaryPart === null) {
        return null;
    }

    return is_a((string) $primaryPart->getPaymentModule()?->getFullNamespace(), InstantPaymentModuleInterface::class, true)
        ? '0'
        : (string) $primaryPart->getAmount();
};

// Until 3.5.0 the capture of an order paid with gift cards, in part or in full, was written for the
// whole total. The one capture of such an order, when it adds up to all its parts, goes down to what the
// provider charged, unless more than that was already given back.
$wholeCaptures = $pdo->query("SELECT capture.`id`, capture.`order_id`
    FROM `order_payment_transaction` AS capture
    INNER JOIN `order` AS o ON o.`id` = capture.`order_id` AND o.`outstanding` = 0
    INNER JOIN (SELECT `order_id`, SUM(`amount`) AS `total` FROM `order_payment_part` GROUP BY `order_id`) AS parts ON parts.`order_id` = capture.`order_id`
    WHERE capture.`type` = 'capture' AND capture.`state` = 'succeeded'
      AND ABS(capture.`amount` - parts.`total`) < 0.01
      AND NOT EXISTS (SELECT 1 FROM `order_payment_transaction` AS other
          WHERE other.`order_id` = capture.`order_id` AND other.`id` <> capture.`id` AND other.`type` IN ('authorization', 'capture'))")->fetchAll(PDO::FETCH_ASSOC);

$givenBack = $pdo->prepare("SELECT COALESCE(SUM(`amount`), 0) FROM `order_payment_transaction` WHERE `order_id` = ? AND `type` = 'refund' AND `state` <> 'failed'");
$bringDown = $pdo->prepare('UPDATE `order_payment_transaction` SET `amount` = ? WHERE `id` = ?');

foreach ($wholeCaptures as $capture) {
    $charged = $chargedByTheProvider((int) $capture['order_id']);
    $givenBack->execute([$capture['order_id']]);

    if ($charged !== null && (float) $charged >= (float) $givenBack->fetchColumn()) {
        $bringDown->execute([$charged, $capture['id']]);
    }

    OrderPaymentPartTableMap::clearInstancePool();
}

// A status is read for what it stands for, as Order::isPaid(false) reads it: a custom status
// declaring itself equivalent to paid, processing or sent (partially_shipped, a merchant's own)
// collected the money too. A protected status stands for itself.
$paidStatusIds = array_map(
    'intval',
    $pdo->query("SELECT `id` FROM `order_status`
        WHERE (CASE WHEN `protected_status` = 1 THEN `code` ELSE COALESCE(NULLIF(`equivalent_code`, ''), `code`) END) IN ('paid', 'processing', 'sent')")->fetchAll(PDO::FETCH_COLUMN),
);

if ($paidStatusIds === []) {
    return;
}

$lastOrderId = 0;

do {
    $orderIds = array_map('intval', $pdo->query(sprintf(
        'SELECT o.`id` FROM `order` o
          WHERE o.`status_id` IN (%s) AND o.`id` > %d
            AND o.`outstanding` = 0
            AND NOT EXISTS (SELECT 1 FROM `order_payment_transaction` t WHERE t.`order_id` = o.`id`)
          ORDER BY o.`id` LIMIT 200',
        implode(', ', $paidStatusIds),
        $lastOrderId,
    ))->fetchAll(PDO::FETCH_COLUMN));

    foreach ($orderIds as $orderId) {
        $lastOrderId = $orderId;
        $order = OrderQuery::create()->findPk($orderId);

        if ($order === null) {
            continue;
        }

        $amount = (string) $order->getTotalAmount();
        $charged = $chargedByTheProvider($orderId);

        if ($charged !== null) {
            $amount = $charged;
        }

        // Both columns hold 100 characters: the reference fits as it is. One carrying a line break
        // or a character that hides text is left out, as the journal refuses it from a module: the
        // line is written without it.
        $reference = trim((string) $order->getTransactionRef());
        $reference = $reference === '' || TerminalText::singleLine($reference) !== $reference ? null : $reference;

        (new OrderPaymentTransaction())
            ->setOrderId($orderId)
            ->setType(PaymentTransactionType::CAPTURE->value)
            ->setState(PaymentTransactionState::SUCCEEDED->value)
            ->setAmount($amount)
            ->setCurrencyId((int) $order->getCurrencyId())
            ->setPspReference($reference)
            ->setPaymentModuleId($order->getPaymentModuleId())
            ->setActorType(OrderHistoryActorType::SYSTEM->value)
            ->setActorLabel('Thelia 3.5.0 update')
            ->setCreatedAt($order->getInvoiceDate() ?? $order->getCreatedAt())
            ->save();
    }

    // The rows of a batch are not read again: kept, they would fill the memory on a long history.
    OrderTableMap::clearInstancePool();
    OrderPaymentPartTableMap::clearInstancePool();
    OrderPaymentTransactionTableMap::clearInstancePool();
} while ($orderIds !== []);

// A return settled before 3.5.0 gave its money back without a line in the journal, which knew no
// refund made by the merchant: the order would be refundable in full again. Each of them gets its
// refund, never more than what is left of what was captured. A return settled by an exchange gave
// nothing back, and an order whose module already wrote a refund tells its own story.
$settledReturns = $pdo->query(sprintf(
    "SELECT r.`id`, r.`ref`, r.`order_id`, r.`refund_amount`, r.`updated_at`, o.`currency_id`, o.`payment_module_id`
       FROM `order_return` r
      INNER JOIN `order` o ON o.`id` = r.`order_id` AND o.`outstanding` = 0 AND o.`status_id` IN (%s)
      INNER JOIN `order_return_status` s ON s.`id` = r.`status_id`
      WHERE (CASE WHEN s.`protected_status` = 1 THEN s.`code` ELSE COALESCE(NULLIF(s.`equivalent_code`, ''), s.`code`) END) = 'settled'
        AND COALESCE(r.`expected_resolution`, '') <> 'exchange'
        AND r.`refund_amount` > 0
        AND NOT EXISTS (SELECT 1 FROM `order_payment_transaction` t
            WHERE t.`order_id` = r.`order_id` AND t.`type` = 'refund' AND t.`state` <> 'failed' AND (t.`psp_reference` IS NULL OR t.`psp_reference` NOT LIKE 'return-%%'))
        AND NOT EXISTS (SELECT 1 FROM `order_payment_transaction` t
            WHERE t.`order_id` = r.`order_id` AND t.`type` = 'refund' AND t.`psp_reference` = CONCAT('return-', r.`id`))
      ORDER BY r.`id`",
    implode(', ', $paidStatusIds),
))->fetchAll(PDO::FETCH_ASSOC);

$leftOf = $pdo->prepare("SELECT MAX(CASE WHEN `type` = 'capture' THEN `id` END) AS `capture_id`, SUM(CASE WHEN `type` = 'capture' THEN `amount` ELSE -`amount` END) AS `amount`
    FROM `order_payment_transaction` WHERE `order_id` = ? AND `type` IN ('capture', 'refund') AND `state` = 'succeeded'");

foreach ($settledReturns as $return) {
    $leftOf->execute([$return['order_id']]);
    $left = $leftOf->fetch(PDO::FETCH_ASSOC);

    if ($left['capture_id'] === null || (float) $left['amount'] <= 0) {
        continue;
    }

    (new OrderPaymentTransaction())
        ->setOrderId((int) $return['order_id'])
        ->setType(PaymentTransactionType::REFUND->value)
        ->setState(PaymentTransactionState::SUCCEEDED->value)
        ->setAmount((float) $return['refund_amount'] < (float) $left['amount'] ? $return['refund_amount'] : $left['amount'])
        ->setCurrencyId((int) $return['currency_id'])
        ->setPspReference('return-'.$return['id'])
        ->setParentId((int) $left['capture_id'])
        ->setPaymentModuleId($return['payment_module_id'])
        ->setActorType(OrderHistoryActorType::SYSTEM->value)
        ->setActorLabel('Thelia 3.5.0 update')
        ->setErrorCode(PaymentRefundService::ERROR_CODE_OFFLINE)
        ->setErrorMessage(sprintf('Return %s, settled before the update.', $return['ref'] ?? '#'.$return['id']))
        ->setCreatedAt($return['updated_at'])
        ->save();

    OrderPaymentTransactionTableMap::clearInstancePool();
}

// Before 3.5.0 a line of a return kept the refund of the quantity first asked for, once the merchant
// had lowered it or received less. The other returns of the same article are now capped by what
// this line holds: it goes down to what its quantity is worth. A whole article returned holds its
// price, a refused or expired return holds nothing. The total of a return still to be received follows its
// lines; a reception already counted it again.
$calculator = new RefundAmountCalculator();
$setLineRefund = $pdo->prepare('UPDATE `order_return_line` SET `refund_amount` = ? WHERE `id` = ?');
$setReturnRefund = $pdo->prepare('UPDATE `order_return` SET `refund_amount` = ? WHERE `id` = ? AND `refund_amount` > ?');
$lastLineId = 0;

do {
    $lines = $pdo->query(sprintf(
        "SELECT held.* FROM (
            SELECT l.`id`, l.`order_return_id`, l.`order_product_id`, l.`refund_amount`, op.`quantity` AS `ordered`,
                   (CASE WHEN s.`protected_status` = 1 THEN s.`code` ELSE COALESCE(NULLIF(s.`equivalent_code`, ''), s.`code`) END) AS `status_code`,
                   (CASE WHEN (CASE WHEN s.`protected_status` = 1 THEN s.`code` ELSE COALESCE(NULLIF(s.`equivalent_code`, ''), s.`code`) END) IN ('received', 'settled')
                         THEN COALESCE(l.`quantity_received`, 0) ELSE l.`quantity` END) AS `returned`
              FROM `order_return_line` l
             INNER JOIN `order_return` r ON r.`id` = l.`order_return_id`
             INNER JOIN `order_return_status` s ON s.`id` = r.`status_id`
             INNER JOIN `order_product` op ON op.`id` = l.`order_product_id`
             WHERE l.`id` > %d AND l.`refund_amount` > 0
        ) AS held
        WHERE held.`status_code` NOT IN ('refused', 'expired') AND held.`returned` < held.`ordered`
        ORDER BY held.`id` LIMIT 200",
        $lastLineId,
    ))->fetchAll(PDO::FETCH_ASSOC);

    foreach ($lines as $line) {
        $lastLineId = (int) $line['id'];
        $orderProduct = OrderProductQuery::create()->findPk($line['order_product_id']);

        if ($orderProduct === null) {
            continue;
        }

        $worth = $calculator->lineRefundForProduct($orderProduct, (float) $line['returned']);

        // A cent of rounding is no change of quantity.
        if ((float) $line['refund_amount'] - $worth > 0.01) {
            $setLineRefund->execute([number_format($worth, 6, '.', ''), $line['id']]);

            if (!in_array($line['status_code'], ['received', 'settled'], true)) {
                $return = OrderReturnQuery::create()->findPk($line['order_return_id']);
                $total = number_format($return === null ? 0 : $calculator->compute($return), 6, '.', '');
                $setReturnRefund->execute([$total, $line['order_return_id'], $total]);
            }
        }
    }

    OrderReturnTableMap::clearInstancePool();
    OrderReturnLineTableMap::clearInstancePool();
    OrderTableMap::clearInstancePool();
    OrderProductTableMap::clearInstancePool();
    OrderProductTaxTableMap::clearInstancePool();
} while ($lines !== []);
