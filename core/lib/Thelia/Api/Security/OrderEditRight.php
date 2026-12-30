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

namespace Thelia\Api\Security;

use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Serializer\Attribute\Groups;
use Thelia\Api\Bridge\Propel\Service\ApiResourcePropelTransformerService;
use Thelia\Api\Resource\Order as OrderResource;
use Thelia\Api\Resource\PropelResourceInterface;
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Core\Security\SecurityContext;
use Thelia\Model\Admin;
use Thelia\Model\AdminLog;
use Thelia\Model\Order;
use Thelia\Model\OrderCouponQuery;
use Thelia\Model\OrderProductQuery;
use Thelia\Model\OrderProductTaxQuery;

/**
 * What an order sells and what it costs is changed with the right to edit orders, as on the
 * screen of the back office; the right on the orders alone moves its status, its references and
 * its addresses.
 *
 * The lines and the coupons are sent back with the order, by their address or in full: they are
 * compared with the stored ones, so that a request that leaves them as they are goes through.
 */
final readonly class OrderEditRight
{
    private const array AMOUNTS_OF_THE_ORDER = ['currencyRate', 'discount', 'postage', 'postageTax', 'postageTaxRuleTitle'];

    /** Written as null, these take an amount away or tell another product: the client has to send them back. */
    private const array NEVER_LEFT_OUT = ['discount', 'productSaleElementsId', 'parent', 'promoPrice', 'promoAmount'];

    public function __construct(
        private Security $security,
        private SecurityContext $securityContext,
        private RequestStack $requestStack,
        private ApiResourcePropelTransformerService $transformer,
    ) {
    }

    /**
     * @throws AccessDeniedHttpException when the request edits the stored order without the right to
     */
    public function checkChange(OrderResource $data, Order $stored): void
    {
        if (!$this->isMissing()) {
            return;
        }

        $isEdited = $this->differs($data, $stored, self::AMOUNTS_OF_THE_ORDER)
            || (self::has($data, 'currency') && $data->getCurrency()->getId() !== $stored->getCurrencyId())
            || $this->listDiffers($data->getOrderProducts(), OrderProductQuery::create()->filterByOrderId($stored->getId())->find())
            || $this->listDiffers($data->getOrderCoupons(), OrderCouponQuery::create()->filterByOrderId($stored->getId())->find());

        if ($isEdited) {
            $this->refuse();
        }
    }

    /**
     * Placing an order is not editing one, unless it takes the lines of another.
     *
     * @throws AccessDeniedHttpException
     */
    public function checkCreation(OrderResource $data): void
    {
        foreach ([...$data->getOrderProducts(), ...$data->getOrderCoupons()] as $row) {
            if (null !== $row->getId() && $this->isMissing()) {
                $this->refuse();
            }
        }
    }

    private function isMissing(): bool
    {
        $admin = $this->security->getUser();

        return $admin instanceof Admin
            && !$this->securityContext->isUserGranted(['ADMIN'], [AdminResources::ORDER_EDIT], [], [AccessManager::UPDATE], $admin);
    }

    private function refuse(): never
    {
        $request = $this->requestStack->getCurrentRequest();
        $admin = $this->security->getUser();

        if (null !== $request && $admin instanceof Admin) {
            AdminLog::append(
                AdminResources::ORDER_EDIT,
                AccessManager::UPDATE,
                \sprintf('Admin API: user is not granted for resource [%s] with access [%s]', AdminResources::ORDER_EDIT, AccessManager::UPDATE),
                $request,
                $admin,
            );
        }

        throw new AccessDeniedHttpException('You are not allowed to change the lines, the coupons or the amounts of an order.');
    }

    /**
     * @param array<PropelResourceInterface> $sent
     * @param iterable<object>               $stored
     */
    private function listDiffers(array $sent, iterable $stored): bool
    {
        $storedById = [];

        foreach ($stored as $row) {
            $storedById[$row->getId()] = $row;
        }

        foreach ($sent as $row) {
            $storedRow = $storedById[$row->getId()] ?? null;

            // A new row, one of another order, or the same one sent twice.
            if (null === $storedRow || $this->differs($row, $storedRow, $this->writableWithTheOrder($row))) {
                return true;
            }

            unset($storedById[$row->getId()]);

            if (property_exists($row, 'orderProductTaxes')
                && $this->listDiffers($row->getOrderProductTaxes(), OrderProductTaxQuery::create()->filterByOrderProductId($row->getId())->find())) {
                return true;
            }
        }

        // A row left out of the list is deleted.
        return [] !== $storedById;
    }

    /**
     * @param list<string> $properties
     */
    private function differs(PropelResourceInterface $data, object $stored, array $properties): bool
    {
        foreach ($properties as $name) {
            if (!self::has($data, $name)) {
                continue;
            }

            $property = new \ReflectionProperty($data, $name);
            $sent = $property->getValue($data);

            // A client sends back what it read, which is less than what it may write.
            if (null === $sent && !\in_array($name, self::NEVER_LEFT_OUT, true)) {
                continue;
            }

            $kept = $stored->{$this->transformer->resolvePropelGetterName($property)}();

            $differs = match ($property->getType() instanceof \ReflectionNamedType ? $property->getType()->getName() : null) {
                'int', 'float', 'bool' => abs((float) $sent - (float) $kept) >= 0.0000005,
                'string' => $sent !== (string) $kept,
                \DateTime::class => $sent->getTimestamp() !== $kept?->getTimestamp(),
                default => false,
            };

            if ($differs) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    private function writableWithTheOrder(PropelResourceInterface $row): array
    {
        $names = [];

        foreach ((new \ReflectionClass($row))->getProperties() as $property) {
            foreach ($property->getAttributes(Groups::class, \ReflectionAttribute::IS_INSTANCEOF) as $attribute) {
                if (\in_array(OrderResource::GROUP_ADMIN_WRITE, $attribute->newInstance()->getGroups(), true)) {
                    $names[] = $property->getName();
                }
            }
        }

        return $names;
    }

    private static function has(PropelResourceInterface $data, string $property): bool
    {
        return (new \ReflectionProperty($data, $property))->isInitialized($data);
    }
}
