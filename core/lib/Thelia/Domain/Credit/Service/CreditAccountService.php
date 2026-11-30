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

namespace Thelia\Domain\Credit\Service;

use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Domain\Credit\DTO\CreditPosition;
use Thelia\Domain\Credit\Event\CreditAccountEvent;
use Thelia\Domain\Credit\Exception\InvalidCreditOverrideException;
use Thelia\Domain\TradeTerms\TradeTermsResolver;
use Thelia\Model\Admin;
use Thelia\Model\Customer;
use Thelia\Model\CustomerQuery;

/**
 * The credit account of a customer: the limit their trade terms grant, what they owe, what is
 * left, and the two decisions of the shop on it, blocking them and granting a one-off overrun.
 *
 * Only an administrator writes: the front and the shop API never reach these methods, and each
 * one names the administrator, who is kept on the version of the customer (the customer is
 * versioned, so the history of blocks and overruns, with their dates and authors, is the one
 * of the account) and sent with the event. A block removes the payment on account whatever the
 * available is; an overrun is a date, never a flag that would stay on forever, and it ends by
 * itself.
 *
 * The customer is an argument, never read from the security context. What is written is read
 * back from the database, not taken from the object the caller holds, which may be the one of a
 * session serialized when the customer signed in and is left as it is: the caller reloads it.
 */
final readonly class CreditAccountService
{
    public function __construct(
        private TradeTermsResolver $tradeTermsResolver,
        private OutstandingCalculator $outstandingCalculator,
        private EventDispatcherInterface $dispatcher,
    ) {
    }

    /**
     * The limit, the outstanding and the available of the customer, with their block and overrun.
     * The outstanding is the one remembered for the request: a decision that depends on it
     * reads {@see OutstandingCalculator::outstandingWithoutMemo()}, under the lock of the customer.
     */
    public function positionOf(Customer $customer, ?\DateTimeImmutable $now = null): CreditPosition
    {
        $applicable = $this->tradeTermsResolver->for($customer);
        $limit = null === $applicable || null === $applicable->terms->getCreditLimit() ? null : CreditAmount::normalize((string) $applicable->terms->getCreditLimit());
        $outstanding = $this->outstandingCalculator->outstandingOf($customer);

        [$blocked, $overrideUntil] = $this->readState((int) $customer->getId());

        return new CreditPosition(
            limit: $limit,
            outstanding: $outstanding,
            available: null === $limit ? null : CreditAmount::subtract($limit, $outstanding),
            blocked: $blocked,
            overrideUntil: $overrideUntil,
            overrideActive: null !== $overrideUntil && $overrideUntil > ($now ?? new \DateTimeImmutable()),
            tradeTermsId: $applicable?->terms->getId(),
            tradeTermsOrigin: $applicable?->origin,
        );
    }

    /**
     * The limit less the outstanding, null when the customer has no right to pay on account.
     */
    public function availableOf(Customer $customer): ?string
    {
        return $this->positionOf($customer)->available;
    }

    public function block(Customer $customer, Admin $admin): void
    {
        $this->write($customer, $admin, static fn (Customer $stored) => $stored->setCreditBlocked(1), TheliaEvents::CREDIT_ACCOUNT_BLOCK);
    }

    public function unblock(Customer $customer, Admin $admin): void
    {
        $this->write($customer, $admin, static fn (Customer $stored) => $stored->setCreditBlocked(0), TheliaEvents::CREDIT_ACCOUNT_UNBLOCK);
    }

    /**
     * Lets the customer pay on account beyond their limit until the given moment.
     *
     * @throws InvalidCreditOverrideException when the moment is not in the future
     */
    public function grantOverride(Customer $customer, \DateTimeImmutable $until, Admin $admin, ?\DateTimeImmutable $now = null): void
    {
        if ($until <= ($now ?? new \DateTimeImmutable())) {
            throw InvalidCreditOverrideException::endsInThePast($until);
        }

        $this->write(
            $customer,
            $admin,
            static fn (Customer $stored) => $stored->setCreditOverrideUntil($until),
            TheliaEvents::CREDIT_ACCOUNT_OVERRIDE_GRANT,
            $until,
        );
    }

    public function revokeOverride(Customer $customer, Admin $admin): void
    {
        $this->write($customer, $admin, static fn (Customer $stored) => $stored->setCreditOverrideUntil(null), TheliaEvents::CREDIT_ACCOUNT_OVERRIDE_REVOKE);
    }

    /**
     * @param callable(Customer): mixed $change
     */
    private function write(Customer $customer, Admin $admin, callable $change, string $eventName, ?\DateTimeImmutable $until = null): void
    {
        $stored = CustomerQuery::create()->filterById((int) $customer->getId())->findOne()
            ?? throw new \InvalidArgumentException(\sprintf('There is no customer %d.', (int) $customer->getId()));

        $change($stored);
        $stored->setVersionCreatedBy($admin->getLogin())->save();

        $this->dispatcher->dispatch(new CreditAccountEvent($stored, $admin, $until), $eventName);
    }

    /**
     * @return array{bool, \DateTimeImmutable|null}
     */
    private function readState(int $customerId): array
    {
        /** @var array{CreditBlocked: int|string, CreditOverrideUntil: string|null}|null $row */
        $row = CustomerQuery::create()
            ->filterById($customerId)
            ->select(['CreditBlocked', 'CreditOverrideUntil'])
            ->findOne();

        if (null === $row) {
            return [false, null];
        }

        return [
            1 === (int) $row['CreditBlocked'],
            null === $row['CreditOverrideUntil'] ? null : new \DateTimeImmutable((string) $row['CreditOverrideUntil']),
        ];
    }
}
