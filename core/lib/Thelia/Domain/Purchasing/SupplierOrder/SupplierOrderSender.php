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

namespace Thelia\Domain\Purchasing\SupplierOrder;

use Thelia\Domain\Purchasing\Enum\SupplierOrderState;
use Thelia\Domain\Purchasing\SupplierOrder\Exception\SupplierOrderDocumentUnavailableException;
use Thelia\Domain\Purchasing\SupplierOrder\Exception\SupplierOrderNotSentException;
use Thelia\Domain\Purchasing\SupplierOrder\Exception\SupplierOrderRefusedException;
use Thelia\Log\Tlog;
use Thelia\Mailer\MailerFactory;
use Thelia\Model\ConfigQuery;
use Thelia\Model\SupplierOrder;
use Thelia\Model\SupplierOrderLineQuery;
use Thelia\Model\SupplierOrderQuery;
use Thelia\Model\SupplierQuery;

/**
 * E-mails the purchase order to the address the supplier takes its orders at, the PDF attached,
 * the shop in copy if it asks. The order is marked as sent and dated before the document is
 * written, in the same transaction: whatever fails leaves the order as it was.
 */
final readonly class SupplierOrderSender
{
    public const string MESSAGE_CODE = 'supplier_order';

    public function __construct(
        private SupplierOrderService $service,
        private SupplierOrderPdfService $pdfService,
        private SupplierOrderDocumentContext $context,
        private MailerFactory $mailer,
    ) {
    }

    /**
     * @param string|null  $customMessage the text the shop wrote for the supplier, sent as plain text
     * @param list<string> $copyTo        addresses put in copy, the shop's for instance
     * @param string       $locale        the language of the back office of the sender
     *
     * @throws SupplierOrderNotSentException
     * @throws SupplierOrderRefusedException
     */
    public function send(int $id, ?string $customMessage, array $copyTo, string $locale, ?int $adminId): SupplierOrder
    {
        $order = SupplierOrderQuery::create()->findPk($id) ?? throw SupplierOrderRefusedException::notFound($id);
        $state = SupplierOrderState::from((string) $order->getState());

        if (!$state->isOpen()) {
            throw SupplierOrderRefusedException::notEditable($state);
        }

        if (!SupplierOrderLineQuery::create()->filterBySupplierOrderId($id)->exists()) {
            throw SupplierOrderRefusedException::emptyOrder($id);
        }

        $supplier = SupplierQuery::create()->findPk($order->getSupplierId());
        $address = trim((string) $supplier?->getOrderEmail());

        if ('' === $address) {
            throw SupplierOrderNotSentException::noAddress();
        }

        $to = self::validAddress($address);
        $storeEmail = trim((string) ConfigQuery::getStoreEmail());

        if ('' === $storeEmail) {
            throw SupplierOrderNotSentException::noShopAddress();
        }

        $copies = [];

        foreach ($copyTo as $copy) {
            $copy = trim($copy);

            if ('' !== $copy) {
                $copies[self::validAddress($copy)] = $copy;
            }
        }

        $customMessage = null === $customMessage ? null : trim(str_replace("\r\n", "\n", $customMessage));
        $customMessage = '' === $customMessage ? null : $customMessage;

        // The order is held and dated first, in the transaction that marks it as sent: the supplier
        // reads its state, the day it was sent and the date of every line. A document or an e-mail
        // that fails takes all of it back.
        return $this->service->markSent(
            $id,
            new \DateTimeImmutable(),
            true,
            $customMessage,
            function (SupplierOrder $order) use ($locale, $customMessage, $storeEmail, $to, $supplier, $copies): void {
                // The e-mail is written before the document: an e-mail takes the theme the
                // template engine was last given when it has one, and the document gives it
                // the PDF theme, which has a supplier_order template too.
                try {
                    $email = $this->mailer->createEmailMessage(
                        self::MESSAGE_CODE,
                        [$storeEmail => (string) ConfigQuery::getStoreName()],
                        [$to => (string) $supplier?->getName()],
                        $this->context->build($order, $locale, $customMessage),
                        $locale,
                        $copies,
                        [],
                        [$storeEmail => (string) ConfigQuery::getStoreName()],
                    );
                } catch (\Throwable $exception) {
                    throw self::mailFailed($order, $exception);
                }

                try {
                    $pdf = $this->pdfService->render($order, $locale);
                } catch (SupplierOrderDocumentUnavailableException $exception) {
                    throw SupplierOrderNotSentException::documentNotRendered($exception);
                }

                try {
                    $email->attach($pdf, $order->getRef().'.pdf', 'application/pdf');
                    $this->mailer->sendNow($email);
                } catch (\Throwable $exception) {
                    throw self::mailFailed($order, $exception);
                }
            },
        );
    }

    private static function mailFailed(SupplierOrder $order, \Throwable $failure): SupplierOrderNotSentException
    {
        Tlog::getInstance()->error(\sprintf('Supplier order %s could not be e-mailed: %s', (string) $order->getRef(), $failure->getMessage()));

        return SupplierOrderNotSentException::mailFailed($failure);
    }

    /**
     * One address, nothing that could end a header.
     *
     * @throws SupplierOrderNotSentException
     */
    private static function validAddress(string $address): string
    {
        if (1 === preg_match('/[\r\n\0]/', $address) || false === filter_var($address, \FILTER_VALIDATE_EMAIL)) {
            throw SupplierOrderNotSentException::invalidAddress($address);
        }

        return $address;
    }
}
