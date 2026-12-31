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
use ApiPlatform\Metadata\Post;
use ApiPlatform\OpenApi\Model\Operation as OpenApiOperation;
use ApiPlatform\OpenApi\Model\Parameter as OpenApiParameter;
use ApiPlatform\OpenApi\Model\RequestBody as OpenApiRequestBody;
use ApiPlatform\OpenApi\Model\Response as OpenApiResponse;
use Symfony\Component\Serializer\Annotation\Groups;
use Thelia\Api\Security\PurchasePriceVoter;
use Thelia\Api\State\Processor\ReplenishmentOrdersProcessor;
use Thelia\Api\State\Provider\ReplenishmentLineProvider;

/**
 * A product sale element to order again, with the quantity proposed and the supplier to order it
 * from, computed when asked: read only. `create-orders` turns the quantities kept into one draft
 * supplier order per supplier; nothing is sent. Administration only, under the right on the
 * supplier orders.
 */
#[ApiResource(
    operations: [
        new GetCollection(
            uriTemplate: '/admin/replenishment_lines',
            openapi: new OpenApiOperation(
                summary: 'What to order again, by supplier',
                description: 'The lines of the suppliers by name, then the lines without a supplier to order from.',
                parameters: [new OpenApiParameter('supplierId', 'query', 'Only the lines to order from this supplier.', schema: ['type' => 'integer'])],
            ),
            provider: ReplenishmentLineProvider::class,
        ),
        new Get(
            uriTemplate: '/admin/replenishment_lines/{id}',
            requirements: ['id' => '\d+'],
            openapi: new OpenApiOperation(summary: 'The line of a product sale element, when it is to order'),
            provider: ReplenishmentLineProvider::class,
        ),
        new Post(
            name: self::OPERATION_CREATE_ORDERS,
            uriTemplate: '/admin/replenishment_lines/create-orders',
            status: 201,
            openapi: new OpenApiOperation(
                summary: 'Create one draft supplier order per supplier',
                description: 'Each order gets the lines given, the quantity raised to the minimum of the supplier then rounded up to its pack. The drafts are not sent.',
                requestBody: new OpenApiRequestBody(content: new \ArrayObject(['application/json' => ['schema' => ['type' => 'object', 'required' => ['orders'], 'properties' => [
                    'orders' => ['type' => 'array', 'items' => ['type' => 'object', 'required' => ['supplierId', 'lines'], 'properties' => [
                        'supplierId' => ['type' => 'integer'],
                        'lines' => ['type' => 'array', 'items' => ['type' => 'object', 'required' => ['productSaleElementsId', 'quantity'], 'properties' => ['productSaleElementsId' => ['type' => 'integer'], 'quantity' => ['type' => 'number']]]],
                    ]]],
                    'locale' => ['type' => 'string'],
                ]]]])),
                responses: [
                    '201' => new OpenApiResponse(
                        description: 'The drafts created, one per supplier.',
                        content: new \ArrayObject(['application/json' => ['schema' => ['type' => 'object', 'properties' => [
                            'supplierOrders' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['id' => ['type' => 'integer'], 'ref' => ['type' => 'string'], 'supplierId' => ['type' => 'integer'], 'lineCount' => ['type' => 'integer']]]],
                        ]]]]),
                    ),
                    '422' => new OpenApiResponse(description: 'A supplier, a product sale element or a quantity the shop cannot take.'),
                ],
            ),
            input: false,
            output: false,
            read: false,
            deserialize: false,
            processor: ReplenishmentOrdersProcessor::class,
        ),
    ],
    normalizationContext: ['groups' => [self::GROUP_ADMIN_READ]],
)]
final class ReplenishmentLine
{
    public const string GROUP_ADMIN_READ = 'admin:replenishment:read';

    public const string OPERATION_CREATE_ORDERS = 'replenishment_lines_create_orders';

    #[ApiProperty(identifier: true, description: 'The id of the product sale element.')]
    #[Groups([self::GROUP_ADMIN_READ])]
    public int $id = 0;

    #[Groups([self::GROUP_ADMIN_READ])]
    public int $productId = 0;

    #[Groups([self::GROUP_ADMIN_READ])]
    public string $ref = '';

    #[ApiProperty(description: 'The supplier to order from. Null: no active supplier is linked.')]
    #[Groups([self::GROUP_ADMIN_READ])]
    public ?int $supplierId = null;

    #[Groups([self::GROUP_ADMIN_READ])]
    public ?string $supplierName = null;

    /** @var list<int> */
    #[ApiProperty(description: 'The suppliers the line may be ordered from instead, by id, the one to order from first.')]
    #[Groups([self::GROUP_ADMIN_READ])]
    public array $linkedSupplierIds = [];

    #[ApiProperty(description: 'The general stock, below zero when sold ahead.')]
    #[Groups([self::GROUP_ADMIN_READ])]
    public float $stock = 0.0;

    #[Groups([self::GROUP_ADMIN_READ])]
    public float $lowStockThreshold = 0.0;

    #[ApiProperty(description: 'On order: what the sent or partially received supplier orders still bring, drafts excluded.')]
    #[Groups([self::GROUP_ADMIN_READ])]
    public float $expectedQuantity = 0.0;

    #[ApiProperty(description: 'In draft: what the draft supplier orders bring, not ordered yet and not part of the on order quantity.')]
    #[Groups([self::GROUP_ADMIN_READ])]
    public float $expectedInDraft = 0.0;

    #[Groups([self::GROUP_ADMIN_READ])]
    public float $salesPerDay = 0.0;

    #[ApiProperty(description: 'The lead time retained, in days: of the link, else of the supplier, else the default lead time of the shop (see leadTimeEstimated). Null: unknown with a default of zero days, counted as zero.')]
    #[Groups([self::GROUP_ADMIN_READ])]
    public ?int $leadTimeDays = null;

    #[ApiProperty(description: 'Whether leadTimeDays is the default lead time of the shop, neither the link nor the supplier having one.')]
    #[Groups([self::GROUP_ADMIN_READ])]
    public bool $leadTimeEstimated = false;

    #[ApiProperty(description: 'The safety margin retained, in days of sales: of the supplier, else of the shop.', writable: false)]
    #[Groups([self::GROUP_ADMIN_READ])]
    public int $safetyDays = 0;

    #[ApiProperty(description: 'The day an order placed today arrives, the closures of the supplier skipped (Y-m-d).')]
    #[Groups([self::GROUP_ADMIN_READ])]
    public string $arrivalOn = '';

    #[ApiProperty(description: 'The eve of the next closure of the supplier, when it delays this order (Y-m-d).')]
    #[Groups([self::GROUP_ADMIN_READ])]
    public ?string $orderBefore = null;

    #[ApiProperty(description: 'The sales forecast until the arrival and over the safety days and the coverage days after it.')]
    #[Groups([self::GROUP_ADMIN_READ])]
    public float $neededQuantity = 0.0;

    #[Groups([self::GROUP_ADMIN_READ])]
    public float $proposedQuantity = 0.0;

    #[Groups([self::GROUP_ADMIN_READ])]
    public ?float $minimumQuantity = null;

    #[Groups([self::GROUP_ADMIN_READ])]
    public ?float $packQuantity = null;

    #[Groups([self::GROUP_ADMIN_READ])]
    public ?string $supplierRef = null;

    #[Groups([self::GROUP_ADMIN_READ])]
    #[ApiProperty(
        description: 'Unit price excluding taxes, in the currency of the supplier. Null: not entered. Needs the right on the purchase prices.',
        security: 'is_granted("'.PurchasePriceVoter::VIEW.'")',
    )]
    public ?string $unitPrice = null;
}
