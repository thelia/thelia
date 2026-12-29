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

namespace Thelia\Domain\Credit\Checkout\Service;

use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Exception\PropelException;
use Thelia\Core\Security\User\UserInterface;
use Thelia\Domain\Credit\Checkout\DTO\CreditPlacementHold;
use Thelia\Domain\Credit\Checkout\Exception\CreditAccountBlockedException;
use Thelia\Domain\Credit\Checkout\Exception\CreditLimitExceededException;
use Thelia\Domain\Credit\Checkout\Exception\CreditOrderRefusedException;
use Thelia\Domain\Credit\Checkout\Exception\OnAccountNotEntitledException;
use Thelia\Domain\Credit\Service\CreditAccountService;
use Thelia\Domain\Credit\Service\CreditAmount;
use Thelia\Domain\Credit\Service\OnAccountModules;
use Thelia\Domain\Credit\Service\OutstandingCalculator;
use Thelia\Domain\TradeTerms\TradeTermsResolver;
use Thelia\Model\CustomerQuery;
use Thelia\Model\Order;

/**
 * What the placement of an order paid on account asks of the credit of its buyer, inside the
 * transaction the order is written in.
 *
 * The checkout judged the cart a moment before, outside any lock ({@see \Thelia\Domain\Credit\Checkout\OnAccountCreditStepProvider}):
 * two carts of the same buyer can both pass it. The row of the customer is therefore locked
 * first, by its primary key and before the transaction reads anything it does not lock, so that
 * its view of the database is taken once the other placements of that buyer are over (the
 * precedent of {@see \Thelia\Domain\Company\Checkout\Service\CompanyPlacementGuard}: the row is
 * the one the credit of the buyer hangs on, so a lock of the application, which would not cover a
 * second node, is not needed). The outstanding is then read again, without the memory of the
 * request, and the order is judged on its own amount; a refusal rolls the order back. An
 * order that stands is counted in the outstanding in the same transaction, so there is no
 * moment where it exists unflagged.
 *
 * Judged only for a placement made for a buyer at the keyboard: an order written from the back
 * office, or the installment of a subscription, is flagged and not bound by the limit.
 */
final readonly class CreditPlacementGuard
{
    public function __construct(
        private OnAccountModules $onAccountModules,
        private TradeTermsResolver $tradeTermsResolver,
        private OutstandingCalculator $outstandingCalculator,
        private CreditAccountService $creditAccount,
    ) {
    }

    /**
     * Before the transaction: whether the order is paid on account, and by whom. Nothing is read
     * for an order paid another way.
     */
    public function prepare(UserInterface $customer, ?int $paymentModuleId, bool $atTheKeyboard): ?CreditPlacementHold
    {
        if (null === $customer->getId() || !$this->onAccountModules->isOnAccount($paymentModuleId)) {
            return null;
        }

        return new CreditPlacementHold((int) $customer->getId(), $atTheKeyboard);
    }

    /**
     * First statements of the transaction, after the lock of the company when there is one.
     */
    public function lock(CreditPlacementHold $hold, ConnectionInterface $connection): void
    {
        if (!$hold->judged) {
            return;
        }

        $statement = $connection->prepare('SELECT `id` FROM `customer` WHERE `id` = :id FOR UPDATE');
        $statement->bindValue(':id', $hold->customerId, \PDO::PARAM_INT);
        $statement->execute();
    }

    /**
     * Judges the order that was just written, lines included, then counts it in the outstanding.
     *
     * Read once its payment parts are written: when instant means (a gift card) pay the whole
     * order, one of them is its payment module and nothing is left to pay on account, so the
     * order is neither judged against the limit nor counted.
     *
     * @throws CreditOrderRefusedException
     * @throws PropelException
     */
    public function verify(CreditPlacementHold $hold, Order $order, ConnectionInterface $connection, ?\DateTimeImmutable $now = null): void
    {
        if (!$this->onAccountModules->isOnAccount($order->getPaymentModuleId())) {
            return;
        }

        if ($hold->judged) {
            $this->judge($hold, $order, $connection, $now);
        }

        $order->setOutstanding(1)->setDisableVersioning(true)->save($connection);

        // Read before the flag, the outstanding the request remembers leaves this order out.
        $this->outstandingCalculator->forget($hold->customerId);
    }

    /**
     * @throws CreditOrderRefusedException
     */
    private function judge(CreditPlacementHold $hold, Order $order, ConnectionInterface $connection, ?\DateTimeImmutable $now): void
    {
        // What the request remembers may be older than the lock: terms, outstanding and block are read again.
        $this->tradeTermsResolver->forget($hold->customerId);
        $this->outstandingCalculator->forget($hold->customerId);

        $customer = CustomerQuery::create()->findPk($hold->customerId, $connection);

        if (null === $customer) {
            throw new OnAccountNotEntitledException();
        }

        $position = $this->creditAccount->positionOf($customer, $now);

        if (!$position->hasCreditRight()) {
            throw new OnAccountNotEntitledException();
        }

        if ($position->blocked) {
            throw new CreditAccountBlockedException();
        }

        if ($position->overrideActive || null === $position->available) {
            return;
        }

        // The order is not counted yet (it is flagged once judged): what is left of it on account,
        // the share of the instant means taken off, comes on top of the outstanding.
        $rate = (float) $order->getCurrencyRate();
        $amount = number_format((float) $this->outstandingCalculator->balanceLeftOnAccount((int) $order->getId(), $connection) / ($rate > 0 ? $rate : 1.0), 6, '.', '');

        if (CreditAmount::compare($amount, '0') > 0 && CreditAmount::compare($amount, $position->available) > 0) {
            throw new CreditLimitExceededException();
        }
    }
}
