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
use Thelia\Mailer\MailerFactory;
use Thelia\Model\ConfigQuery;
use Thelia\Model\SupplierOrder;
use Thelia\Model\SupplierOrderLineQuery;
use Thelia\Model\SupplierOrderQuery;
use Thelia\Model\SupplierQuery;

/**
 * E-mails the purchase order to the address the supplier takes its orders at, the PDF attached,
 * the shop in copy if it asks, then marks the order as sent. A draft, or a sent order changed
 * since, can be sent; whatever fails leaves the order as it was.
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

        try {
            $pdf = $this->pdfService->render($order, $locale);
        } catch (SupplierOrderDocumentUnavailableException $exception) {
            throw SupplierOrderNotSentException::documentNotRendered($exception);
        }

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
            $email->attach($pdf, $order->getRef().'.pdf', 'application/pdf');
            $this->mailer->sendNow($email);
        } catch (\Throwable $exception) {
            throw SupplierOrderNotSentException::mailFailed($exception);
        }

        return $this->service->markSent($id, new \DateTimeImmutable(), true, $customMessage);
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
