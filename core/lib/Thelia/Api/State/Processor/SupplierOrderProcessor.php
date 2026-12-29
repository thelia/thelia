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

namespace Thelia\Api\State\Processor;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Thelia\Api\Bridge\Propel\Service\ApiResourcePropelTransformerService;
use Thelia\Api\Resource\SupplierOrder as SupplierOrderResource;
use Thelia\Api\Resource\SupplierOrderLine as SupplierOrderLineResource;
use Thelia\Api\Security\PurchasePriceVoter;
use Thelia\Domain\Purchasing\SupplierOrder\Exception\SupplierOrderNotSentException;
use Thelia\Domain\Purchasing\SupplierOrder\Exception\SupplierOrderRefusedException;
use Thelia\Domain\Purchasing\SupplierOrder\SupplierAcknowledgement;
use Thelia\Domain\Purchasing\SupplierOrder\SupplierOrderReceiver;
use Thelia\Domain\Purchasing\SupplierOrder\SupplierOrderSender;
use Thelia\Domain\Purchasing\SupplierOrder\SupplierOrderService;
use Thelia\Model\Admin;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Lang;
use Thelia\Model\Map\SupplierOrderLineTableMap;
use Thelia\Model\Map\SupplierOrderTableMap;
use Thelia\Model\SupplierOrderLineQuery;
use Thelia\Model\SupplierOrderQuery;

/**
 * What the administration does with a supplier order through the API: each operation reads its
 * body field by field and hands the work to the purchasing services, which own the states and the
 * stock. Their refusals become 404 (nothing there), 409 (the state does not allow it) or 422 (a
 * request the shop cannot take), with the reason in the message.
 *
 * @implements ProcessorInterface<mixed, SupplierOrderResource|SupplierOrderLineResource|null>
 */
final readonly class SupplierOrderProcessor implements ProcessorInterface
{
    private const int MAXIMUM_LINES = 1000;

    public function __construct(
        private SupplierOrderService $service,
        private SupplierOrderReceiver $receiver,
        private SupplierOrderSender $sender,
        private ApiResourcePropelTransformerService $transformer,
        private RequestStack $requestStack,
        private Security $security,
    ) {
    }

    /**
     * @param array<string, mixed> $uriVariables
     * @param array<string, mixed> $context
     */
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): SupplierOrderResource|SupplierOrderLineResource|null
    {
        $adminId = $this->adminId();

        try {
            $model = match ($operation->getName()) {
                SupplierOrderResource::OPERATION_CREATE => $this->service->createDraft(self::integer($this->body(['supplierId']), 'supplierId')),
                SupplierOrderResource::OPERATION_UPDATE => $this->update(self::id($uriVariables)),
                SupplierOrderResource::OPERATION_SEND => $this->send(self::id($uriVariables), $adminId),
                SupplierOrderResource::OPERATION_MARK_SENT => $this->service->markSent(self::id($uriVariables), new \DateTimeImmutable()),
                SupplierOrderResource::OPERATION_CONFIRM => $this->confirm(self::id($uriVariables)),
                SupplierOrderResource::OPERATION_RECEIVE => $this->receive(self::id($uriVariables), $adminId),
                SupplierOrderResource::OPERATION_CANCEL_LAST_RECEPTION => $this->cancelLastReception(self::id($uriVariables), $adminId),
                SupplierOrderResource::OPERATION_CLOSE => $this->service->close(self::id($uriVariables)),
                SupplierOrderResource::OPERATION_CANCEL => $this->service->cancel(self::id($uriVariables)),
                SupplierOrderLineResource::OPERATION_ADD => $this->addLine(),
                SupplierOrderLineResource::OPERATION_UPDATE => $this->updateLine(self::id($uriVariables)),
                SupplierOrderLineResource::OPERATION_REMOVE => $this->removeLine(self::id($uriVariables)),
                default => throw new \LogicException(\sprintf('The supplier order processor does not handle the operation "%s".', (string) $operation->getName())),
            };
        } catch (SupplierOrderRefusedException $refused) {
            throw match ($refused->getReason()) {
                SupplierOrderRefusedException::NOT_FOUND, SupplierOrderRefusedException::LINE_NOT_FOUND => new NotFoundHttpException($refused->getMessage(), $refused),
                SupplierOrderRefusedException::TRANSITION_REFUSED,
                SupplierOrderRefusedException::NOT_EDITABLE,
                SupplierOrderRefusedException::LINE_RECEIVED,
                SupplierOrderRefusedException::NOTHING_TO_RECEIVE,
                SupplierOrderRefusedException::NO_RECEPTION,
                SupplierOrderRefusedException::RECEPTION_CHANGED,
                SupplierOrderRefusedException::ALREADY_SENT => new ConflictHttpException($refused->getReason().': '.$refused->getMessage(), $refused),
                default => new UnprocessableEntityHttpException($refused->getReason().': '.$refused->getMessage(), $refused),
            };
        } catch (SupplierOrderNotSentException $notSent) {
            throw new UnprocessableEntityHttpException($notSent->getReason().': '.$notSent->getMessage(), $notSent);
        }

        if (null === $model) {
            return null;
        }

        $resourceClass = $model instanceof \Thelia\Model\SupplierOrderLine ? SupplierOrderLineResource::class : SupplierOrderResource::class;
        $context['groups'] = $operation->getNormalizationContext()['groups'] ?? [];
        $resource = $this->transformer->modelToResource(resourceClass: $resourceClass, propelModel: $model, context: $context);

        \assert($resource instanceof SupplierOrderResource || $resource instanceof SupplierOrderLineResource);

        return $resource;
    }

    private function update(int $id): \Thelia\Model\SupplierOrder
    {
        $body = $this->body(['expectedOn', 'updatesRestockDate']);
        // Out of the memory of Propel: what another request wrote since is what is answered.
        SupplierOrderTableMap::removeInstanceFromPool($id);
        $order = SupplierOrderQuery::create()->findPk($id) ?? throw SupplierOrderRefusedException::notFound($id);

        if (\array_key_exists('expectedOn', $body)) {
            $order = $this->service->setExpectedOn($id, self::day($body, 'expectedOn') ?? throw new UnprocessableEntityHttpException('"expectedOn" is a date.'));
        }

        if (\array_key_exists('updatesRestockDate', $body)) {
            $order = $this->service->setUpdatesRestockDate($id, self::boolean($body, 'updatesRestockDate'));
        }

        return $order;
    }

    private function send(int $id, ?int $adminId): \Thelia\Model\SupplierOrder
    {
        $body = $this->body(['message', 'copyTo', 'locale']);
        $copyTo = $body['copyTo'] ?? [];

        if (!\is_array($copyTo) || !array_is_list($copyTo) || [] !== array_filter($copyTo, static fn (mixed $address): bool => !\is_string($address))) {
            throw new UnprocessableEntityHttpException('"copyTo" is a list of addresses.');
        }

        // The order and the message leave from the address of the shop: as in the back office, the
        // copy goes back to the shop and nowhere else.
        $storeEmail = trim((string) ConfigQuery::getStoreEmail());

        foreach ($copyTo as $copy) {
            if ('' !== trim($copy) && ('' === $storeEmail || 0 !== strcasecmp(trim($copy), $storeEmail))) {
                throw new UnprocessableEntityHttpException('"copyTo" only takes the e-mail address of the shop.');
            }
        }

        return $this->sender->send($id, self::text($body, 'message'), $copyTo, $this->locale($body), $adminId);
    }

    private function confirm(int $id): \Thelia\Model\SupplierOrder
    {
        $body = $this->body(['acknowledgedOn', 'acknowledgementRef', 'lines']);
        $lines = [];

        foreach (self::objects($body, 'lines', ['lineId', 'confirmedQuantity', 'confirmedOn']) as $line) {
            $confirmed = [];

            if (\array_key_exists('confirmedQuantity', $line)) {
                $confirmed['quantity'] = null === $line['confirmedQuantity'] ? null : self::number($line, 'confirmedQuantity');
            }

            if (\array_key_exists('confirmedOn', $line)) {
                $confirmed['date'] = self::day($line, 'confirmedOn');
            }

            $lines[self::integer($line, 'lineId')] = $confirmed;
        }

        return $this->service->confirm($id, new SupplierAcknowledgement(
            self::day($body, 'acknowledgedOn'),
            self::text($body, 'acknowledgementRef'),
            $lines,
            keepsDate: !\array_key_exists('acknowledgedOn', $body),
            keepsRef: !\array_key_exists('acknowledgementRef', $body),
        ));
    }

    private function receive(int $id, ?int $adminId): \Thelia\Model\SupplierOrder
    {
        $body = $this->body(['all', 'lines', 'updatePurchasePrice']);
        $asked = \array_key_exists('updatePurchasePrice', $body) ? self::boolean($body, 'updatePurchasePrice') : true;
        // The reception goes through either way; the purchase price is written only for who holds its right.
        $updatePurchasePrice = $asked && $this->security->isGranted(PurchasePriceVoter::UPDATE);

        if (\array_key_exists('all', $body) && self::boolean($body, 'all')) {
            $this->receiver->receiveAll($id, $adminId, $updatePurchasePrice);
        } else {
            $quantities = [];
            $receivedSeen = [];

            // Each line says what the client saw received on it: a request sent twice, or after
            // another reception, is refused instead of bringing the goods in twice.
            foreach (self::objects($body, 'lines', ['lineId', 'quantity', 'receivedQuantity']) as $line) {
                $lineId = self::integer($line, 'lineId');
                $quantities[$lineId] = self::number($line, 'quantity');
                $receivedSeen[$lineId] = self::number($line, 'receivedQuantity');
            }

            $this->receiver->receive($id, $quantities, $adminId, $updatePurchasePrice, $receivedSeen);
        }

        return SupplierOrderQuery::create()->findPk($id) ?? throw SupplierOrderRefusedException::notFound($id);
    }

    private function cancelLastReception(int $id, ?int $adminId): \Thelia\Model\SupplierOrder
    {
        $this->receiver->cancelLastReception($id, $adminId);

        return SupplierOrderQuery::create()->findPk($id) ?? throw SupplierOrderRefusedException::notFound($id);
    }

    private function addLine(): \Thelia\Model\SupplierOrderLine
    {
        $body = $this->body(['supplierOrderId', 'productSaleElementsId', 'quantity', 'locale']);

        return $this->service->addLine(
            self::integer($body, 'supplierOrderId'),
            self::integer($body, 'productSaleElementsId'),
            \array_key_exists('quantity', $body) && null !== $body['quantity'] ? self::number($body, 'quantity') : null,
            $this->locale($body),
        );
    }

    private function updateLine(int $id): \Thelia\Model\SupplierOrderLine
    {
        $body = $this->body(['quantity', 'unitPrice']);

        // As for the purchase price of a combination: a refusal says so, instead of a 200 that kept the old price.
        if (\array_key_exists('unitPrice', $body) && !$this->security->isGranted(PurchasePriceVoter::UPDATE)) {
            throw new AccessDeniedHttpException('Writing the price of a line needs the update right on the purchase prices.');
        }

        // What the request leaves out keeps its value as the database has it, not as Propel remembers it.
        SupplierOrderLineTableMap::removeInstanceFromPool($id);
        $line = SupplierOrderLineQuery::create()->findPk($id) ?? throw SupplierOrderRefusedException::lineNotFound($id);
        $unitPrice = \array_key_exists('unitPrice', $body) ? $body['unitPrice'] : $line->getUnitPrice();

        if (null !== $unitPrice && !\is_string($unitPrice)) {
            throw new UnprocessableEntityHttpException('"unitPrice" is a decimal written as a string.');
        }

        $quantity = \array_key_exists('quantity', $body) ? self::number($body, 'quantity') : (float) $line->getQuantity();

        return $this->service->updateLine($id, $quantity, $unitPrice);
    }

    private function removeLine(int $id): null
    {
        $this->service->removeLine($id);

        return null;
    }

    private function adminId(): ?int
    {
        $user = $this->security->getUser();

        return $user instanceof Admin ? (int) $user->getId() : null;
    }

    /**
     * The language of the documents: the one asked, or the one of the administrator, or the shop's.
     *
     * @param array<string, mixed> $body
     */
    private function locale(array $body): string
    {
        $asked = self::text($body, 'locale');

        if (null !== $asked) {
            if (1 !== preg_match('/^[a-z]{2}_[A-Z]{2}$/', $asked)) {
                throw new UnprocessableEntityHttpException('"locale" is a locale such as fr_FR.');
            }

            return $asked;
        }

        $user = $this->security->getUser();
        $locale = $user instanceof Admin ? (string) $user->getLocale() : '';

        return '' !== $locale ? $locale : (string) Lang::getDefaultLanguage()->getLocale();
    }

    /**
     * @param list<string> $allowed
     *
     * @return array<string, mixed>
     */
    private function body(array $allowed): array
    {
        $content = trim((string) $this->requestStack->getCurrentRequest()?->getContent());

        if ('' === $content) {
            return [];
        }

        try {
            $decoded = json_decode($content, true, 8, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new BadRequestHttpException('The body is not valid JSON.');
        }

        if (!\is_array($decoded) || ([] !== $decoded && array_is_list($decoded))) {
            throw new BadRequestHttpException('The body is a JSON object.');
        }

        $unknown = array_diff(array_map('strval', array_keys($decoded)), $allowed);

        if ([] !== $unknown) {
            throw new UnprocessableEntityHttpException(\sprintf('"%s" is not a field of this operation.', reset($unknown)));
        }

        return $decoded;
    }

    /**
     * @param array<string, mixed> $uriVariables
     */
    private static function id(array $uriVariables): int
    {
        $id = filter_var($uriVariables['id'] ?? null, \FILTER_VALIDATE_INT);

        return false === $id || $id < 1 ? throw new NotFoundHttpException('No such supplier order.') : $id;
    }

    /**
     * @param array<string, mixed> $body
     */
    private static function integer(array $body, string $field): int
    {
        $value = $body[$field] ?? null;

        return \is_int($value) ? $value : throw new UnprocessableEntityHttpException(\sprintf('"%s" is a required integer.', $field));
    }

    /**
     * @param array<string, mixed> $body
     */
    private static function number(array $body, string $field): float
    {
        $value = $body[$field] ?? null;

        return \is_int($value) || \is_float($value) ? (float) $value : throw new UnprocessableEntityHttpException(\sprintf('"%s" is a number.', $field));
    }

    /**
     * @param array<string, mixed> $body
     */
    private static function boolean(array $body, string $field): bool
    {
        $value = $body[$field] ?? null;

        return \is_bool($value) ? $value : throw new UnprocessableEntityHttpException(\sprintf('"%s" is true or false.', $field));
    }

    /**
     * @param array<string, mixed> $body
     */
    private static function text(array $body, string $field): ?string
    {
        $value = $body[$field] ?? null;

        if (null !== $value && !\is_string($value)) {
            throw new UnprocessableEntityHttpException(\sprintf('"%s" is a string.', $field));
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $body
     */
    private static function day(array $body, string $field): ?\DateTimeImmutable
    {
        $value = self::text($body, $field);

        if (null === $value) {
            return null;
        }

        $day = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return false !== $day && $day->format('Y-m-d') === $value ? $day : throw new UnprocessableEntityHttpException(\sprintf('"%s" is a date such as 2027-01-31.', $field));
    }

    /**
     * @param array<string, mixed> $body
     * @param list<string>         $allowed
     *
     * @return list<array<string, mixed>>
     */
    private static function objects(array $body, string $field, array $allowed): array
    {
        $value = $body[$field] ?? [];

        if (!\is_array($value) || !array_is_list($value) || \count($value) > self::MAXIMUM_LINES) {
            throw new UnprocessableEntityHttpException(\sprintf('"%s" is a list of at most %d objects.', $field, self::MAXIMUM_LINES));
        }

        foreach ($value as $index => $object) {
            if (!\is_array($object) || ([] !== $object && array_is_list($object)) || [] !== array_diff(array_map('strval', array_keys($object)), $allowed)) {
                throw new UnprocessableEntityHttpException(\sprintf('"%s[%d]" is an object with the fields %s.', $field, $index, implode(', ', $allowed)));
            }
        }

        /* @var list<array<string, mixed>> $value */
        return $value;
    }
}
