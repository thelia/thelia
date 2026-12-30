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

namespace Thelia\Tests\Integration\Company;

use PHPUnit\Framework\Attributes\DataProvider;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Domain\Cart\Service\CartAddressService;
use Thelia\Domain\Company\CompanyRoleCode;
use Thelia\Domain\Customer\Service\CustomerAnonymizer;
use Thelia\Model\AddressQuery;
use Thelia\Model\CartAddressQuery;
use Thelia\Model\CompanyQuery;
use Thelia\Model\Customer;
use Thelia\Model\CustomerQuery;
use Thelia\Model\Event\CustomerEvent;
use Thelia\Model\Map\AddressTableMap;
use Thelia\Model\Map\CartAddressTableMap;

/**
 * Deleting the account of a buyer is the same departure as erasing it: the shared addresses
 * go to the administrator who stays, a company never loses the address it invoices while a
 * buyer remains, and a company with nobody left to run it is suspended.
 */
final class CustomerDeletionTest extends AddressTestCase
{
    public function testTheBuyerWhoCreatedTheBillingAddressLeavesItToTheAdministrator(): void
    {
        $company = $this->company();
        $administrator = $this->buyerOf($company, CompanyRoleCode::ADMINISTRATOR);
        $buyer = $this->buyerOf($company);
        $billing = $this->addressOf($buyer, $company, 'Billing');
        $personal = $this->addressOf($buyer, null, 'Home');
        CompanyQuery::create()->filterById($company->getId())->update(['BillingAddressId' => $billing->getId()]);

        $this->deleteAccount($buyer);

        self::assertNull(CustomerQuery::create()->findPk($buyer->getId()));
        self::assertSame($administrator->getId(), AddressQuery::create()->findPk($billing->getId())?->getCustomerId());
        self::assertSame($billing->getId(), CompanyQuery::create()->findPk($company->getId())?->getBillingAddressId());
        self::assertNull(AddressQuery::create()->findPk($personal->getId()), 'The personal address goes with the account.');
        self::assertSame(1, CompanyQuery::create()->findPk($company->getId())?->getActive());
    }

    public function testTheLastAdministratorDeletedLeavesTheCompanyToTheOldestBuyer(): void
    {
        $company = $this->company();
        $administrator = $this->buyerOf($company, CompanyRoleCode::ADMINISTRATOR);
        $first = $this->buyerOf($company);
        $second = $this->buyerOf($company);
        $billing = $this->addressOf($administrator, $company, 'Billing');
        CompanyQuery::create()->filterById($company->getId())->update(['BillingAddressId' => $billing->getId()]);

        $this->deleteAccount($administrator);

        self::assertNull(CustomerQuery::create()->findPk($administrator->getId()));
        self::assertSame(CompanyRoleCode::ADMINISTRATOR, $this->buyerRow($first)?->getCompanyRole()?->getCode());
        self::assertSame(CompanyRoleCode::BUYER, $this->buyerRow($second)?->getCompanyRole()?->getCode());
        self::assertSame($first->getId(), AddressQuery::create()->findPk($billing->getId())?->getCustomerId());
        self::assertSame($billing->getId(), CompanyQuery::create()->findPk($company->getId())?->getBillingAddressId());
        self::assertSame(1, CompanyQuery::create()->findPk($company->getId())?->getActive());
    }

    public function testTheLastBuyerDeletedSuspendsTheCompanyAndErasesItsSharedAddresses(): void
    {
        $company = $this->company();
        $administrator = $this->buyerOf($company, CompanyRoleCode::ADMINISTRATOR);
        $shared = $this->addressOf($administrator, $company, 'Shared');
        $billing = $this->addressOf($administrator, $company, 'Billing');
        CompanyQuery::create()->filterById($company->getId())->update(['BillingAddressId' => $billing->getId()]);

        $this->deleteAccount($administrator);

        $stored = CompanyQuery::create()->findPk($company->getId());
        self::assertNotNull($stored, 'The company stays, with its history.');
        self::assertSame(0, $stored->getActive());
        self::assertNull($stored->getBillingAddressId());

        foreach ([$shared, $billing] as $address) {
            self::assertNull(AddressQuery::create()->findPk($address->getId()));
        }
    }

    #[DataProvider('erasures')]
    public function testTheSharedAddressOfAnErasedBuyerNamesTheAdministratorWhoTakesIt(bool $anonymized): void
    {
        $company = $this->company();
        $administrator = $this->buyerOf($company, CompanyRoleCode::ADMINISTRATOR);
        $administrator->setFirstname('Ada')->setLastname('Keeper')->save();
        $colleague = $this->buyerOf($company);
        $buyer = $this->buyerOf($company);
        $shared = $this->addressOf($buyer, $company, 'Warehouse');
        $shared->setFirstname('Erased')->setLastname('Person')->setPhone('0102030405')->setCellphone('0607080910')->setAddress1('1 quai du Port')->save();
        $copy = $this->getService(CartAddressService::class)->getOrCreateCartAddressFromAddress($shared);
        $this->cartOf($colleague)->setAddressDeliveryId($copy->getId())->save();

        if ($anonymized) {
            $this->getService(CustomerAnonymizer::class)->anonymize($buyer);
        } else {
            $this->deleteAccount($buyer);
        }

        AddressTableMap::clearInstancePool();
        CartAddressTableMap::clearInstancePool();

        foreach ([AddressQuery::create()->findPk($shared->getId()), CartAddressQuery::create()->findPk($copy->getId())] as $address) {
            self::assertSame(['Ada', 'Keeper'], [$address?->getFirstname(), $address?->getLastname()], $address::class);
            self::assertSame(['', ''], [(string) $address->getPhone(), (string) $address->getCellphone()]);
            self::assertSame('1 quai du Port', $address->getAddress1(), 'The company keeps the place.');
        }
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function erasures(): iterable
    {
        yield 'the account is anonymized' => [true];
        yield 'the account is deleted' => [false];
    }

    public function testADetachedBuyerLeavesTheSharedAddressAsItWasWritten(): void
    {
        $company = $this->company();
        $this->buyerOf($company, CompanyRoleCode::ADMINISTRATOR);
        $buyer = $this->buyerOf($company);
        $shared = $this->addressOf($buyer, $company, 'Warehouse');
        $shared->setFirstname('Pat')->setPhone('0102030405')->save();

        $this->facade->detach($buyer);

        self::assertSame(['Pat', '0102030405'], [AddressQuery::create()->findPk($shared->getId())?->getFirstname(), AddressQuery::create()->findPk($shared->getId())?->getPhone()]);
    }

    public function testAnAccountOfNoCompanyIsDeletedAsBefore(): void
    {
        $company = $this->company();
        $administrator = $this->buyerOf($company, CompanyRoleCode::ADMINISTRATOR);
        $shared = $this->addressOf($administrator, $company, 'Shared');
        $customer = $this->customer();
        $home = $this->addressOf($customer, null, 'Home');

        $this->deleteAccount($customer);

        self::assertNull(CustomerQuery::create()->findPk($customer->getId()));
        self::assertNull(AddressQuery::create()->findPk($home->getId()));
        self::assertSame($administrator->getId(), AddressQuery::create()->findPk($shared->getId())?->getCustomerId());
        self::assertSame(CompanyRoleCode::ADMINISTRATOR, $this->buyerRow($administrator)?->getCompanyRole()?->getCode());
        self::assertSame(1, CompanyQuery::create()->findPk($company->getId())?->getActive());
    }

    private function deleteAccount(Customer $customer): void
    {
        $dispatcher = static::getContainer()->get('event_dispatcher');
        \assert($dispatcher instanceof \Symfony\Contracts\EventDispatcher\EventDispatcherInterface);
        $dispatcher->dispatch(new CustomerEvent($customer), TheliaEvents::CUSTOMER_DELETEACCOUNT);
    }
}
