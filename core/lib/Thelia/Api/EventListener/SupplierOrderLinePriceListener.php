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

namespace Thelia\Api\EventListener;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Thelia\Api\Bridge\Propel\Event\ModelToResourceEvent;
use Thelia\Api\Resource\SupplierOrder;
use Thelia\Api\Security\PurchasePriceVoter;

/**
 * The lines of a supplier order are read as plain arrays, which the security of a property cannot
 * reach: their unit price is taken out here for whoever does not hold the right on the purchase
 * prices, as SupplierOrderLine::$unitPrice is when a line is read on its own.
 */
final readonly class SupplierOrderLinePriceListener implements EventSubscriberInterface
{
    public function __construct(private AuthorizationCheckerInterface $authorizationChecker)
    {
    }

    public function hidePricesOfTheLines(ModelToResourceEvent $event): void
    {
        $order = $event->getResource();

        if (!$order instanceof SupplierOrder || [] === $order->lines || $this->authorizationChecker->isGranted(PurchasePriceVoter::VIEW)) {
            return;
        }

        $order->lines = array_map(static function (array $line): array {
            unset($line['unitPrice']);

            return $line;
        }, $order->lines);
    }

    public static function getSubscribedEvents(): array
    {
        return [ModelToResourceEvent::AFTER_TRANSFORM => 'hidePricesOfTheLines'];
    }
}
