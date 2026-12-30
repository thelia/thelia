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

namespace Thelia\Domain\QuickOrder;

use Propel\Runtime\Propel;
use Thelia\Core\Translation\Translator;
use Thelia\Domain\Cart\CartFacade;
use Thelia\Domain\Cart\DTO\CartItemAddDTO;
use Thelia\Domain\Cart\Exception\NotEnoughStockException;
use Thelia\Domain\Catalog\Bundle\BundleDisplayedStock;
use Thelia\Domain\Catalog\DTO\ReferenceQuantityLines;
use Thelia\Domain\Catalog\Quantity\QuantityScale;
use Thelia\Domain\Catalog\Stock\SellableStock;
use Thelia\Domain\Catalog\Stock\StockReservationService;
use Thelia\Domain\CustomerList\PurchaseListFacade;
use Thelia\Domain\QuickOrder\DTO\QuickOrderLine;
use Thelia\Domain\QuickOrder\DTO\QuickOrderTable;
use Thelia\Domain\QuickOrder\Enum\LineStatus;
use Thelia\Domain\QuickOrder\Exception\QuickOrderCartNotFoundException;
use Thelia\Domain\QuickOrder\Exception\QuickOrderRateLimitedException;
use Thelia\Domain\QuickOrder\Service\QuickOrderLimiter;
use Thelia\Domain\QuickOrder\Service\ReferenceResolver;
use Thelia\Domain\SaleUnit\Stock\SaleUnitAvailableStock;
use Thelia\Domain\Shipping\DestinationRestriction\CartDestinations;
use Thelia\Domain\Shipping\DestinationRestriction\DestinationRestrictionChecker;
use Thelia\Domain\Shipping\DestinationRestriction\RestrictedLine;
use Thelia\Model\Cart;
use Thelia\Model\CartItemQuery;
use Thelia\Model\Currency;
use Thelia\Model\Customer;
use Thelia\Model\Lang;
use Thelia\Model\Map\CartTableMap;
use Thelia\Model\ProductQuery;
use Thelia\Model\ProductSaleElements;
use Thelia\Model\ProductSaleElementsQuery;

/**
 * Ordering by reference: the one entry point the API and the theme call.
 *
 * resolve() writes nothing, which is what lets the buyer review a control table
 * before the cart changes. addToCart() resolves the lines again rather than trust
 * the table the browser holds, then adds the resolved ones through CartFacade, the
 * way a product page does, in one transaction: either every resolved line is in
 * the cart, or none is. A line a destination restriction keeps from the address
 * known for the cart is told before anything is written, and then no line is added. A line is only reported added once the cart holds it: the
 * resolver checks a line against the stock alone, and the cart keeps its quantity
 * without a word when what it already holds leaves too little stock for the rest.
 *
 * Every entry point spends the account's quick order budget before it reads
 * anything, so the API and the theme share one limit and a list of another account
 * costs the same as a list of one's own.
 *
 * Products hidden by a reserved sale follow the customer signed in to the current
 * request, not the customer given here (see ReferenceResolver). Both are the same
 * for the API and the theme.
 */
final readonly class QuickOrderFacade
{
    public function __construct(
        private ReferenceResolver $resolver,
        private CartFacade $cartFacade,
        private PurchaseListFacade $purchaseListFacade,
        private QuickOrderLimiter $limiter,
        private ?DestinationRestrictionChecker $destinationRestrictionChecker = null,
        private ?BundleDisplayedStock $bundleDisplayedStock = null,
        private ?SellableStock $sellableStock = null,
        private ?StockReservationService $stockReservation = null,
        private ?SaleUnitAvailableStock $saleUnitAvailableStock = null,
    ) {
    }

    /**
     * @param Cart|null $cart the cart that would receive the lines: what it already holds of a sale element counts for its tier
     *
     * @throws QuickOrderRateLimitedException
     */
    public function resolve(Customer $customer, ReferenceQuantityLines $lines, Currency $currency, ?Cart $cart = null): QuickOrderTable
    {
        $this->spendBudget($customer);

        return $this->resolver->resolve($customer, $lines, $currency, $cart);
    }

    /**
     * Loads a purchase list into the control table, in the format resolve() answers.
     *
     * @throws QuickOrderRateLimitedException
     * @throws \Thelia\Domain\CustomerList\Exception\PurchaseListNotFoundException
     */
    public function resolvePurchaseList(Customer $customer, int $listId, Currency $currency): QuickOrderTable
    {
        $this->spendBudget($customer);

        return $this->resolver->resolve(
            $customer,
            new ReferenceQuantityLines($this->purchaseListFacade->linesToLoad($customer, $listId)),
            $currency,
        );
    }

    /**
     * @throws QuickOrderRateLimitedException
     * @throws QuickOrderCartNotFoundException
     */
    public function addToCart(Customer $customer, Cart $cart, ReferenceQuantityLines $lines): QuickOrderTable
    {
        $this->spendBudget($customer);

        if ((int) $cart->getCustomerId() !== (int) $customer->getId()) {
            throw new QuickOrderCartNotFoundException('Cart not found.');
        }

        $table = $this->resolver->resolve($customer, $lines, $cart->getCurrency() ?? Currency::getDefaultCurrency(), $cart);

        // Every resolved line is judged before the first one is written: a line the
        // destination refuses leaves the cart as it was, the others included.
        $refusals = $this->destinationRefusalsOf($cart, $table);

        if ([] !== $refusals) {
            return new QuickOrderTable(array_map(
                static fn (QuickOrderLine $line): QuickOrderLine => LineStatus::Resolved === $line->status && isset($refusals[(int) $line->productId])
                    ? $line->refusedByTheDestination($refusals[(int) $line->productId]->reason)
                    : $line,
                $table->lines,
            ));
        }

        $connection = Propel::getWriteConnection(CartTableMap::DATABASE_NAME);
        $connection->beginTransaction();

        try {
            $tableLines = [];
            $inCart = $this->quantitiesIn($cart);

            foreach ($table->lines as $line) {
                if (LineStatus::Resolved !== $line->status) {
                    $tableLines[] = $line;

                    continue;
                }

                try {
                    $item = $this->cartFacade->addItem(new CartItemAddDTO(
                        $cart,
                        (int) $line->productId,
                        (int) $line->productSaleElementsId,
                        $line->quantity,
                    ));
                } catch (NotEnoughStockException $refusal) {
                    // The resolver judged the line on the stock it read: an earlier line of the table
                    // or another buyer used it since. The control table tells what is left, the
                    // other lines go on.
                    if (1 !== (int) ProductQuery::create()->findPk((int) $line->productId)?->getIsBundle()) {
                        $held = $this->quantityHeldBy($cart, $line);
                        $tableLines[] = $line->refusedByTheCart($this->sellableFor(
                            ProductSaleElementsQuery::create()->findPk((int) $line->productSaleElementsId) ?? throw $refusal,
                            $cart,
                            $held + $line->quantity,
                            null,
                        ) - $held);

                        continue;
                    }

                    // A bundle: what is left of its components.
                    $tableLines[] = $line->refusedByTheCart($this->bundleStockLeftFor($cart, $line));

                    continue;
                }

                $before = $inCart[(int) $item->getId()] ?? 0.0;
                $inCart[(int) $item->getId()] = (float) $item->getQuantity();

                // Judged in millionths, as the cart rounds the sum (CartItem::addQuantity):
                // 0.3 - 0.1 is not 0.2 in floats.
                $tableLines[] = QuantityScale::micro($inCart[(int) $item->getId()] - $before) >= QuantityScale::micro($line->quantity)
                    ? $line->markAdded()
                    : $line->refusedByTheCart($this->sellableFor($item->getProductSaleElements(), $cart, $before + $line->quantity, (int) $item->getId()) - $before);
            }

            $connection->commit();
        } catch (\Throwable $throwable) {
            $connection->rollBack();

            throw $throwable;
        }

        // Once the lines are committed, in a transaction of its own (StockReservationService).
        $this->stockReservation?->holdAfterCartChange($cart);

        return new QuickOrderTable($tableLines);
    }

    /**
     * What the components of a bundle can still supply for a line the cart refused: the
     * bundles they allow, less the ones the cart already holds of it.
     */
    private function bundleStockLeftFor(Cart $cart, QuickOrderLine $line): float
    {
        if (null === $this->bundleDisplayedStock) {
            return 0.0;
        }

        return max(0.0, (float) ($this->bundleDisplayedStock->forProducts([(int) $line->productId])[(int) $line->productId] ?? 0) - $this->quantityHeldBy($cart, $line));
    }

    /**
     * What the cart holds of the sale element of a line, whatever the number of its own lines.
     */
    private function quantityHeldBy(Cart $cart, QuickOrderLine $line): float
    {
        $held = 0.0;

        foreach (CartItemQuery::create()
            ->filterByCartId($cart->getId())
            ->filterByProductSaleElementsId((int) $line->productSaleElementsId)
            ->find() as $item) {
            $held += (float) $item->getQuantity();
        }

        return $held;
    }

    /**
     * The resolved lines the destination restrictions keep from the cart, judged the way
     * the addition of one product is (CartAdditionDestinationGuard): on the addresses of
     * the cart, or the default address of the customer while the cart has none. One
     * check for the whole table, and none in a shop without active group.
     *
     * @return array<int, RestrictedLine> product id => refusal
     */
    private function destinationRefusalsOf(Cart $cart, QuickOrderTable $table): array
    {
        if (null === $this->destinationRestrictionChecker || !$this->destinationRestrictionChecker->hasActiveGroup()) {
            return [];
        }

        $productIds = [];

        foreach ($table->lines as $line) {
            if (LineStatus::Resolved === $line->status && null !== $line->productId) {
                $productIds[] = $line->productId;
            }
        }

        $refusals = [];

        foreach ($this->destinationRestrictionChecker->violationsForProducts(
            $productIds,
            CartDestinations::delivery($cart, true),
            CartDestinations::billing($cart, true),
            Translator::getInstance()->getLocale() ?: Lang::getDefaultLanguage()->getLocale(),
        ) as $refusal) {
            $refusals[$refusal->productId] = $refusal;
        }

        return $refusals;
    }

    /**
     * The quantity of each line of the cart, by line: the cart (or a module answering
     * CART_FINDITEM) picks the line a sale element is added to, so that line is the one
     * compared before and after.
     *
     * @return array<int, float>
     */
    private function quantitiesIn(Cart $cart): array
    {
        $quantities = [];

        foreach (CartItemQuery::create()->filterByCartId($cart->getId())->find() as $item) {
            $quantities[(int) $item->getId()] = (float) $item->getQuantity();
        }

        return $quantities;
    }

    private function spendBudget(Customer $customer): void
    {
        if (!$this->limiter->allows($customer)) {
            throw new QuickOrderRateLimitedException('Too many quick order requests, please try again in a minute.');
        }
    }

    /**
     * What the cart may still hold of a sale element, below zero stock included when its sale mode
     * allows it and the units its unpaid order took, less what the other carts hold of it, never below
     * zero (SellableStock); 0.0 when it sells without limit, as before.
     *
     * @param int|null $lineId the line the quantity is asked for, null when it counts every line of the sale element
     */
    private function sellableFor(ProductSaleElements $productSaleElements, Cart $cart, float $askedQuantity, ?int $lineId): float
    {
        return ($this->sellableStock ?? SellableStock::withoutReservations())->forPseAskedBy(
            $cart,
            $productSaleElements,
            $askedQuantity,
            $this->saleUnitAvailableStock?->availableQuantity($productSaleElements),
            $lineId,
        ) ?? 0.0;
    }
}
