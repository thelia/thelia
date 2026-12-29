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

namespace Thelia\Tests\Integration\Domain\Cart;

use Thelia\Domain\Cart\Service\CartPurger;
use Thelia\Model\Cart;
use Thelia\Model\CartQuery;
use Thelia\Test\ActionIntegrationTestCase;
use Thelia\Tests\Support\Order\RecordsStatements;

/**
 * The purge runs while the shop sells: one statement over every old cart holds them, and the
 * places between them, until it ends, and the visitors who write a cart meanwhile are refused.
 */
final class CartPurgerTest extends ActionIntegrationTestCase
{
    use RecordsStatements;

    private const int LOT = 500;

    public function testTheOldAnonymousCartsAreDeletedByLots(): void
    {
        $this->getService(CartPurger::class)->purgeAnonymousCarts(3000);
        $recent = $this->cart(null, '-10 days');
        $owned = $this->cart((int) $this->factory->customer($this->factory->customerTitle())->getId(), '-4000 days');
        $this->oldCarts(self::LOT + 3, null);
        $deleted = 0;

        $statements = $this->statementsDuring(function () use (&$deleted): void {
            $deleted = $this->getService(CartPurger::class)->purgeAnonymousCarts(3000);
        });

        self::assertSame(self::LOT + 3, $deleted);
        self::assertCount(2, $this->deletionsOfCarts($statements));
        self::assertSame(2, CartQuery::create()->filterById([$recent->getId(), $owned->getId()])->count());
    }

    public function testTheOldCartsOfTheCustomersAreDeletedByLotsAndTheOrderedOnesKept(): void
    {
        $this->getService(CartPurger::class)->purgeCartsWithoutOrder(3000);
        $customer = $this->factory->customer($this->factory->customerTitle());
        $ordered = $this->cart((int) $customer->getId(), '-4000 days');
        $this->factory->order($customer)->setCartId((int) $ordered->getId())->save($this->getPropelConnection());
        $anonymous = $this->cart(null, '-4000 days');
        $this->oldCarts(self::LOT + 3, (int) $customer->getId());
        $deleted = 0;

        $statements = $this->statementsDuring(function () use (&$deleted): void {
            $deleted = $this->getService(CartPurger::class)->purgeCartsWithoutOrder(3000);
        });

        self::assertSame(self::LOT + 3, $deleted);
        self::assertCount(2, $this->deletionsOfCarts($statements));
        self::assertSame(2, CartQuery::create()->filterById([$ordered->getId(), $anonymous->getId()])->count());
    }

    /**
     * @param list<string> $statements
     *
     * @return list<string>
     */
    private function deletionsOfCarts(array $statements): array
    {
        return array_values(array_filter($statements, static fn (string $statement): bool => 1 === preg_match('/\bDELETE FROM `?cart`?\s/i', $statement)));
    }

    private function cart(?int $customerId, string $age): Cart
    {
        $cart = $this->factory->cart();
        $cart->setCustomerId($customerId)->setCreatedAt(new \DateTime($age))->save($this->getPropelConnection());

        return $cart;
    }

    private function oldCarts(int $count, ?int $customerId): void
    {
        $rows = [];

        for ($index = 0; $index < $count; ++$index) {
            $rows[] = \sprintf("('%s', %s, %d, '2001-01-01 00:00:00', '2001-01-01 00:00:00')", uniqid('old-cart-'.$index.'-', true), $customerId ?? 'NULL', $this->factory->currency()->getId());
        }

        $this->getPropelConnection()->exec('INSERT INTO `cart` (`token`, `customer_id`, `currency_id`, `created_at`, `updated_at`) VALUES '.implode(', ', $rows));
    }
}
