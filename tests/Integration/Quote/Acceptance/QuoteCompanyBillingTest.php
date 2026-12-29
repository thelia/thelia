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

namespace Thelia\Tests\Integration\Quote\Acceptance;

use Thelia\Domain\Quote\DTO\QuoteRequestInput;
use Thelia\Model\Address;
use Thelia\Model\Cart;
use Thelia\Model\Company;
use Thelia\Model\Country;
use Thelia\Model\Customer;

/**
 * The order of a buyer of a company that has a billing address is invoiced there: the quote says
 * so from the start, and so does the cart it is paid with.
 */
final class QuoteCompanyBillingTest extends QuoteAcceptanceTestCase
{
    public function testARequestIsWrittenWithTheBillingAddressOfTheCompany(): void
    {
        [$buyer, $company, $own] = $this->buyerOfACompany();
        $cart = $this->cartOf($buyer, [[$this->product('100', 'Product A'), 1.0, '100']]);

        $quote = $this->quotes->requestFromCart($cart, $buyer, new QuoteRequestInput(invoiceAddressId: (int) $own->getId(), deliveryAddressId: (int) $own->getId()));

        self::assertSame([$company->getBillingAddressId(), $own->getId()], [$quote->getInvoiceAddressId(), $quote->getDeliveryAddressId()]);
    }

    public function testAQuoteTheShopStartsIsWrittenWithTheBillingAddressOfTheCompany(): void
    {
        [$buyer, $company] = $this->buyerOfACompany();

        $quote = $this->quotes->createForCustomer($buyer, null);

        self::assertSame($company->getBillingAddressId(), $quote->getInvoiceAddressId());
    }

    public function testTheCartOfAQuoteAlreadyRunningIsBilledToTheCompany(): void
    {
        [$buyer, $company, $own] = $this->buyerOfACompany();
        $quote = $this->quotedScenario($buyer)['quote'];
        // Written before the buyer joined the company, or before it chose its billing address.
        $quote->setInvoiceAddressId((int) $own->getId())->save($this->getPropelConnection());

        $cart = $this->quotes->accept($quote, $buyer, 2);

        self::assertSame($company->getBillingAddressId(), $this->billedTo($cart));
    }

    public function testTheCartAlreadyBuiltFollowsTheBillingAddressTheCompanyChoseSince(): void
    {
        [$buyer, $company] = $this->buyerOfACompany();
        $quote = $this->quotedScenario($buyer)['quote'];
        $first = $this->quotes->accept($quote, $buyer, 2);
        $branch = $this->addressOf($this->customer(), $company, 'Branch');
        $company->setBillingAddressId((int) $branch->getId())->save($this->getPropelConnection());

        $again = $this->quotes->accept($quote, $buyer, 2);

        self::assertSame([$first->getId(), $branch->getId()], [$again->getId(), $this->billedTo($again)]);
    }

    /**
     * @return array{0: Customer, 1: Company, 2: Address} a buyer whose default address is their own
     */
    private function buyerOfACompany(): array
    {
        $company = $this->company();
        $buyer = $this->buyerOf($company);
        $own = $this->fixtures->address($buyer, Country::getDefaultCountry());
        $own->setIsDefault(1)->save($this->getPropelConnection());

        return [$buyer, $company, $own];
    }

    private function billedTo(Cart $cart): ?int
    {
        return $this->reloaded($cart)->getCartAddressRelatedByAddressInvoiceId()?->getAddressId();
    }
}
