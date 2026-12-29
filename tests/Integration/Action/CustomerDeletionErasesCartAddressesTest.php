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

namespace Thelia\Tests\Integration\Action;

use PHPUnit\Framework\Attributes\DataProvider;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Model\CartAddressQuery;
use Thelia\Model\CartQuery;
use Thelia\Model\CustomerQuery;
use Thelia\Model\Event\CustomerEvent;
use Thelia\Test\ActionIntegrationTestCase;

/**
 * The addresses chosen in the checkout are copies that name nobody's account: deleting the
 * customer erases them with the cart, instead of leaving a name and a street behind.
 */
final class CustomerDeletionErasesCartAddressesTest extends ActionIntegrationTestCase
{
    #[DataProvider('origins')]
    public function testTheAddressesOfTheCartsGoWithTheAccount(bool $fromTheAddressBook): void
    {
        $customer = $this->factory->customer($this->factory->customerTitle());
        $address = $fromTheAddressBook ? $this->factory->address($customer) : null;
        $delivery = $this->factory->cartAddress($address);
        $invoice = $this->factory->cartAddress($address);
        $cart = $this->factory->cart($customer);
        $cart->setAddressDeliveryId($delivery->getId())->setAddressInvoiceId($invoice->getId())->save();
        $ofSomeoneElse = $this->factory->cartAddress();

        $this->dispatcher->dispatch(new CustomerEvent($customer), TheliaEvents::CUSTOMER_DELETEACCOUNT);

        self::assertSame(0, CustomerQuery::create()->filterById($customer->getId())->count());
        self::assertSame(0, CartQuery::create()->filterById($cart->getId())->count());
        self::assertSame(0, CartAddressQuery::create()->filterById([$delivery->getId(), $invoice->getId()])->count());
        self::assertSame(1, CartAddressQuery::create()->filterById($ofSomeoneElse->getId())->count());
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function origins(): iterable
    {
        yield 'copied from the address book' => [true];
        yield 'typed at the checkout' => [false];
    }
}
