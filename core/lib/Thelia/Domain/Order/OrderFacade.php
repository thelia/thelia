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

namespace Thelia\Domain\Order;

use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Exception\PropelException;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Thelia\Core\Security\User\UserInterface;
use Thelia\Domain\Catalog\Bundle\BundleComponentReader;
use Thelia\Domain\Catalog\Bundle\BundleDecimal;
use Thelia\Domain\Catalog\Stock\NoReservedQuantity;
use Thelia\Domain\Catalog\Stock\OutOfStockPolicy;
use Thelia\Domain\Catalog\Stock\PreorderRule;
use Thelia\Domain\Catalog\Stock\SellableStock;
use Thelia\Domain\Catalog\Stock\StockLevelAnnouncer;
use Thelia\Domain\Catalog\Stock\StockReservationService;
use Thelia\Domain\Checkout\Service\ConsentAnswerStoreInterface;
use Thelia\Domain\Checkout\Service\ConsentProvider;
use Thelia\Domain\Company\Checkout\Exception\CompanyOrderRefusedException;
use Thelia\Domain\Company\Checkout\Service\CompanyBillingAddressImposer;
use Thelia\Domain\Company\Checkout\Service\CompanyPlacementGuard;
use Thelia\Domain\Credit\Checkout\Exception\CreditOrderRefusedException;
use Thelia\Domain\Credit\Checkout\Service\CreditPlacementGuard;
use Thelia\Domain\Order\Exception\BundleLineNotOrderableException;
use Thelia\Domain\Order\Exception\CartAlreadyOrderedException;
use Thelia\Domain\Order\Exception\OrderPlacementConflictException;
use Thelia\Domain\Order\Exception\StockShortageException;
use Thelia\Domain\Order\Exception\StockTakeRefusedException;
use Thelia\Domain\Order\Service\BundleOrderComponent;
use Thelia\Domain\Order\Service\BundleOrderPlanner;
use Thelia\Domain\Order\Service\GiftWrappingLineFactory;
use Thelia\Domain\Order\Service\OrderAddressPersister;
use Thelia\Domain\Order\Service\OrderFactory;
use Thelia\Domain\Order\Service\OrderHistoryRecorder;
use Thelia\Domain\Order\Service\OrderProductFactory;
use Thelia\Domain\Order\Service\OrderRefGeneratorInterface;
use Thelia\Domain\Order\Service\OrderTransactionManager;
use Thelia\Domain\Order\Service\PackPreorder;
use Thelia\Domain\Order\Service\StockDecrementer;
use Thelia\Domain\Order\Service\StockMovement;
use Thelia\Domain\Order\Service\StockPolicy;
use Thelia\Domain\Order\Service\StockTake;
use Thelia\Domain\Order\Service\TaxProvider;
use Thelia\Domain\Order\Service\TranslationProvider;
use Thelia\Domain\Order\Service\VirtualProductContext;
use Thelia\Domain\Order\Service\VirtualProductHandler;
use Thelia\Domain\Order\StatusAction\StockOperationActionResolver;
use Thelia\Domain\OrderApproval\Service\OrderApprovalPlacement;
use Thelia\Domain\Payment\Enum\OrderPaymentPartState;
use Thelia\Domain\Payment\Exception\PaymentCompositionRefusedException;
use Thelia\Domain\Payment\OrderPaymentComposer;
use Thelia\Domain\Quote\Acceptance\QuotePlacement;
use Thelia\Domain\SaleUnit\SaleUnitContext;
use Thelia\Domain\SaleUnit\Stock\SaleUnitAvailableStock;
use Thelia\Domain\SaleUnit\Stock\SaleUnitStockResolver;
use Thelia\Domain\Shared\Database\LockConflictDetector;
use Thelia\Domain\Shipping\DeliveryDate\Service\DeliverySlotBooker;
use Thelia\Domain\Shipping\Service\PostageTaxBreakdownCalculator;
use Thelia\Domain\Taxation\Service\ExemptedVatCalculator;
use Thelia\Domain\Taxation\Service\TaxationCountryResolver;
use Thelia\Exception\TheliaProcessException;
use Thelia\Model\Cart as CartModel;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Country;
use Thelia\Model\Currency as CurrencyModel;
use Thelia\Model\Lang as LangModel;
use Thelia\Model\Order as ModelOrder;
use Thelia\Model\OrderAddressQuery;
use Thelia\Model\OrderConsent;
use Thelia\Model\OrderPaymentPart;
use Thelia\Model\OrderPostageTax;
use Thelia\Model\OrderProduct;
use Thelia\Model\OrderProductTax;
use Thelia\Model\OrderQuery;
use Thelia\Model\OrderStatusQuery;
use Thelia\Model\Product;
use Thelia\Model\ProductSaleElements;

readonly class OrderFacade
{
    private SellableStock $sellableStock;

    public function __construct(
        private OrderTransactionManager $orderTransactionManager,
        private OrderFactory $orderFactory,
        private OrderAddressPersister $orderAddressPersister,
        private TranslationProvider $translationProvider,
        private VirtualProductHandler $virtualProductHandler,
        private StockPolicy $stockPolicy,
        private TaxProvider $taxProvider,
        private OrderProductFactory $orderProductFactory,
        private OrderRefGeneratorInterface $orderRefGenerator,
        private StockDecrementer $stockDecrementer,
        private PostageTaxBreakdownCalculator $postageTaxBreakdownCalculator,
        private ConsentProvider $consentProvider,
        private ConsentAnswerStoreInterface $consentAnswers,
        private RequestStack $requestStack,
        private GiftWrappingLineFactory $giftWrappingLineFactory,
        private ExemptedVatCalculator $exemptedVatCalculator,
        private DeliverySlotBooker $deliverySlotBooker,
        private SaleUnitContext $saleUnitContext,
        private SaleUnitStockResolver $saleUnitStockResolver,
        private OrderPaymentComposer $orderPaymentComposer,
        private BundleOrderPlanner $bundleOrderPlanner,
        private BundleComponentReader $bundleComponentReader,
        ?SellableStock $sellableStock = null,
        private ?StockReservationService $stockReservation = null,
        private ?StockLevelAnnouncer $stockLevelAnnouncer = null,
        private ?CompanyPlacementGuard $companyPlacement = null,
        private ?CompanyBillingAddressImposer $companyBillingAddress = null,
        private ?CreditPlacementGuard $creditPlacement = null,
        private ?QuotePlacement $quotePlacement = null,
        private ?OrderApprovalPlacement $approvalPlacement = null,
        private ?StockOperationActionResolver $stockActionResolver = null,
        private ?OrderHistoryRecorder $orderHistoryRecorder = null,
    ) {
        // A facade built without them sells as a shop that does not reserve its stock.
        $this->sellableStock = $sellableStock ?? new SellableStock(new NoReservedQuantity(), new SaleUnitAvailableStock($saleUnitContext, $saleUnitStockResolver));
    }

    /**
     * @param bool $useOrderDefinedAddresses if true, the delivery and invoice OrderAddresses will be used instead of creating new OrderAdresses using Order::getChoosenXXXAddress()
     * @param bool $recordConsentAnswers     whether the buyer's consent answers get frozen onto the order. Only the
     *                                       checkout tunnel has answers to freeze: an order created outside of it
     *                                       (the back office, the command line) has no buyer at the keyboard, so
     *                                       there is nothing to record and no session to purge afterwards. Those same
     *                                       placements are the ones the limits of a company buyer apply to: an order
     *                                       written by an administrator or by a subscription is not bound by them.
     *
     * @throws CompanyOrderRefusedException    the company of the buyer does not let them place this order
     * @throws CreditOrderRefusedException     the credit account of the buyer does not let them pay this order on account
     * @throws BundleLineNotOrderableException a pack of the cart whose composition the catalogue no longer holds
     * @throws StockShortageException          a line, or a component of a pack, the stock cannot serve
     * @throws OrderPlacementConflictException another order placed at the same moment broke a lock tie with this one
     * @throws \Exception
     * @throws PropelException
     */
    public function createOrder(
        EventDispatcherInterface $dispatcher,
        ModelOrder $sessionOrder,
        CurrencyModel $currency,
        LangModel $lang,
        CartModel $cart,
        UserInterface $customer,
        bool $useOrderDefinedAddresses = false,
        bool $recordConsentAnswers = true,
    ): ModelOrder {
        if (null === $customer->getId()) {
            throw new TheliaProcessException('Customer identifier is required');
        }
        if (null === $currency->getId()) {
            throw new TheliaProcessException('Currency identifier is required');
        }
        if (null === $lang->getId()) {
            throw new TheliaProcessException('Language identifier is required');
        }
        if (null === $cart->getId()) {
            throw new TheliaProcessException('Cart identifier is required');
        }

        // Fail fast on predictable stock shortages before creating anything.
        // The authoritative guard remains the conditional UPDATE performed by
        // StockDecrementer inside the transaction.
        //
        // The pack lines are read here, once, for that check and for the lines written
        // below: what a pack is made of is what leaves the stock, never the stock of the
        // pack itself.
        $bundleComponents = $this->bundleOrderPlanner->componentsOf($cart->getCartItems());

        // The sale unit the order is stamped with (OrderFactory): the one stock every check, every
        // reservation read and every take of this order stands on.
        $saleUnitId = $this->saleUnitContext->getSaleUnit()?->getId();

        $this->assertCartStockIsAvailable($cart, $bundleComponents, $saleUnitId);

        // When the shop reserves its stock, the rows the order takes from are locked before
        // anything is read in its transaction: the reservations of the other carts are then read
        // as they stand, and a cart holding a unit is never sold to this one.
        $stockRowsToLock = true === $this->stockReservation?->isActive() ? self::stockRowsOf($cart, $bundleComponents) : [];

        // The buyer of a company, when the order is placed for them at the keyboard (the same
        // placements that freeze consent answers): their limits are judged inside the transaction.
        $companyBuyer = $recordConsentAnswers ? $this->companyPlacement?->prepare($customer) : null;

        // The buyer of an order paid on account: counted in the outstanding in the transaction of the
        // order, and judged against their credit under the lock of their account when they are at the keyboard.
        $creditHold = $this->creditPlacement?->prepare($customer, $sessionOrder->getPaymentModuleId(), $recordConsentAnswers);

        // A cart rebuilt from an accepted approval request is ordered as it was approved: in the
        // currency it was frozen in, with the taxes frozen for its lines. Read off the cart: any
        // other cart costs nothing here.
        $approved = $this->approvalPlacement?->prepare($cart);

        if (null !== $approved) {
            $currency = $approved->currency;
        } elseif (null !== $cart->getQuoteId()) {
            // The amounts of a quote are those of the currency it was written in, whatever the
            // buyer reads the shop in since they accepted it.
            $currency = $cart->getCurrency() ?? $currency;
        }

        $connection = $this->orderTransactionManager->begin();

        /** @var list<StockMovement> $stockMovements what the order took from the stock, for the event sent once it is committed */
        $stockMovements = [];
        $quoteBeingOrdered = null;

        try {
            // First of all, before the transaction reads anything it does not lock: its view of the
            // database is then taken once the other placements of this buyer are over, and two
            // carts of the same buyer cannot both pass a limit the first one used up.
            if (null !== $companyBuyer) {
                $this->companyPlacement->lock($companyBuyer, $connection);
            }

            // Then the account of the customer, after the company row: the same order everywhere.
            if (null !== $creditHold) {
                $this->creditPlacement->lock($creditHold, $connection);
            }

            $this->refuseACartThatHasAlreadyBeenOrdered($cart, $connection, $stockRowsToLock);

            // The quote the cart carries, locked and judged before anything else of this transaction reads.
            $quoteBeingOrdered = $this->quotePlacement?->begin($cart, $connection);

            // What the other carts hold of those rows, read once, now that they are locked: the
            // guard of every take and the preorder of every line stand on it.
            $reservedByOtherCarts = null === $this->stockReservation ? [] : $this->stockReservation->reservedByOtherCartsOf(
                $stockRowsToLock,
                $saleUnitId,
                (int) $cart->getId(),
                $connection,
            );

            // The buyer of a company is invoiced to its billing address, before anything reads the
            // invoice address of the cart (the VAT exemption among it).
            if (null !== $companyBuyer && !$useOrderDefinedAddresses) {
                $this->companyBillingAddress?->imposeOn($cart, (int) $customer->getId());
            }

            $placedOrder = $this->orderFactory->createFromSessionOrder($sessionOrder, $currency, $lang, $cart, $customer);

            // The postage the approver saw, whatever the carrier quotes for the cart now.
            if (null !== $approved) {
                $placedOrder
                    ->setPostage($approved->postage)
                    ->setPostageTax($approved->postageTax)
                    ->setPostageTaxRuleTitle($approved->postageTaxRuleTitle);
            }

            // Decided once, here, on the cart that is being turned into an order,
            // and never asked again afterwards: from now on the answer is the
            // vat_exempted the billing address was frozen with.
            //
            // When the order reuses an already-existing OrderAddress instead of
            // one copied from this cart (useOrderDefinedAddresses), nothing
            // guarantees that address still carries a fresh verification: an
            // exemption resolved from today's cart would be frozen onto an
            // invoice address it was never actually checked against.
            $vatExempted = !$useOrderDefinedAddresses && $cart->isVatExempted();

            $taxCountry = $this->orderAddressPersister->prepareOrderAddresses(
                $placedOrder,
                $cart,
                $useOrderDefinedAddresses,
                $vatExempted,
                $connection
            );

            // The country whose rules tax the shipped goods and the postage is kept on the
            // order, and a line that is not shipped is taxed where the order is invoiced:
            // a declaration made months later reads them instead of today's rules. An exempt
            // sale follows no regime: the buyer accounts for the tax in their own country.
            $taxationCountryResolver = TaxationCountryResolver::fromShopConfiguration();
            $placedOrder->setTaxCountry(($vatExempted ? $taxCountry : $taxationCountryResolver->placeFor($taxCountry)->country)->getIsoalpha2());
            $taxState = OrderAddressQuery::create()->findPk($placedOrder->getDeliveryOrderAddressId())?->getState();
            $invoiceAddress = $taxationCountryResolver->regime()->followsTheUnionRules()
                ? OrderAddressQuery::create()->findPk($placedOrder->getInvoiceOrderAddressId())
                : null;

            $quotedPostageTax = (float) $placedOrder->getPostageTax();

            if ($vatExempted) {
                $placedOrder
                    ->setPostage((string) ((float) $placedOrder->getPostage() - (float) $placedOrder->getPostageTax()))
                    ->setPostageTax('0');
            }

            $initialStatus = OrderStatusQuery::getNotPaidStatus();
            $placedOrder->setStatusId($initialStatus?->getId());

            try {
                $placedOrder->save($connection);
            } catch (\Throwable $failure) {
                // A second order for the quote, which the database refused: said as the quote says it.
                throw $this->quotePlacement?->refusalOf($failure) ?? $failure;
            }

            if ($vatExempted) {
                $this->freezeExemptedVat($placedOrder, $cart, $taxCountry, $quotedPostageTax, $connection);
            } else {
                $this->persistPostageTaxBreakdown($placedOrder, $cart, $taxCountry, $lang, $connection);
            }

            if ($recordConsentAnswers) {
                $this->persistConsentAcceptances($placedOrder, $lang, $connection);
            }

            // A stock action fired by entering the initial status takes the stock now, in this
            // transaction, whatever the payment module says: a stock that is gone then refuses the
            // order. Its decision is kept with the order, which every later status change reads.
            // Without one, the payment module decides, as it always did.
            $stockDecidedByAnAction = null === $this->orderHistoryRecorder || null === $initialStatus
                ? null
                : $this->stockActionResolver?->resolveAtCreation($placedOrder);
            $manageStockOnCreation = null !== $stockDecidedByAnAction || $placedOrder->isStockManagedOnOrderCreation($dispatcher);

            $cartItems = $cart->getCartItems();

            // First what the order takes from the stock, all of it, then the lines: the
            // stock rows are locked by the conditional updates in one order, the ascending
            // id of the sale element, whatever the order of the lines and of the items of
            // the packs. Two orders sharing two sale elements then wait on each other
            // instead of each holding the row the other needs.
            $plannedLines = [];
            $stockTakes = [];

            foreach ($cartItems as $cartItem) {
                $product = $cartItem->getProduct();
                $productSaleElements = $cartItem->getProductSaleElements();

                // A pack with no composition is no product: it would leave the stock of its components untouched.
                if (!isset($bundleComponents[(int) $cartItem->getId()])) {
                    BundleOrderPlanner::assertNotABundleLineWithoutComposition($cartItem, $product);
                }

                // Virtual Products
                $virtualContext = $this->virtualProductHandler->resolve(
                    $dispatcher,
                    $placedOrder,
                    $product,
                    $productSaleElements->getId()
                );

                // A pack holds no stock of its own: its components are what is taken from it.
                $components = $bundleComponents[(int) $cartItem->getId()] ?? null;
                $plannedComponents = [];

                if (null === $components) {
                    $stockTakes[] = [$product, $productSaleElements, (float) $cartItem->getQuantity(), $virtualContext, self::lineKey($cartItem)];
                }

                foreach ($components ?? [] as $componentIndex => $component) {
                    $componentContext = $this->virtualProductHandler->resolve(
                        $dispatcher,
                        $placedOrder,
                        $component->product,
                        (int) $component->productSaleElements->getId(),
                    );

                    $stockTakes[] = [$component->product, $component->productSaleElements, $component->quantity, $componentContext, self::lineKey($cartItem, $componentIndex)];
                    $plannedComponents[] = [$component, $componentContext, self::lineKey($cartItem, $componentIndex)];
                }

                $plannedLines[] = [$cartItem, $product, $productSaleElements, $virtualContext, null === $components ? null : $plannedComponents];
            }

            $movementOfLine = $this->takeEverythingFromStock($stockTakes, $manageStockOnCreation, $reservedByOtherCarts, $saleUnitId, $connection);
            $stockMovements = array_values(array_filter($movementOfLine));

            if (null !== $stockDecidedByAnAction && null !== $initialStatus) {
                $this->orderHistoryRecorder?->recordStockDecidedAtCreation((int) $placedOrder->getId(), (string) $initialStatus->getCode(), $stockDecidedByAnAction, $connection);
            }

            // A stock left for the payment moves nothing now, but the confirmation e-mail goes out
            // before it: what is a preorder at this moment is frozen on the line all the same.
            if (!$manageStockOnCreation) {
                foreach ($this->preordersOfUntakenStock($stockTakes, $reservedByOtherCarts, $saleUnitId) as $lineKey => $preorder) {
                    $movementOfLine[$lineKey] ??= $preorder;
                }
            }

            // What the cart held is now sold: the cart no longer holds it, so its units are not
            // counted twice. A stock left for the payment stays held by the cart until the order is
            // paid or cancelled (Action\Order::updateStatus()): nobody else buys it meanwhile.
            if ($manageStockOnCreation) {
                $this->stockReservation?->releaseCart((int) $cart->getId(), $connection);
            }

            // The costs frozen on the lines, read once for the whole order rather than once a line.
            $knownCosts = $this->orderProductFactory->costsOf(self::costedSaleElementsOf($plannedLines));

            foreach ($plannedLines as [$cartItem, $product, $productSaleElements, $virtualContext, $components]) {
                $productI18n = $this->translationProvider->getProductTranslation($lang->getLocale(), $product->getId());

                // Taxes
                $taxRuleI18n = $this->translationProvider->getTaxRuleTranslation($lang->getLocale(), $product->getTaxRuleId());

                // An exempt order is written with no tax line at all rather than with
                // lines worth zero: the totals are read back from those rows, so their
                // absence is what keeps the amounts as invoiced once the buyer's number
                // is revoked or the shop turns the setting off.
                $linePlace = $taxationCountryResolver->placeForLine(1 !== (int) $product->getVirtual(), $taxCountry, $taxState, $invoiceAddress?->getCountry(), $invoiceAddress?->getState());

                $taxDetails = $vatExempted ? [] : $approved?->taxesOf($cartItem) ?? $this->taxProvider->computeTaxesForCartItem(
                    $product,
                    $linePlace->country,
                    (float) $cartItem->getPrice(),
                    (float) $cartItem->getPromoPrice(),
                    $lang->getLocale(),
                    $linePlace->state,
                    $cart->getCurrency(),
                );

                // Create OrderProduct + taxes + attributes
                $lineArguments = [
                    'placedOrder' => $placedOrder,
                    'product' => $product,
                    'productSaleElements' => $productSaleElements,
                    'productI18n' => $productI18n,
                    'cartItem' => $cartItem,
                    'virtualContext' => $virtualContext,
                    'taxRuleI18n' => $taxRuleI18n,
                    'connection' => $connection,
                ];

                // What was a preorder when the stock was taken is frozen on the line. A pack is
                // one when one of its components is, and waits for the latest of their dates.
                if (null === $components) {
                    $orderProduct = $this->orderProductFactory->createOrderProduct(
                        ...$lineArguments,
                        isPreorder: $movementOfLine[self::lineKey($cartItem)]->preorder ?? false,
                        restockDate: $movementOfLine[self::lineKey($cartItem)]?->restockDate,
                        knownCosts: $knownCosts,
                    );
                } else {
                    $packPreorder = PackPreorder::of(array_map(static fn (array $plannedComponent): ?StockMovement => $movementOfLine[$plannedComponent[2]] ?? null, $components));
                    $orderProduct = $this->orderProductFactory->createBundleLine(
                        ...$lineArguments,
                        isPreorder: $packPreorder['isPreorder'],
                        restockDate: $packPreorder['restockDate'],
                        componentQuantities: self::componentQuantitiesOf($components),
                        knownCosts: $knownCosts,
                    );
                }

                /** @var OrderProductTax $tax */
                foreach ($taxDetails as $tax) {
                    $tax->setOrderProductId($orderProduct->getId());
                    $tax->save($connection);
                }

                $this->orderProductFactory->persistAttributeCombinations(
                    $orderProduct,
                    $productSaleElements,
                    $lang->getLocale(),
                    $connection
                );

                foreach ($components ?? [] as [$component, $componentContext, $componentKey]) {
                    $this->persistBundleComponent($placedOrder, $orderProduct, $component, $componentContext, $lang, $connection, $movementOfLine[$componentKey] ?? null);
                }
            }

            // After the goods, so it reads last on the invoice the way it is charged last:
            // the service the shop is selling beside them. Nothing is written when the
            // buyer picked no wrapping, which is every order placed on a shop that offers
            // none — those orders are byte for byte the orders they were before.
            // An approved cart is wrapped as it was frozen, or not at all when it was not.
            if (null !== $approved) {
                if (null !== $approved->giftWrapping) {
                    $this->giftWrappingLineFactory->createFrozen($placedOrder, $approved->giftWrapping, $connection);
                }
            } else {
                $this->giftWrappingLineFactory->createFor(
                    $placedOrder,
                    $cart,
                    $taxCountry,
                    $taxState,
                    (string) $lang->getLocale(),
                    $connection,
                    $vatExempted,
                );
            }

            // The order is whole: judged on its own amount and on what the buyer ordered before it
            // over the period. A refusal rolls everything back, before the slot is taken.
            if (null !== $companyBuyer) {
                $this->companyPlacement->verify($companyBuyer, $placedOrder, $connection, null !== $approved);
            }

            // The place in the delivery slot, taken by a conditional update like the stock
            // above: the guard that ran before the transaction read a count, this is what
            // decides between two buyers racing for the last place. A refusal rolls the
            // whole order back.
            if (null !== $placedOrder->getDeliverySlotId() && null !== $placedOrder->getDeliveryDate()) {
                $this->deliverySlotBooker->book(
                    (int) $placedOrder->getDeliverySlotId(),
                    (string) $placedOrder->getDeliveryDate('Y-m-d'),
                    $connection,
                );
            }

            $this->persistPaymentParts($placedOrder, $cart, $connection);

            // Once the payment module of the order is settled: judged on the outstanding as the lock
            // left it, then counted in it, before the transaction ends.
            if (null !== $creditHold) {
                $this->creditPlacement->verify($creditHold, $placedOrder, $connection);
            }

            // The approved request is this order's, once: a second order of it is rolled back here.
            if (null !== $approved) {
                $this->approvalPlacement?->claim($approved, $placedOrder, $connection);
            }

            // Allocate the ref from the gapless sequence as the very last
            // operation: the counter lock is only held for the commit window,
            // and any earlier failure rolls the increment back with the order.
            $placedOrder
                ->setRef($this->orderRefGenerator->generate($connection))
                ->setDisableVersioning(true)
                ->save($connection);

            // With the order, in its transaction: a refusal anywhere above leaves the quote accepted.
            if (null !== $quoteBeingOrdered) {
                $this->quotePlacement->markOrdered($quoteBeingOrdered, $connection);
            }

            $this->orderTransactionManager->commit($connection);

            if ($recordConsentAnswers) {
                // Only once the answers are on the order: dropped before the commit, a
                // rollback would leave the buyer with boxes to tick again and no way to know it.
                $this->consentAnswers->clear();
            }
        } catch (\Throwable $throwable) {
            $this->orderTransactionManager->rollback($connection);

            // Another order took a lock this one needed and the database broke the tie:
            // nothing of this order stands, and placed again it is judged on what the
            // other one left.
            if (LockConflictDetector::isLockConflict($throwable)) {
                throw new OrderPlacementConflictException($throwable);
            }

            throw $throwable;
        }

        // Once the order is committed, never inside its transaction: a listener that reads
        // the stock, writes, or fails must meet the stock as the order left it.
        $this->announceStockChanges($dispatcher, $stockMovements);

        if (null !== $quoteBeingOrdered) {
            $this->quotePlacement->announce($quoteBeingOrdered, $dispatcher);
        }

        return $placedOrder;
    }

    /**
     * Tells the listeners what the order did to each stock it moved: the shared counter of a sale
     * element, or the own stock of the sale unit (told on its own event). One change per stock,
     * from what it was before the first line to what it is after the last. The order is placed
     * whatever the listeners do: a failure is logged, not thrown.
     *
     * @param list<StockMovement> $stockMovements
     */
    private function announceStockChanges(EventDispatcherInterface $dispatcher, array $stockMovements): void
    {
        $changes = StockMovement::foldIntoChanges($stockMovements);

        // Inside the transaction of a caller, once that one is over, and never when it is rolled back.
        if (null !== $this->stockLevelAnnouncer) {
            $this->stockLevelAnnouncer->announceChanges($changes);

            return;
        }

        StockLevelAnnouncer::tell($dispatcher, $changes);
    }

    /**
     * The sale elements whose stock the order may take from: the lines of products that are not
     * virtual, and the components of the packs, the sale element of a pack holding none.
     *
     * @param array<int, list<BundleOrderComponent>> $bundleComponents the pack lines, by cart line id
     *
     * @return list<int>
     */
    private static function stockRowsOf(CartModel $cart, array $bundleComponents): array
    {
        $ids = [];

        foreach ($cart->getCartItems() as $cartItem) {
            foreach ($bundleComponents[(int) $cartItem->getId()] ?? [] as $component) {
                if (1 !== (int) $component->product->getVirtual()) {
                    $ids[] = (int) $component->productSaleElements->getId();
                }
            }

            if (!isset($bundleComponents[(int) $cartItem->getId()]) && 1 !== (int) $cartItem->getProduct()->getVirtual()) {
                $ids[] = (int) $cartItem->getProductSaleElementsId();
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * The key a line of the order, or one component of a pack line, is known by between the
     * moment its stock is taken and the moment it is written.
     */
    /**
     * The sale elements whose cost the lines of the order freeze: the product of a line, or the
     * components of a pack.
     *
     * @param list<array{0: mixed, 1: mixed, 2: ProductSaleElements, 3: mixed, 4: list<array{0: BundleOrderComponent, 1: VirtualProductContext, 2: string}>|null}> $plannedLines
     *
     * @return list<int>
     */
    private static function costedSaleElementsOf(array $plannedLines): array
    {
        $ids = [];

        foreach ($plannedLines as [, , $productSaleElements, , $components]) {
            if (null === $components) {
                $ids[] = (int) $productSaleElements->getId();

                continue;
            }

            foreach ($components as [$component]) {
                $ids[] = (int) $component->productSaleElements->getId();
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * The quantity of each component sale element in the whole line of a pack, for the cost
     * frozen on that line: a sale element chosen twice in the pack is counted twice.
     *
     * @param list<array{0: BundleOrderComponent, 1: VirtualProductContext, 2: string}> $plannedComponents
     *
     * @return array<int, float>
     */
    private static function componentQuantitiesOf(array $plannedComponents): array
    {
        $quantities = [];

        foreach ($plannedComponents as [$component]) {
            $id = (int) $component->productSaleElements->getId();
            $quantities[$id] = ($quantities[$id] ?? 0.0) + $component->quantity;
        }

        return $quantities;
    }

    private static function lineKey(\Thelia\Model\CartItem $cartItem, ?int $componentIndex = null): string
    {
        return $cartItem->getId().(null === $componentIndex ? '' : ':'.$componentIndex);
    }

    /**
     * What the order is paid with, written in the transaction of the order: the amounts the
     * instant payment modules applied to the cart, then the payment module that charges the
     * rest, all `pending`. Settling them is the payment's business, once the order exists.
     *
     * Composed here again, on the total of the order itself, although the checkout composed
     * it before anything was written: that one is what refuses early and what the
     * fingerprint is taken from, this one is what the parts are written from. When nothing
     * is applied there is nothing to write, and the order is the one an order paid with a
     * single payment module has always been — its payment module is left as it was chosen.
     *
     * The payment module of the order is then the one of the primary part: the provider
     * that charges the balance, or, when the instant means cover the whole order, the last
     * of them.
     *
     * @throws PaymentCompositionRefusedException
     * @throws PropelException
     */
    private function persistPaymentParts(ModelOrder $placedOrder, CartModel $cart, ConnectionInterface $connection): void
    {
        $composition = $this->orderPaymentComposer->composeForOrder($cart, $placedOrder, $placedOrder->getPaymentModuleId());

        foreach ($composition->parts as $plannedPart) {
            (new OrderPaymentPart())
                ->setOrderId($placedOrder->getId())
                ->setPaymentModuleId($plannedPart->moduleId)
                ->setAmount($plannedPart->amount)
                ->setState(OrderPaymentPartState::PENDING->value)
                ->setIsPrimary($plannedPart->isPrimary)
                ->setPosition($plannedPart->position)
                ->save($connection);

            if ($plannedPart->isPrimary) {
                $placedOrder->setPaymentModuleId($plannedPart->moduleId);
            }
        }
    }

    /**
     * The one guarantee that a cart is ordered once, taken inside the transaction the
     * order is written in and before its first row.
     *
     * Everything above this is a narrowing, not a guarantee: the placement re-reads the
     * table before it starts, and it takes a lock — but a lock is only as shared as its
     * store, the shipped default is a file on the local disk, and a second application
     * server reads the very same "no order yet" and writes a second order. Only the
     * database arbitrates between two nodes.
     *
     * The row of the cart is what is locked, and not the orders of that cart. Locking a
     * set of orders that is empty — which is the normal case — takes a gap lock on
     * `cart_id`, and that gap spans the carts either side of it: measured on MariaDB
     * 10.11, `SELECT … WHERE cart_id = 100 FOR UPDATE` blocks the insert of an order for
     * cart 101. Two placements of two different carts would each hold that gap, gap locks
     * being compatible with one another, and each would then wait on the other's insert:
     * a deadlock, produced by the guard, between two requests that have nothing to do with
     * each other. The cart row exists, so locking it is a plain record lock and it
     * serialises exactly the two requests that are about the same cart.
     *
     * The re-read that follows is a consistent read and it is not stale: the read view of
     * a transaction is opened by its first consistent read, and the statement before it is
     * a locking one, which opens none. Measured on the same server — a row committed by
     * another session while this transaction holds a locking read is seen by the plain
     * read that comes after it.
     *
     * The stock rows the order takes from, when the shop reserves its stock, are locked right
     * after the cart and for the same reason: the reservations of the other carts are read
     * after them, in a view that cannot predate a reservation committed meanwhile.
     *
     * A cancelled order is not one: a payment that did not go through takes the order back
     * and leaves the buyer with the cart they still have, and refusing to let them order it
     * again would strand them. That is also why the guard is not a unique index on
     * `cart_id`, which would refuse the second, legitimate order as well.
     *
     * @param list<int> $stockRowsToLock the sale elements whose stock row is locked after the cart
     *
     * @throws CartAlreadyOrderedException when this very cart already carries an order that stands
     * @throws PropelException
     */
    private function refuseACartThatHasAlreadyBeenOrdered(CartModel $cart, ConnectionInterface $connection, array $stockRowsToLock = []): void
    {
        $cartId = (int) $cart->getId();

        $lockTheCart = $connection->prepare('SELECT `id` FROM `cart` WHERE `id` = :cartId FOR UPDATE');
        $lockTheCart->bindValue(':cartId', $cartId, \PDO::PARAM_INT);
        $lockTheCart->execute();

        // A locking read too, so still before the view of the transaction is taken.
        $this->stockReservation?->lockStockRows($stockRowsToLock, $connection);

        $existingOrder = $this->liveOrderOf($cartId, $connection);

        if ($existingOrder instanceof ModelOrder) {
            throw new CartAlreadyOrderedException((int) $existingOrder->getId(), $cartId);
        }
    }

    /**
     * The order of this cart that is still waiting for its payment, when there is one.
     *
     * The same reading as the guard above, taken before the placement starts: a new
     * payment attempt on a cart that already carries an unpaid order either reuses that
     * order or cancels it first, and the guard then lets the cart through. An order that
     * stands but is no longer unpaid — paid, further along, or refunded — is not handed
     * back: the cart is consumed, and the guard is what refuses it. This is the exact
     * complement of the reading Session::hasBeenPaidFor() makes of the same order.
     */
    public function findUnpaidOrderOf(CartModel $cart): ?ModelOrder
    {
        if (null === $cart->getId()) {
            return null;
        }

        $liveOrder = $this->liveOrderOf((int) $cart->getId());

        if (!$liveOrder instanceof ModelOrder) {
            return null;
        }

        // An authorized order is not waiting for a payment either: handing it back would
        // present it to its module again, or cancel it, and reserve the amount twice.
        return $liveOrder->isPaymentSecured() ? null : $liveOrder;
    }

    /**
     * The most recent order of the cart that was not cancelled: the one that stands.
     *
     * Cancelled is read on the effective code of the status, so a status of the shop's
     * own that stands for cancelled excludes the order exactly like the native one. That
     * reading lives in the model, not in a column the query could filter on: the few
     * orders a cart can carry are fetched with their status and sifted here.
     */
    private function liveOrderOf(int $cartId, ?ConnectionInterface $connection = null): ?ModelOrder
    {
        $orders = OrderQuery::create()
            ->filterByCartId($cartId)
            ->joinWithOrderStatus()
            ->orderById(Criteria::DESC)
            ->find($connection);

        foreach ($orders as $order) {
            if (!$order->isCancelled(false)) {
                return $order;
            }
        }

        return null;
    }

    /**
     * Freezes the VAT the order would have carried, so that an invoice under
     * reverse charge can state it.
     *
     * An exempt order writes no tax line at all, and the setting that exempted
     * it can be turned off the next day: nothing of the amount survives unless
     * it is written down here, while the cart it was computed from is still
     * around.
     *
     * @throws PropelException
     */
    private function freezeExemptedVat(
        ModelOrder $placedOrder,
        CartModel $cart,
        Country $taxCountry,
        float $quotedPostageTax,
        ConnectionInterface $connection,
    ): void {
        $invoiceAddress = OrderAddressQuery::create()->findPk($placedOrder->getInvoiceOrderAddressId());

        if (null === $invoiceAddress) {
            return;
        }

        $exemptedVat = $this->exemptedVatCalculator->forCart(
            $cart,
            $taxCountry,
            OrderAddressQuery::create()->findPk($placedOrder->getDeliveryOrderAddressId())?->getState(),
            $quotedPostageTax,
        );

        $invoiceAddress
            ->setVatExemptedAmount((string) $exemptedVat)
            ->save($connection);
    }

    /**
     * Freezes how the postage tax of the order splits between the tax rules its
     * goods follow.
     *
     * Nothing is written when the shop applies a single rule to the postage,
     * which is the default: an order with no line reads as the one rate named
     * in `postage_tax_rule_title`, exactly like every order placed so far.
     *
     * @throws PropelException
     */
    /**
     * Only called for a taxed order: an exempt one carries no postage tax to
     * split, and the strategies that spread it read the tax rules of the goods,
     * which would put a rate back on a carriage that owes none.
     */
    private function persistPostageTaxBreakdown(
        ModelOrder $placedOrder,
        CartModel $cart,
        Country $taxCountry,
        LangModel $lang,
        ConnectionInterface $connection,
    ): void {
        $postageTax = (float) $placedOrder->getPostageTax();
        $untaxedPostage = (float) $placedOrder->getPostage() - $postageTax;

        $lines = $this->postageTaxBreakdownCalculator->splitForOrder(
            $cart,
            $taxCountry,
            OrderAddressQuery::create()->findPk($placedOrder->getDeliveryOrderAddressId())?->getState(),
            $untaxedPostage,
            $postageTax,
            $lang->getLocale(),
        );

        foreach ($lines as $line) {
            (new OrderPostageTax())
                ->setOrderId($placedOrder->getId())
                ->setTitle($line->title)
                ->setDescription($line->description)
                ->setUntaxedAmount((string) $line->untaxedAmount)
                ->setAmount((string) $line->amount)
                ->setTaxRate($line->rate)
                ->setTaxCountry($placedOrder->getTaxCountry())
                ->save($connection);
        }
    }

    /**
     * Freezes what the buyer answered to every consent the shop was asking for.
     *
     * One row per active consent, ticked or not: a refusal is as much of an answer as an
     * acceptance, and an order with no row for an optional consent would later read as
     * an order placed before that consent existed.
     *
     * Everything comes from the answer as it was given — the wording, the long text and
     * the moment the box was answered, held in the session of a buyer walking the screens
     * of a theme or in the request of a caller with none — and nothing is read back from the consent
     * table. That is the whole point: a merchant who rewords a consent between the tick
     * and the payment must not end up with an order stating the buyer agreed to a
     * sentence they never saw. The one legitimate re-read is the consent nobody
     * answered: there is no displayed wording to copy, so the current one goes down
     * against a refusal. The address is the one the answer came from.
     *
     * Only called for orders placed through the checkout tunnel — see the
     * $recordConsentAnswers guard in createOrder(). An order created from the back
     * office or the command line has no buyer answering boxes, so it gets no rows here:
     * writing "declined" against the admin's IP would be a false record, not a proof.
     *
     * @throws PropelException
     */
    private function persistConsentAcceptances(
        ModelOrder $placedOrder,
        LangModel $lang,
        ConnectionInterface $connection,
    ): void {
        $answers = $this->consentAnswers->answers();
        $ipAddress = $this->requestStack->getMainRequest()?->getClientIp();
        $locale = (string) $lang->getLocale();

        foreach ($this->consentProvider->activeConsents() as $consent) {
            $code = (string) $consent->getCode();
            $answer = $answers[$code] ?? null;

            (new OrderConsent())
                ->setOrderId($placedOrder->getId())
                ->setConsentCode($code)
                ->setTitle($answer['title'] ?? $this->consentProvider->title($consent, $locale))
                ->setDescription($answer['description'] ?? $this->consentProvider->description($consent, $locale))
                ->setAccepted(($answer['accepted'] ?? false) ? 1 : 0)
                ->setAnsweredAt($answer['answeredAt'] ?? new \DateTimeImmutable())
                ->setIpAddress($ipAddress)
                ->save($connection);
        }
    }

    /**
     * Read-only pre-check on the whole cart, before any row is written.
     *
     * A line of a product bought on its own is checked on its own, against the stock of its
     * sale element: the check a cart without any pack has always had. A sale element a pack
     * of the cart takes as a component is checked once for everything the cart asks of it,
     * its components and the lines of the same sale element bought alone: they come out of
     * one stock, and checked one at a time each of them would pass while together they do
     * not. A pack line asks for its components, never for the sale element of the pack,
     * which holds no stock.
     *
     * Virtual products are skipped: their stock usage is decided by an event
     * that requires the placed order, so they are handled in the main loop.
     *
     * @param array<int, list<BundleOrderComponent>> $bundleComponents the pack lines, by cart line id
     *
     * @throws StockShortageException
     */
    private function assertCartStockIsAvailable(CartModel $cart, array $bundleComponents, ?int $saleUnitId): void
    {
        if (!ConfigQuery::checkAvailableStock()) {
            return;
        }

        // A cart without a pack is checked as it always was, with the queries it always had.
        if ([] === $bundleComponents) {
            $this->assertStockOfEachLineIsAvailable($cart, $saleUnitId);

            return;
        }

        /** @var array<int, int> $askedByStock in millionths, for the sale elements a pack takes */
        $askedByStock = [];
        /** @var array<int, string> $referenceByStock */
        $referenceByStock = [];
        /** @var list<array{0: int, 1: int, 2: string}> $singleLines sale element, millionths, reference */
        $singleLines = [];

        foreach ($cart->getCartItems() as $cartItem) {
            foreach ($bundleComponents[(int) $cartItem->getId()] ?? [] as $component) {
                if (1 !== $component->product->getVirtual()) {
                    $productSaleElementsId = (int) $component->productSaleElements->getId();
                    $askedByStock[$productSaleElementsId] = ($askedByStock[$productSaleElementsId] ?? 0) + BundleDecimal::toMicro($component->quantity);
                    $referenceByStock[$productSaleElementsId] ??= (string) $component->product->getRef();
                }
            }

            if (isset($bundleComponents[(int) $cartItem->getId()])) {
                continue;
            }

            BundleOrderPlanner::assertNotABundleLineWithoutComposition($cartItem, $cartItem->getProduct());

            if (1 === $cartItem->getProduct()->getVirtual()) {
                continue;
            }

            $singleLines[] = [(int) $cartItem->getProductSaleElementsId(), BundleDecimal::toMicro((float) $cartItem->getQuantity()), (string) $cartItem->getProduct()->getRef()];
        }

        foreach ($singleLines as [$productSaleElementsId, $askedMicro, $reference]) {
            if (isset($askedByStock[$productSaleElementsId])) {
                $askedByStock[$productSaleElementsId] += $askedMicro;
            }
        }

        // One read for every sale element of the cart, the sale unit's own stock included:
        // the one source the cart itself reads.
        $available = $this->bundleComponentReader->read(
            [...array_column($singleLines, 0), ...array_keys($askedByStock)],
            (int) $cart->getId() > 0 ? (int) $cart->getId() : null,
            $saleUnitId,
        );
        $availableQuantity = static fn (int $productSaleElementsId): float => isset($available[$productSaleElementsId])
            ? ($available[$productSaleElementsId]->unlimited ? \INF : $available[$productSaleElementsId]->availableQuantity)
            : 0.0;

        foreach ($singleLines as [$productSaleElementsId, $askedMicro, $reference]) {
            if (!isset($askedByStock[$productSaleElementsId])) {
                $this->stockPolicy->assertStockIsAvailable($askedMicro / BundleDecimal::SCALE, $availableQuantity($productSaleElementsId), $reference);
            }
        }

        foreach ($askedByStock as $productSaleElementsId => $askedMicro) {
            $this->stockPolicy->assertStockIsAvailable($askedMicro / BundleDecimal::SCALE, $availableQuantity($productSaleElementsId), $referenceByStock[$productSaleElementsId]);
        }
    }

    /**
     * The check of a cart without any pack, line by line against the stock of its sale element, the
     * sale elements of the cart read together: one read of the reservations, one of the stock of the
     * sale unit, whatever the number of lines.
     *
     * @throws StockShortageException
     */
    private function assertStockOfEachLineIsAvailable(CartModel $cart, ?int $saleUnitId): void
    {
        /** @var list<\Thelia\Model\CartItem> $lines */
        $lines = [];
        /** @var array<int, ProductSaleElements> $saleElements */
        $saleElements = [];

        foreach ($cart->getCartItems() as $cartItem) {
            // Judged before the stock: the sale element of a pack holds none, and a shortage
            // would hide what is wrong with the line. A pack line holding its composition
            // never reaches here (a cart with one takes the other path).
            BundleOrderPlanner::assertNotABundleLineWithoutComposition($cartItem, $cartItem->getProduct());

            if (1 === $cartItem->getProduct()->getVirtual()) {
                continue;
            }

            $lines[] = $cartItem;
            $saleElements[(int) $cartItem->getProductSaleElementsId()] = $cartItem->getProductSaleElements();
        }

        if ([] === $lines) {
            return;
        }

        $cartId = (int) $cart->getId();
        $sellable = $this->sellableStock->forMany($saleElements, $saleUnitId, $cartId > 0 ? $cartId : null);

        foreach ($lines as $cartItem) {
            $this->stockPolicy->assertStockIsAvailable(
                $cartItem->getQuantity(),
                $sellable[(int) $cartItem->getProductSaleElementsId()] ?? \INF,
                $cartItem->getProduct()->getRef(),
            );
        }
    }

    /**
     * Takes from the stock what the order asks of it, in the ascending id of the sale
     * element (stable for one sale element asked by several lines): the order every
     * placement locks the stock rows in. Each line keeps its own take and its own guard,
     * the check a line of a cart without any pack has always had; what the takes left is read
     * once, after the last one.
     *
     * A stock managed later (at the payment) is not taken: the line keeps the advisory check
     * of the order creation, on the same stock and the same reservations.
     *
     * @param list<array{0: Product, 1: ProductSaleElements, 2: float, 3: VirtualProductContext, 4: string}> $stockTakes           the last entry is the key of the line the take is for
     * @param array<int, float>                                                                              $reservedByOtherCarts what the other carts hold, by sale element, read after the locks
     *
     * @return array<int|string, StockMovement|null> what each take did to the stock, by that key, in the order the stock was taken
     *
     * @throws StockShortageException
     */
    private function takeEverythingFromStock(
        array $stockTakes,
        bool $manageStockOnCreation,
        array $reservedByOtherCarts,
        ?int $saleUnitId,
        ConnectionInterface $connection,
    ): array {
        usort($stockTakes, static fn (array $first, array $second): int => (int) $first[1]->getId() <=> (int) $second[1]->getId());

        $checkAvailableStock = ConfigQuery::checkAvailableStock();
        $movements = [];
        /** @var array<int|string, StockTake> $takes */
        $takes = [];
        /** @var array<int|string, Product> $productOfTake */
        $productOfTake = [];

        foreach ($stockTakes as [$product, $productSaleElements, $quantity, $virtualContext, $lineKey]) {
            $movements[$lineKey] = null;
            $checkStock = $this->stockPolicy->shouldCheckAvailability($checkAvailableStock, $virtualContext->useStock);
            $reserved = $checkStock ? ($reservedByOtherCarts[(int) $productSaleElements->getId()] ?? 0.0) : 0.0;

            if ($this->stockPolicy->shouldDecrementStock($manageStockOnCreation, $virtualContext->useStock)) {
                // Atomic conditional decrement: check and write are a single
                // statement, so concurrent checkouts cannot oversell.
                $takes[$lineKey] = new StockTake((int) $productSaleElements->getId(), $quantity, $checkStock, $reserved);
                $productOfTake[$lineKey] = $product;
            } elseif ($checkStock) {
                // Stock is managed later (e.g. at payment): keep the
                // advisory availability check on order creation.
                $ceiling = SellableStock::ceilingOfPse(
                    $productSaleElements,
                    $this->saleUnitStockResolver->availableQuantity($saleUnitId, (int) $productSaleElements->getId(), (float) $productSaleElements->getQuantity()),
                );

                $this->stockPolicy->assertStockIsAvailable($quantity, null === $ceiling ? \INF : max(0.0, $ceiling - $reserved), $product->getRef());
            }
        }

        if ([] === $takes) {
            return $movements;
        }

        try {
            $taken = $this->stockDecrementer->decrementAll(
                $takes,
                (bool) (int) ConfigQuery::read('allow_negative_stock', 0),
                $connection,
                // The unit the order was stamped with: what a cancellation or a
                // return gives back to, so the two movements always meet.
                $saleUnitId,
            );
        } catch (StockTakeRefusedException $shortage) {
            // The decrementer knows a row id and a quantity; only here is
            // there a product to name, and a caller told "not enough stock"
            // about a cart of ten lines has nothing to act on. The type is
            // what a caller maps to an answer: everything else this class
            // raises is a defect, not a shortage.
            throw new StockShortageException($productOfTake[$shortage->takeKey]->getRef(), previous: $shortage);
        }

        foreach ($taken as $lineKey => $movement) {
            $movements[$lineKey] = $movement;
        }

        return $movements;
    }

    /**
     * The preorders among the takes of a stock managed later (at the payment), by the key of the
     * line: the rule the movement of the payment applies ({@see PreorderRule}), on the stock and the
     * reservations the advisory check of the order reads. The stock is not touched, and these are
     * not movements to announce: they only say what to freeze on the line.
     *
     * @param list<array{0: Product, 1: ProductSaleElements, 2: float, 3: VirtualProductContext, 4: string}> $stockTakes
     * @param array<int, float>                                                                              $reservedByOtherCarts
     *
     * @return array<int|string, StockMovement>
     */
    private function preordersOfUntakenStock(array $stockTakes, array $reservedByOtherCarts, ?int $saleUnitId): array
    {
        if (!ConfigQuery::checkAvailableStock()) {
            return [];
        }

        $preorders = [];
        // What the lines before took of a sale element: the payment takes them one after the other
        // (Action\Order::updateQuantity()), ascending sale element id, lines in order within one.
        $taken = [];

        usort($stockTakes, static fn (array $first, array $second): int => (int) $first[1]->getId() <=> (int) $second[1]->getId());

        foreach ($stockTakes as [, $productSaleElements, $quantity, $virtualContext, $lineKey]) {
            if (!$virtualContext->useStock) {
                continue;
            }

            $id = (int) $productSaleElements->getId();
            $physical = $this->saleUnitStockResolver->availableQuantity($saleUnitId, $id, (float) $productSaleElements->getQuantity()) - ($taken[$id] ?? 0.0);
            $taken[$id] = ($taken[$id] ?? 0.0) + $quantity;
            $policy = OutOfStockPolicy::fromStored($productSaleElements->getOutOfStockPolicy());

            if (PreorderRule::isPreorder($quantity, $physical, $reservedByOtherCarts[$id] ?? 0.0, $policy)) {
                $preorders[$lineKey] = new StockMovement($id, null, $physical, $physical - $quantity, true, $productSaleElements->getRestockDate('Y-m-d'));
            }
        }

        return $preorders;
    }

    /**
     * A component of a pack becomes a line of the order of its own, under the line of the
     * pack. Its stock was taken with the rest of the order, the way a product bought alone
     * is: same guard, same transaction, same sale unit.
     */
    private function persistBundleComponent(
        ModelOrder $placedOrder,
        OrderProduct $bundleLine,
        BundleOrderComponent $component,
        VirtualProductContext $virtualContext,
        LangModel $lang,
        ConnectionInterface $connection,
        ?StockMovement $stockMovement = null,
    ): void {
        $componentLine = $this->orderProductFactory->createBundleComponentLine(
            $placedOrder,
            $bundleLine,
            $component->product,
            $component->productSaleElements,
            $this->translationProvider->getProductTranslation($lang->getLocale(), $component->product->getId()),
            $component->quantity,
            $virtualContext,
            $connection,
            $stockMovement->preorder ?? false,
            $stockMovement?->restockDate,
        );

        $this->orderProductFactory->persistAttributeCombinations(
            $componentLine,
            $component->productSaleElements,
            $lang->getLocale(),
            $connection,
        );
    }
}
