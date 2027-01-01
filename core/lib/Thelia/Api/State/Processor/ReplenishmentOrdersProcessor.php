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
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Thelia\Domain\Purchasing\Replenishment\ReplenishmentDraftCreator;
use Thelia\Domain\Purchasing\SupplierOrder\Exception\SupplierOrderRefusedException;
use Thelia\Model\Admin;
use Thelia\Model\Lang;
use Thelia\Model\SupplierOrder;

/**
 * Creates the draft supplier orders of the replenishment: the body is read field by field, then
 * handed to ReplenishmentDraftCreator. A supplier, a product sale element or a quantity the
 * purchasing services refuse gives a 422 with the reason.
 *
 * The answer lists the drafts created: id, reference, supplier and number of lines.
 *
 * @implements ProcessorInterface<mixed, JsonResponse>
 */
final readonly class ReplenishmentOrdersProcessor implements ProcessorInterface
{
    private const int MAXIMUM_LINES = 5000;

    public function __construct(
        private ReplenishmentDraftCreator $creator,
        private RequestStack $requestStack,
        private Security $security,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): JsonResponse
    {
        $body = $this->body();
        $quantities = self::quantities($body['orders'] ?? null);

        try {
            $drafts = $this->creator->createDrafts($quantities, $this->locale($body['locale'] ?? null));
        } catch (SupplierOrderRefusedException $exception) {
            throw new UnprocessableEntityHttpException($exception->getMessage(), $exception);
        }

        return new JsonResponse(['supplierOrders' => array_map(static fn (SupplierOrder $draft): array => [
            'id' => (int) $draft->getId(),
            'ref' => (string) $draft->getRef(),
            'supplierId' => (int) $draft->getSupplierId(),
            'lineCount' => $draft->countSupplierOrderLines(),
        ], $drafts)], JsonResponse::HTTP_CREATED);
    }

    /**
     * @return array<int, array<int, float>>
     */
    private static function quantities(mixed $orders): array
    {
        if (!\is_array($orders) || !array_is_list($orders) || [] === $orders) {
            throw new UnprocessableEntityHttpException('"orders" is a list of {supplierId, lines}.');
        }

        $quantities = [];
        $count = 0;

        foreach ($orders as $order) {
            $supplierId = \is_array($order) ? filter_var($order['supplierId'] ?? null, \FILTER_VALIDATE_INT) : false;
            $lines = \is_array($order) ? ($order['lines'] ?? null) : null;

            if (false === $supplierId || $supplierId < 1 || !\is_array($lines) || !array_is_list($lines)) {
                throw new UnprocessableEntityHttpException('Each order has a "supplierId" and a list of "lines".');
            }

            foreach ($lines as $line) {
                $id = \is_array($line) ? filter_var($line['productSaleElementsId'] ?? null, \FILTER_VALIDATE_INT) : false;
                $quantity = \is_array($line) ? ($line['quantity'] ?? null) : null;

                if (false === $id || $id < 1 || (!\is_int($quantity) && !\is_float($quantity)) || $quantity <= 0) {
                    throw new UnprocessableEntityHttpException('Each line has a "productSaleElementsId" and a "quantity" above zero.');
                }

                if (++$count > self::MAXIMUM_LINES) {
                    throw new UnprocessableEntityHttpException(\sprintf('At most %d lines at once.', self::MAXIMUM_LINES));
                }

                $quantities[$supplierId][$id] = ($quantities[$supplierId][$id] ?? 0.0) + (float) $quantity;
            }
        }

        return $quantities;
    }

    /**
     * The language the titles of the lines are frozen in: the one asked, or the one of the
     * administrator, or the shop's.
     */
    private function locale(mixed $asked): string
    {
        if (null !== $asked) {
            if (!\is_string($asked) || 1 !== preg_match('/^[a-z]{2}_[A-Z]{2}$/', $asked)) {
                throw new UnprocessableEntityHttpException('"locale" is a locale such as fr_FR.');
            }

            return $asked;
        }

        $user = $this->security->getUser();
        $locale = $user instanceof Admin ? (string) $user->getLocale() : '';

        return '' !== $locale ? $locale : (string) Lang::getDefaultLanguage()->getLocale();
    }

    /**
     * @return array<string, mixed>
     */
    private function body(): array
    {
        $content = trim((string) $this->requestStack->getCurrentRequest()?->getContent());

        try {
            $decoded = json_decode('' === $content ? '{}' : $content, true, 8, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new BadRequestHttpException('The body is not valid JSON.');
        }

        if (!\is_array($decoded) || ([] !== $decoded && array_is_list($decoded))) {
            throw new BadRequestHttpException('The body is a JSON object.');
        }

        $unknown = array_diff(array_map(strval(...), array_keys($decoded)), ['orders', 'locale']);

        if ([] !== $unknown) {
            throw new UnprocessableEntityHttpException(\sprintf('"%s" is not a field of this operation.', reset($unknown)));
        }

        return $decoded;
    }
}
