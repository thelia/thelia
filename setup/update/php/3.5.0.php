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

use Thelia\Core\HttpFoundation\RequestSecretMasker;
use Thelia\Domain\Order\Enum\OrderHistoryActorType;
use Thelia\Domain\Payment\Enum\PaymentTransactionState;
use Thelia\Domain\Payment\Enum\PaymentTransactionType;
use Thelia\Model\Map\OrderPaymentPartTableMap;
use Thelia\Model\Map\OrderPaymentTransactionTableMap;
use Thelia\Model\Map\OrderTableMap;
use Thelia\Model\OrderPaymentPartQuery;
use Thelia\Model\OrderPaymentTransaction;
use Thelia\Model\OrderQuery;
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

// The payment journal came with 3.4.0, and refunds read it to know what an order collected.
// Orders paid before it have none: each paid, processing or sent order without a journal
// gets the capture it was paid with, what its provider charged under the reference the provider gave it.
// Refunded and cancelled orders are left alone: what they collected was given back, or
// never taken.
//
// The provider charged the total Order computes, with the rounding of the order, or the primary
// part of an order paid with several means (3.3.0): the gift cards paid the others, and nothing is
// left to a provider when the primary part is one of them. Orders that already
// have a line are skipped, so replaying this script changes nothing.
//
// An order flagged `outstanding` is left alone: the flag comes with 3.5.0, so only a replay meets one,
// and it ships before its customer pays. Its capture is written once it is settled.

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
        $primaryPart = OrderPaymentPartQuery::create()->filterByOrderId($orderId)->filterByIsPrimary(1)->findOne();

        if ($primaryPart !== null) {
            $isInstant = is_a((string) $primaryPart->getPaymentModule()?->getFullNamespace(), InstantPaymentModuleInterface::class, true);
            $amount = $isInstant ? '0' : (string) $primaryPart->getAmount();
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
