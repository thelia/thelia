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

namespace Thelia\Api\Resource;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\QueryParameter;
use ApiPlatform\OpenApi\Model\Operation as OpenApiOperation;
use ApiPlatform\OpenApi\Model\Parameter as OpenApiParameter;
use ApiPlatform\OpenApi\Model\RequestBody as OpenApiRequestBody;
use ApiPlatform\OpenApi\Model\Response as OpenApiResponse;
use Propel\Runtime\Map\TableMap;
use Propel\Runtime\Propel;
use Symfony\Component\Serializer\Annotation\Groups;
use Symfony\Component\Serializer\Attribute\Context;
use Symfony\Component\Serializer\Normalizer\DateTimeNormalizer;
use Thelia\Api\Bridge\Propel\Extension\SupplierOrderSummaryExtension;
use Thelia\Api\Bridge\Propel\Filter\OrderFilter;
use Thelia\Api\Bridge\Propel\Filter\SearchFilter;
use Thelia\Api\Security\PurchasePriceVoter;
use Thelia\Api\State\Processor\SupplierOrderProcessor;
use Thelia\Core\Security\AccessManager;
use Thelia\Domain\Purchasing\SupplierOrder\ExpectedQuantityReader;
use Thelia\Domain\Purchasing\SupplierOrder\ReceptionProgress;
use Thelia\Model\Map\SupplierOrderTableMap;
use Thelia\Model\SupplierOrder as SupplierOrderModel;
use Thelia\Model\SupplierOrderLineQuery;

/**
 * An order the shop passes to a supplier. Read through the Propel bridge; every write goes through
 * SupplierOrderProcessor, which hands it to the purchasing services: a state is never written here.
 */
#[ApiResource(
    operations: [
        new GetCollection(
            uriTemplate: '/admin/supplier_orders',
            openapi: new OpenApiOperation(summary: 'List the supplier orders', description: 'Filter by supplier (supplierId) and by state.'),
        ),
        new Get(
            uriTemplate: '/admin/supplier_orders/{id}',
            requirements: ['id' => '\d+'],
            normalizationContext: ['groups' => [self::GROUP_ADMIN_READ, self::GROUP_ADMIN_READ_SINGLE]],
            openapi: new OpenApiOperation(summary: 'A supplier order with its lines'),
        ),
        new Post(
            name: self::OPERATION_CREATE,
            uriTemplate: '/admin/supplier_orders',
            status: 201,
            normalizationContext: ['groups' => [self::GROUP_ADMIN_READ, self::GROUP_ADMIN_READ_SINGLE]],
            openapi: new OpenApiOperation(
                summary: 'Start a draft for a supplier',
                description: 'The draft is in the currency of the supplier.',
                requestBody: new OpenApiRequestBody(content: new \ArrayObject(['application/json' => ['schema' => ['type' => 'object', 'required' => ['supplierId'], 'properties' => ['supplierId' => ['type' => 'integer']]]]])),
                responses: ['422' => new OpenApiResponse(description: 'No such supplier.')],
            ),
            input: false,
            read: false,
            deserialize: false,
            processor: SupplierOrderProcessor::class,
        ),
        new Patch(
            name: self::OPERATION_UPDATE,
            uriTemplate: '/admin/supplier_orders/{id}',
            requirements: ['id' => '\d+'],
            normalizationContext: ['groups' => [self::GROUP_ADMIN_READ, self::GROUP_ADMIN_READ_SINGLE]],
            openapi: new OpenApiOperation(
                summary: 'Change the expected date of an open order, or whether it sets the restock date',
                requestBody: new OpenApiRequestBody(content: new \ArrayObject(['application/merge-patch+json' => ['schema' => ['type' => 'object', 'properties' => ['expectedOn' => ['type' => 'string', 'format' => 'date'], 'updatesRestockDate' => ['type' => 'boolean']]]]])),
            ),
            input: false,
            read: false,
            deserialize: false,
            processor: SupplierOrderProcessor::class,
        ),
        new Post(
            name: self::OPERATION_SEND,
            uriTemplate: '/admin/supplier_orders/{id}/send',
            requirements: ['id' => '\d+'],
            status: 200,
            normalizationContext: ['groups' => [self::GROUP_ADMIN_READ, self::GROUP_ADMIN_READ_SINGLE]],
            openapi: new OpenApiOperation(
                summary: 'E-mail the purchase order to the supplier',
                description: 'The PDF goes to the order address of the supplier, with the message, and in copy to the address of the shop when copyTo holds it, the only address it takes; then the order is sent. Nothing changes when the e-mail fails.',
                requestBody: new OpenApiRequestBody(content: new \ArrayObject(['application/json' => ['schema' => ['type' => 'object', 'properties' => ['message' => ['type' => 'string'], 'copyTo' => ['type' => 'array', 'items' => ['type' => 'string']], 'locale' => ['type' => 'string']]]]])),
                responses: ['409' => new OpenApiResponse(description: 'The order cannot be sent in its state.'), '422' => new OpenApiResponse(description: 'No line, no valid address, a copy to another address than the shop, or the e-mail failed.')],
            ),
            input: false,
            read: false,
            deserialize: false,
            processor: SupplierOrderProcessor::class,
            extraProperties: ['admin_access' => AccessManager::UPDATE],
        ),
        new Post(
            name: self::OPERATION_MARK_SENT,
            uriTemplate: '/admin/supplier_orders/{id}/mark-sent',
            requirements: ['id' => '\d+'],
            status: 200,
            normalizationContext: ['groups' => [self::GROUP_ADMIN_READ, self::GROUP_ADMIN_READ_SINGLE]],
            openapi: new OpenApiOperation(summary: 'Note that the order left another way than by e-mail'),
            input: false,
            read: false,
            deserialize: false,
            processor: SupplierOrderProcessor::class,
            extraProperties: ['admin_access' => AccessManager::UPDATE],
        ),
        new Post(
            name: self::OPERATION_CONFIRM,
            uriTemplate: '/admin/supplier_orders/{id}/confirm',
            requirements: ['id' => '\d+'],
            status: 200,
            normalizationContext: ['groups' => [self::GROUP_ADMIN_READ, self::GROUP_ADMIN_READ_SINGLE]],
            openapi: new OpenApiOperation(
                summary: 'Note the acknowledgement of the supplier',
                requestBody: new OpenApiRequestBody(content: new \ArrayObject(['application/json' => ['schema' => ['type' => 'object', 'properties' => [
                    'acknowledgedOn' => ['type' => 'string', 'format' => 'date'],
                    'acknowledgementRef' => ['type' => 'string'],
                    'lines' => ['type' => 'array', 'items' => ['type' => 'object', 'required' => ['lineId'], 'properties' => ['lineId' => ['type' => 'integer'], 'confirmedQuantity' => ['type' => 'number', 'nullable' => true], 'confirmedOn' => ['type' => 'string', 'format' => 'date', 'nullable' => true]]]],
                ]]]])),
            ),
            input: false,
            read: false,
            deserialize: false,
            processor: SupplierOrderProcessor::class,
            extraProperties: ['admin_access' => AccessManager::UPDATE],
        ),
        new Post(
            name: self::OPERATION_RECEIVE,
            uriTemplate: '/admin/supplier_orders/{id}/receive',
            requirements: ['id' => '\d+'],
            status: 200,
            normalizationContext: ['groups' => [self::GROUP_ADMIN_READ, self::GROUP_ADMIN_READ_SINGLE]],
            openapi: new OpenApiOperation(
                summary: 'Bring goods into stock',
                description: 'The quantities that arrived, by line, or everything still expected with "all": true. A surplus is accepted. Each line repeats the receivedQuantity read on the order: a line received since answers 409 and nothing is received.',
                requestBody: new OpenApiRequestBody(content: new \ArrayObject(['application/json' => ['schema' => ['type' => 'object', 'properties' => [
                    'all' => ['type' => 'boolean'],
                    'updatePurchasePrice' => ['type' => 'boolean', 'default' => true, 'description' => 'The purchase price of each combination received becomes the weighted average of its stock and of what arrives. Needs admin.purchase-price; ignored without it.'],
                    'lines' => ['type' => 'array', 'items' => ['type' => 'object', 'required' => ['lineId', 'quantity', 'receivedQuantity'], 'properties' => ['lineId' => ['type' => 'integer'], 'quantity' => ['type' => 'number'], 'receivedQuantity' => ['type' => 'number', 'description' => 'What the line had received when it was read.']]]],
                ]]]])),
            ),
            input: false,
            read: false,
            deserialize: false,
            processor: SupplierOrderProcessor::class,
            extraProperties: ['admin_access' => AccessManager::UPDATE],
        ),
        new Post(
            name: self::OPERATION_CANCEL_LAST_RECEPTION,
            uriTemplate: '/admin/supplier_orders/{id}/cancel-last-reception',
            requirements: ['id' => '\d+'],
            status: 200,
            normalizationContext: ['groups' => [self::GROUP_ADMIN_READ, self::GROUP_ADMIN_READ_SINGLE]],
            openapi: new OpenApiOperation(summary: 'Take the last reception back out of stock', description: 'Even when the stock was sold since: it may go below zero.'),
            input: false,
            read: false,
            deserialize: false,
            processor: SupplierOrderProcessor::class,
            extraProperties: ['admin_access' => AccessManager::UPDATE],
        ),
        new Post(
            name: self::OPERATION_CLOSE,
            uriTemplate: '/admin/supplier_orders/{id}/close',
            requirements: ['id' => '\d+'],
            status: 200,
            normalizationContext: ['groups' => [self::GROUP_ADMIN_READ, self::GROUP_ADMIN_READ_SINGLE]],
            openapi: new OpenApiOperation(summary: 'Close a partially received order, giving up what is left'),
            input: false,
            read: false,
            deserialize: false,
            processor: SupplierOrderProcessor::class,
            extraProperties: ['admin_access' => AccessManager::UPDATE],
        ),
        new Post(
            name: self::OPERATION_CANCEL,
            uriTemplate: '/admin/supplier_orders/{id}/cancel',
            requirements: ['id' => '\d+'],
            status: 200,
            normalizationContext: ['groups' => [self::GROUP_ADMIN_READ, self::GROUP_ADMIN_READ_SINGLE]],
            openapi: new OpenApiOperation(summary: 'Cancel a draft, or a sent order nothing was received of'),
            input: false,
            read: false,
            deserialize: false,
            processor: SupplierOrderProcessor::class,
            extraProperties: ['admin_access' => AccessManager::UPDATE],
        ),
    ],
    normalizationContext: ['groups' => [self::GROUP_ADMIN_READ]],
    denormalizationContext: ['groups' => [self::GROUP_ADMIN_WRITE]],
)]
#[QueryParameter(key: 'id', filter: SearchFilter::class, property: 'id')]
#[QueryParameter(key: 'id[]', filter: SearchFilter::class, property: 'id')]
#[QueryParameter(key: 'ref', filter: SearchFilter::class, property: 'ref')]
#[QueryParameter(key: 'ref[]', filter: SearchFilter::class, property: 'ref')]
#[QueryParameter(key: 'supplierId', filter: SearchFilter::class, property: 'supplierId')]
#[QueryParameter(key: 'supplierId[]', filter: SearchFilter::class, property: 'supplierId')]
// The relation form the other resources use; supplierId is the documented one.
#[QueryParameter(key: 'supplier.id', filter: SearchFilter::class, property: 'supplier.id', filterContext: ['strategy' => 'exact', 'fieldPath' => 'supplier_order.supplier_id'], openApi: false, hydra: false)]
#[QueryParameter(key: 'state', filter: SearchFilter::class, property: 'state')]
#[QueryParameter(key: 'state[]', filter: SearchFilter::class, property: 'state')]
// Deprecated since 3.6 with the property: the customer order whose sale opened the supplier order.
#[QueryParameter(key: 'orderId', filter: SearchFilter::class, property: 'orderId', openApi: new OpenApiParameter(name: 'orderId', in: 'query', deprecated: true, schema: ['type' => 'integer'], style: 'form', explode: false))]
#[QueryParameter(key: 'orderId[]', filter: SearchFilter::class, property: 'orderId', openApi: new OpenApiParameter(name: 'orderId[]', in: 'query', deprecated: true, schema: ['type' => 'array', 'items' => ['type' => 'integer']], style: 'form', explode: true))]
#[QueryParameter(key: 'alert', filter: SearchFilter::class, property: 'alert')]
#[QueryParameter(key: 'alert[]', filter: SearchFilter::class, property: 'alert')]
#[QueryParameter(key: 'order[id]', filter: OrderFilter::class, property: 'id')]
#[QueryParameter(key: 'order[createdAt]', filter: OrderFilter::class, property: 'createdAt')]
#[QueryParameter(key: 'order[expectedOn]', filter: OrderFilter::class, property: 'expectedOn')]
class SupplierOrder implements PropelResourceInterface
{
    use PropelResourceTrait;

    public const string GROUP_ADMIN_READ = 'admin:supplier_order:read';
    public const string GROUP_ADMIN_READ_SINGLE = 'admin:supplier_order:read:single';
    public const string GROUP_ADMIN_WRITE = 'admin:supplier_order:write';

    public const string OPERATION_CREATE = 'admin_supplier_order_create';
    public const string OPERATION_UPDATE = 'admin_supplier_order_update';
    public const string OPERATION_SEND = 'admin_supplier_order_send';
    public const string OPERATION_MARK_SENT = 'admin_supplier_order_mark_sent';
    public const string OPERATION_CONFIRM = 'admin_supplier_order_confirm';
    public const string OPERATION_RECEIVE = 'admin_supplier_order_receive';
    public const string OPERATION_CANCEL_LAST_RECEPTION = 'admin_supplier_order_cancel_last_reception';
    public const string OPERATION_CLOSE = 'admin_supplier_order_close';
    public const string OPERATION_CANCEL = 'admin_supplier_order_cancel';

    #[Groups([self::GROUP_ADMIN_READ])]
    public ?int $id = null;

    #[Groups([self::GROUP_ADMIN_READ])]
    public ?string $ref = null;

    #[Groups([self::GROUP_ADMIN_READ])]
    public ?int $supplierId = null;

    #[Groups([self::GROUP_ADMIN_READ])]
    public ?int $currencyId = null;

    /** The amounts of the order are in this currency, the one of the supplier. */
    #[Groups([self::GROUP_ADMIN_READ])]
    public ?string $currencyCode = null;

    #[ApiProperty(description: 'draft, sent, partially_received, received, closed or cancelled')]
    #[Groups([self::GROUP_ADMIN_READ])]
    public ?string $state = null;

    /** @deprecated since 3.6, use the customerOrders of the lines instead */
    #[ApiProperty(
        description: 'The customer order whose sale opened the supplier order, if any. The next sales complete it: the customerOrders of each line name them all.',
        deprecationReason: 'Since 3.6, use the customerOrders of the lines instead.',
    )]
    #[Groups([self::GROUP_ADMIN_READ])]
    public ?int $orderId = null;

    #[ApiProperty(description: 'Opened by the sales: the next sales complete it while it is a draft, and each line gives the customer orders that asked for it.')]
    #[Groups([self::GROUP_ADMIN_READ])]
    public ?bool $saleTriggered = null;

    #[Groups([self::GROUP_ADMIN_READ])]
    public ?\DateTimeInterface $sentAt = null;

    #[Groups([self::GROUP_ADMIN_READ])]
    #[Context(normalizationContext: [DateTimeNormalizer::FORMAT_KEY => 'Y-m-d'])]
    #[ApiProperty(schema: ['type' => ['string', 'null'], 'format' => 'date'])]
    public ?\DateTimeInterface $expectedOn = null;

    #[Groups([self::GROUP_ADMIN_READ])]
    #[Context(normalizationContext: [DateTimeNormalizer::FORMAT_KEY => 'Y-m-d'])]
    #[ApiProperty(schema: ['type' => ['string', 'null'], 'format' => 'date'])]
    public ?\DateTimeInterface $acknowledgedOn = null;

    #[Groups([self::GROUP_ADMIN_READ])]
    public ?string $acknowledgementRef = null;

    #[Groups([self::GROUP_ADMIN_READ_SINGLE])]
    public ?string $message = null;

    #[Groups([self::GROUP_ADMIN_READ])]
    public ?bool $updatesRestockDate = null;

    #[ApiProperty(description: 'Changed after it was sent: it may be sent again.')]
    #[Groups([self::GROUP_ADMIN_READ])]
    public ?bool $resendNeeded = null;

    #[Groups([self::GROUP_ADMIN_READ])]
    public ?string $alert = null;

    #[ApiProperty(
        description: 'Excluding taxes, in the currency of the order: the lines with a price. Needs the right on the purchase prices, as the unitPrice of the lines does.',
        security: 'is_granted("'.PurchasePriceVoter::VIEW.'")',
    )]
    #[Groups([self::GROUP_ADMIN_READ])]
    public ?string $totalExcludingTaxes = null;

    #[ApiProperty(description: 'A line still expected is past its date.')]
    #[Groups([self::GROUP_ADMIN_READ])]
    public ?bool $late = null;

    #[Groups([self::GROUP_ADMIN_READ])]
    public ?\DateTimeInterface $createdAt = null;

    #[Groups([self::GROUP_ADMIN_READ])]
    public ?\DateTimeInterface $updatedAt = null;

    /**
     * @var list<array<string, mixed>>
     */
    #[ApiProperty(genId: false)]
    #[Groups([self::GROUP_ADMIN_READ_SINGLE])]
    public array $lines = [];

    public function getId(): ?int
    {
        return $this->id;
    }

    public function setId(?int $id): self
    {
        $this->id = $id;

        return $this;
    }

    public function getRef(): ?string
    {
        return $this->ref;
    }

    public function setRef(?string $ref): self
    {
        $this->ref = $ref;

        return $this;
    }

    public function getSupplierId(): ?int
    {
        return $this->supplierId;
    }

    public function setSupplierId(?int $supplierId): self
    {
        $this->supplierId = $supplierId;

        return $this;
    }

    public function getCurrencyId(): ?int
    {
        return $this->currencyId;
    }

    public function setCurrencyId(?int $currencyId): self
    {
        $this->currencyId = $currencyId;

        return $this;
    }

    public function getState(): ?string
    {
        return $this->state;
    }

    public function setState(?string $state): self
    {
        $this->state = $state;

        return $this;
    }

    /** @deprecated since 3.6, use the customerOrders of the lines instead */
    public function getOrderId(): ?int
    {
        return $this->orderId;
    }

    /** @deprecated since 3.6, use the customerOrders of the lines instead */
    public function setOrderId(?int $orderId): self
    {
        $this->orderId = $orderId;

        return $this;
    }

    public function getSaleTriggered(): ?bool
    {
        return $this->saleTriggered;
    }

    public function setSaleTriggered(int|bool|null $saleTriggered): self
    {
        $this->saleTriggered = null === $saleTriggered ? null : (bool) $saleTriggered;

        return $this;
    }

    public function getSentAt(): ?\DateTimeInterface
    {
        return $this->sentAt;
    }

    public function setSentAt(?\DateTimeInterface $sentAt): self
    {
        $this->sentAt = $sentAt;

        return $this;
    }

    public function getExpectedOn(): ?\DateTimeInterface
    {
        return $this->expectedOn;
    }

    public function setExpectedOn(?\DateTimeInterface $expectedOn): self
    {
        $this->expectedOn = $expectedOn;

        return $this;
    }

    public function getAcknowledgedOn(): ?\DateTimeInterface
    {
        return $this->acknowledgedOn;
    }

    public function setAcknowledgedOn(?\DateTimeInterface $acknowledgedOn): self
    {
        $this->acknowledgedOn = $acknowledgedOn;

        return $this;
    }

    public function getAcknowledgementRef(): ?string
    {
        return $this->acknowledgementRef;
    }

    public function setAcknowledgementRef(?string $acknowledgementRef): self
    {
        $this->acknowledgementRef = $acknowledgementRef;

        return $this;
    }

    public function getMessage(): ?string
    {
        return $this->message;
    }

    public function setMessage(?string $message): self
    {
        $this->message = $message;

        return $this;
    }

    public function getUpdatesRestockDate(): ?bool
    {
        return $this->updatesRestockDate;
    }

    public function setUpdatesRestockDate(int|bool|null $updatesRestockDate): self
    {
        $this->updatesRestockDate = null === $updatesRestockDate ? null : (bool) $updatesRestockDate;

        return $this;
    }

    public function getResendNeeded(): ?bool
    {
        return $this->resendNeeded;
    }

    public function setResendNeeded(int|bool|null $resendNeeded): self
    {
        $this->resendNeeded = null === $resendNeeded ? null : (bool) $resendNeeded;

        return $this;
    }

    public function getAlert(): ?string
    {
        return $this->alert;
    }

    public function setAlert(?string $alert): self
    {
        $this->alert = $alert;

        return $this;
    }

    public function getCreatedAt(): ?\DateTimeInterface
    {
        return $this->createdAt;
    }

    public function setCreatedAt(?\DateTimeInterface $createdAt): self
    {
        $this->createdAt = $createdAt;

        return $this;
    }

    public function getUpdatedAt(): ?\DateTimeInterface
    {
        return $this->updatedAt;
    }

    public function setUpdatedAt(?\DateTimeInterface $updatedAt): self
    {
        $this->updatedAt = $updatedAt;

        return $this;
    }

    /**
     * The customer orders the sales asked each line for, with what each asked, in one query.
     *
     * @return array<int, list<array{orderId: int, orderRef: string, quantity: float}>> by line id
     */
    private static function customerOrdersOfLines(int $supplierOrderId): array
    {
        $statement = Propel::getServiceContainer()->getReadConnection(SupplierOrderTableMap::DATABASE_NAME)->prepare(
            'SELECT `asked`.`supplier_order_line_id`, `order`.`id`, `order`.`ref`, `asked`.`quantity`'
            .' FROM `supplier_order_line_order` `asked`'
            .' INNER JOIN `supplier_order_line` `line` ON `line`.`id` = `asked`.`supplier_order_line_id`'
            .' INNER JOIN `order` ON `order`.`id` = `asked`.`order_id`'
            .' WHERE `line`.`supplier_order_id` = :supplierOrderId'
            .' ORDER BY `order`.`id`',
        );
        $statement->bindValue(':supplierOrderId', $supplierOrderId, \PDO::PARAM_INT);
        $statement->execute();
        $byLine = [];

        foreach ($statement->fetchAll(\PDO::FETCH_NUM) as [$lineId, $orderId, $ref, $quantity]) {
            $byLine[(int) $lineId][] = ['orderId' => (int) $orderId, 'orderRef' => (string) $ref, 'quantity' => (float) $quantity];
        }

        return $byLine;
    }

    public function afterModelToResource(array $context): void
    {
        $model = $this->getPropelModel();

        if (!$model instanceof SupplierOrderModel) {
            return;
        }

        $this->updatesRestockDate = 1 === (int) $model->getUpdatesRestockDate();
        $this->resendNeeded = 1 === (int) $model->getResendNeeded();
        $this->saleTriggered = 1 === (int) $model->getSaleTriggered();
        $groups = (array) ($context['groups'] ?? []);

        // A list read its total, its delay and its currency with the orders (SupplierOrderSummaryExtension).
        if (!\in_array(self::GROUP_ADMIN_READ_SINGLE, $groups, true) && $model->hasVirtualColumn(SupplierOrderSummaryExtension::TOTAL_IN_MILLIONTHS)) {
            $totalInMillionths = (int) $model->getVirtualColumn(SupplierOrderSummaryExtension::TOTAL_IN_MILLIONTHS);
            $this->currencyCode = $model->getVirtualColumn(SupplierOrderSummaryExtension::CURRENCY_CODE);
            $this->totalExcludingTaxes = \sprintf('%d.%06d', intdiv($totalInMillionths, 1_000_000), $totalInMillionths % 1_000_000);
            $this->late = 1 === (int) $model->getVirtualColumn(SupplierOrderSummaryExtension::LATE);
            $this->lines = [];

            return;
        }

        $this->currencyCode = $model->getCurrency()?->getCode();
        $today = (new \DateTimeImmutable('today'))->format('Y-m-d');
        $totalInMillionths = 0;
        $late = false;
        $lines = [];
        $awaitingGoods = \in_array($model->getState(), ['sent', 'partially_received'], true);
        $customerOrders = self::customerOrdersOfLines((int) $model->getId());

        foreach (SupplierOrderLineQuery::create()->filterBySupplierOrderId($model->getId())->orderByPosition()->orderById()->find() as $line) {
            if (null !== $line->getUnitPrice()) {
                $totalInMillionths += (int) round((float) $line->getQuantity() * (float) $line->getUnitPrice() * 1_000_000);
            }

            $date = $line->getConfirmedOn() ?? $line->getExpectedOn();

            if ($awaitingGoods && $date instanceof \DateTimeInterface && $date->format('Y-m-d') < $today && ReceptionProgress::stillExpected($line) > ExpectedQuantityReader::NOTHING) {
                $late = true;
            }

            $lines[] = [
                'id' => (int) $line->getId(),
                'productSaleElementsId' => $line->getProductSaleElementsId(),
                'productSaleElementsRef' => $line->getProductSaleElementsRef(),
                'supplierRef' => $line->getSupplierRef(),
                'title' => $line->getTitle(),
                'unitPrice' => $line->getUnitPrice(),
                'quantity' => (float) $line->getQuantity(),
                'confirmedQuantity' => null === $line->getConfirmedQuantity() ? null : (float) $line->getConfirmedQuantity(),
                'receivedQuantity' => (float) $line->getReceivedQuantity(),
                'expectedOn' => $line->getExpectedOn()?->format('Y-m-d'),
                'confirmedOn' => $line->getConfirmedOn()?->format('Y-m-d'),
                'position' => (int) $line->getPosition(),
                'customerOrders' => $customerOrders[(int) $line->getId()] ?? [],
            ];
        }

        $this->totalExcludingTaxes = \sprintf('%d.%06d', intdiv($totalInMillionths, 1_000_000), $totalInMillionths % 1_000_000);
        $this->late = $late;
        $this->lines = \in_array(self::GROUP_ADMIN_READ_SINGLE, $groups, true) ? $lines : [];
    }

    public static function getPropelRelatedTableMap(): ?TableMap
    {
        return new SupplierOrderTableMap();
    }
}
