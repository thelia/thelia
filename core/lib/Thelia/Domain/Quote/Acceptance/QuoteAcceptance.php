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

namespace Thelia\Domain\Quote\Acceptance;

use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\Connection\ConnectionInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;
use Thelia\Domain\Catalog\Stock\SellableStock;
use Thelia\Domain\Catalog\Stock\StockReservationService;
use Thelia\Domain\Company\CompanyPermission;
use Thelia\Domain\Company\Service\CompanyPermissionChecker;
use Thelia\Domain\Quote\Exception\QuoteActionRefusedException;
use Thelia\Domain\Quote\Exception\QuoteCurrencyUnavailableException;
use Thelia\Domain\Quote\Exception\QuoteLinesUnavailableException;
use Thelia\Domain\Quote\Exception\UnknownQuoteException;
use Thelia\Domain\Quote\Service\QuoteAccess;
use Thelia\Domain\SaleUnit\SaleUnitContext;
use Thelia\Model\Cart;
use Thelia\Model\CartQuery;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Customer;
use Thelia\Model\ProductSaleElementsQuery;
use Thelia\Model\Quote;
use Thelia\Model\QuoteItem;
use Thelia\Model\QuoteItemQuery;
use Thelia\Model\QuoteRevision;

/**
 * What accepting a quote needs besides the transaction the facade opens: the lock that serialises
 * the acceptances of one quote across the nodes that share the lock store, who may accept, and
 * the cart the buyer pays with.
 */
final readonly class QuoteAcceptance
{
    public const string LOCK_PREFIX = 'thelia.quote.';

    private const float LOCK_TTL_SECONDS = 30.0;

    public function __construct(
        private LockFactory $lockFactory,
        private QuoteAccess $access,
        private CompanyPermissionChecker $permissionChecker,
        private QuoteSellability $sellability,
        private QuoteCartBuilder $cartBuilder,
        private ?SellableStock $sellableStock = null,
        private ?SaleUnitContext $saleUnitContext = null,
        private ?StockReservationService $stockReservation = null,
    ) {
    }

    /**
     * Waits for the acceptance of the same quote that is under way, if any: the second one then
     * reads what the first one wrote.
     */
    public function hold(Quote $quote): LockInterface
    {
        $lock = $this->lockFactory->createLock(self::LOCK_PREFIX.(int) $quote->getId(), self::LOCK_TTL_SECONDS);
        $lock->acquire(true);

        return $lock;
    }

    /**
     * Whoever answers the quote, and, for a buyer of a company, whoever may place orders for it.
     *
     * @throws UnknownQuoteException       when the buyer may not even read the quote
     * @throws QuoteActionRefusedException
     */
    public function assertMayAccept(Customer $buyer, Quote $quote): void
    {
        if (!$this->access->canRead($buyer, $quote)) {
            throw UnknownQuoteException::withId((int) $quote->getId());
        }

        if ($this->access->isCompanySuspended($buyer)) {
            throw QuoteActionRefusedException::companySuspended();
        }

        if (!$this->access->canAnswer($buyer, $quote) || !$this->permissionChecker->can($buyer, CompanyPermission::ORDER_PLACE)) {
            throw QuoteActionRefusedException::notPermitted();
        }
    }

    /**
     * @throws QuoteCurrencyUnavailableException
     * @throws QuoteLinesUnavailableException
     */
    public function assertSellable(Quote $quote, QuoteRevision $revision, ConnectionInterface $connection): void
    {
        $this->sellability->assert(
            $quote,
            [...QuoteItemQuery::create()->filterByQuoteRevisionId($revision->getId())->orderByPosition()->find($connection)],
            $connection,
        );
    }

    /**
     * What the ordinary carts of the buyer hold of the same sale elements would be held against their
     * quote here and at the checkout. The cart that already pays this revision keeps its hold.
     */
    public function releaseTheStockTheBuyerHolds(Quote $quote, QuoteRevision $revision, Customer $buyer, ConnectionInterface $connection): void
    {
        if (null === $this->stockReservation || !$this->stockReservation->isActive()) {
            return;
        }

        $saleElementIds = array_values(array_unique(array_map(
            static fn (QuoteItem $line): int => (int) $line->getProductSaleElementsId(),
            [...QuoteItemQuery::create()->filterByQuoteRevisionId($revision->getId())->find($connection)],
        )));
        $cartIdsOfTheRevision = CartQuery::create()
            ->filterByQuoteId($quote->getId())
            ->filterByQuoteRevision($revision->getNumber())
            ->filterByCustomerId($buyer->getId())
            ->select(['Id'])
            ->find($connection)
            ->getData();

        $this->stockReservation->releaseOrdinaryCartsOf((int) $buyer->getId(), $saleElementIds, array_map('intval', $cartIdsOfTheRevision), $connection);
    }

    /**
     * An accepted quote can only be ordered, as it is: one the stock cannot serve is refused while
     * its quantities can still be negotiated.
     *
     * @throws QuoteLinesUnavailableException with every line the stock does not cover
     */
    public function assertInStock(QuoteRevision $revision, ConnectionInterface $connection): void
    {
        if (null === $this->sellableStock || !ConfigQuery::checkAvailableStock()) {
            return;
        }

        $lines = [...QuoteItemQuery::create()->filterByQuoteRevisionId($revision->getId())->orderByPosition()->find($connection)];
        $saleElements = ProductSaleElementsQuery::create()
            ->filterById(array_map(static fn (QuoteItem $line): int => (int) $line->getProductSaleElementsId(), $lines))
            ->useProductQuery()
                ->filterByVirtual(1, Criteria::NOT_EQUAL)
            ->endUse()
            ->find($connection);
        $sellable = $this->sellableStock->forMany($saleElements, $this->saleUnitContext?->getSaleUnit()?->getId());
        $asked = [];

        foreach ($lines as $line) {
            $asked[(int) $line->getProductSaleElementsId()] = ($asked[(int) $line->getProductSaleElementsId()] ?? 0.0) + (float) $line->getQuantity();
        }

        $short = [];

        foreach ($lines as $line) {
            $saleElementId = (int) $line->getProductSaleElementsId();
            $available = $sellable[$saleElementId] ?? null;

            if (null !== $available && round($asked[$saleElementId] - $available, 6) > 0.0) {
                $short[] = ['reference' => (string) $line->getProductRef(), 'title' => (string) $line->getTitle()];
            }
        }

        if ([] !== $short) {
            throw QuoteLinesUnavailableException::shortOfStock($short);
        }
    }

    public function cartFor(Quote $quote, QuoteRevision $revision, Customer $buyer, ConnectionInterface $connection): Cart
    {
        return $this->cartBuilder->cartFor($quote, $revision, $buyer, $connection);
    }
}
