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

use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Domain\Customer\Exception\CustomerException;
use Thelia\Model\Customer;
use Thelia\Model\CustomerQuery;
use Thelia\Model\Event\CustomerEvent;
use Thelia\Model\OrderQuery;
use Thelia\Model\Quote;
use Thelia\Model\QuoteQuery;

/**
 * A quote the shop sent is the record of what was offered: the account that asked for it is
 * anonymized rather than deleted, since a deletion takes its quotes along, the one a colleague
 * ordered included.
 */
final class QuoteBuyerDeletionTest extends QuoteAcceptanceTestCase
{
    public function testTheAccountWhoseQuoteAColleagueOrderedIsNotDeleted(): void
    {
        [$creator, $colleague, $quote] = $this->quoteOfACompany();
        $order = $this->pay($this->withAddresses($this->quotes->accept($quote, $colleague, 2)), $colleague);

        $this->assertTheDeletionIsRefused($creator);

        self::assertSame(1, QuoteQuery::create()->filterById($quote->getId())->count());
        self::assertSame((int) $quote->getId(), (int) OrderQuery::create()->findPk($order->getId())?->getQuoteId());
    }

    public function testTheAccountWhoseQuoteWasSentIsNotDeleted(): void
    {
        [$creator, , $quote] = $this->quoteOfACompany();

        $this->assertTheDeletionIsRefused($creator);

        self::assertSame(1, QuoteQuery::create()->filterById($quote->getId())->count());
    }

    public function testTheAccountWhoseRequestWasNeverAnsweredIsDeletedWithIt(): void
    {
        $buyer = $this->buyerWithAnAddress();
        $quote = $this->request($buyer);

        $this->deleteAccount($buyer);

        self::assertSame(0, CustomerQuery::create()->filterById($buyer->getId())->count());
        self::assertSame(0, QuoteQuery::create()->filterById($quote->getId())->count());
    }

    /**
     * @return array{Customer, Customer, Quote}
     */
    private function quoteOfACompany(): array
    {
        $company = $this->company();
        $creator = $this->buyerWithAnAddress();
        $colleague = $this->buyerWithAnAddress();
        $this->buyerOf($company, 'buyer', $creator);
        $this->buyerOf($company, 'company_admin', $colleague);

        return [$creator, $colleague, $this->quotedScenario($creator)['quote']];
    }

    private function assertTheDeletionIsRefused(Customer $customer): void
    {
        $refusal = null;

        try {
            $this->deleteAccount($customer);
        } catch (CustomerException $exception) {
            $refusal = $exception;
        }

        self::assertNotNull($refusal, 'The deletion must be refused.');
        self::assertStringContainsString('nonymi', $refusal->getMessage(), 'The refusal names the way out.');
        self::assertSame(1, CustomerQuery::create()->filterById($customer->getId())->count());
    }

    private function deleteAccount(Customer $customer): void
    {
        $this->getService(EventDispatcherInterface::class)->dispatch(new CustomerEvent($customer), TheliaEvents::CUSTOMER_DELETEACCOUNT);
    }
}
