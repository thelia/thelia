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

namespace Thelia\Domain\Checkout;

use Propel\Runtime\Exception\PropelException;
use Symfony\Component\HttpFoundation\Response;
use Thelia\Domain\Cart\Service\CartSelectionService;
use Thelia\Domain\Catalog\Stock\Exception\StockReservationConflictException;
use Thelia\Domain\Catalog\Stock\Exception\StockReservationRateLimitedException;
use Thelia\Domain\Catalog\Stock\Exception\StockReservationRefusedException;
use Thelia\Domain\Catalog\Stock\StockReservationService;
use Thelia\Domain\Checkout\DTO\CheckoutDTO;
use Thelia\Domain\Checkout\DTO\OrderPaymentRequest;
use Thelia\Domain\Checkout\Exception\OrderApprovalRequestedException;
use Thelia\Domain\Checkout\Service\CheckoutPaymentService;
use Thelia\Domain\Checkout\Service\CheckoutProgressionService;
use Thelia\Domain\Checkout\Service\CheckoutResetService;
use Thelia\Domain\Checkout\Service\CheckoutValidationService;
use Thelia\Domain\Checkout\Service\ExpressPaymentCheckoutGuard;
use Thelia\Domain\Checkout\Service\RepeatedPlacement;
use Thelia\Domain\Payment\Exception\PaymentMethodNotOwnedException;
use Thelia\Domain\Payment\Exception\StoredMethodNotSelectableException;
use Thelia\Domain\Shipping\ShippingFacade;
use Thelia\Model\Cart;
use Thelia\Model\Order;

final readonly class CheckoutFacade
{
    public function __construct(
        private CartSelectionService $cartSelectionService,
        private CheckoutValidationService $validationService,
        private CheckoutResetService $checkoutResetService,
        private CheckoutPaymentService $paymentService,
        private ShippingFacade $shippingFacade,
        private CheckoutProgressionService $progressionService,
        private ExpressPaymentCheckoutGuard $expressPaymentGuard,
        private StockReservationService $stockReservation,
        private RepeatedPlacement $repeatedPlacement,
    ) {
    }

    /**
     * Holds the stock of the lines of the cart for the duration the shop sets, from now on: the
     * buyer is in the checkout. Every step below does it too; a theme calls this one as the buyer
     * enters the checkout, on a page that selects nothing yet. Nothing is done when the shop does
     * not reserve its stock.
     *
     * @throws StockReservationRefusedException     a line asks more than what the other carts leave; nothing is held
     * @throws StockReservationConflictException    another cart took the same stock at the same moment; nothing is held
     * @throws StockReservationRateLimitedException the cart, or its address, takes new holds more often than a buyer does; nothing is held, the delay to wait is on the exception
     */
    public function holdStock(Cart $cart): void
    {
        $this->stockReservation->holdForCheckout($cart);
    }

    /**
     * Select the delivery address on the cart and refresh shipping. The stock of the lines is held
     * once more (holdStock()).
     *
     * @throws StockReservationRefusedException
     * @throws StockReservationConflictException
     * @throws StockReservationRateLimitedException
     */
    public function selectDeliveryAddress(CheckoutDTO $dto): void
    {
        $this->cartSelectionService->setDeliveryAddress($dto);
        $this->holdStock($dto->getCart());
    }

    /**
     * Select the invoice address on the cart and refresh shipping. The stock of the lines is held
     * once more (holdStock()).
     *
     * @throws StockReservationRefusedException
     * @throws StockReservationConflictException
     * @throws StockReservationRateLimitedException
     */
    public function selectInvoiceAddress(CheckoutDTO $dto): void
    {
        $this->cartSelectionService->setInvoiceAddress($dto);
        $this->holdStock($dto->getCart());
    }

    /**
     * Select the delivery module on the cart and refresh shipping. The stock of the lines is held
     * once more (holdStock()).
     *
     * @throws StockReservationRefusedException
     * @throws StockReservationConflictException
     * @throws StockReservationRateLimitedException
     */
    public function selectDeliveryModule(CheckoutDTO $dto): void
    {
        $this->cartSelectionService->setDeliveryModule($dto);
        $this->holdStock($dto->getCart());
    }

    /**
     * Select the payment module on the cart, with the stored method to pay with when the
     * DTO names one, and refresh shipping.
     *
     * @throws PaymentMethodNotOwnedException
     * @throws StoredMethodNotSelectableException
     * @throws StockReservationRefusedException
     * @throws StockReservationConflictException
     * @throws StockReservationRateLimitedException
     */
    public function selectPaymentModule(CheckoutDTO $dto): void
    {
        $this->cartSelectionService->setPaymentModule($dto);
        $this->holdStock($dto->getCart());
    }

    /**
     * Validate the cart is ready for order placement: every step the installed code
     * declares is asked about it, in the order of the tunnel, whatever the merchant
     * turned off — removing a step removes its screen, never its check. The stock of the lines
     * is then held once more (holdStock()).
     *
     * @throws StockReservationRefusedException
     * @throws StockReservationConflictException
     * @throws StockReservationRateLimitedException
     * @throws \Exception                           If underlying services raise domain exceptions
     */
    public function validateForOrder(Cart $cart): void
    {
        $this->validationService->validateForOrder($cart);
        $this->holdStock($cart);
    }

    /**
     * Gives a cart with nothing to ship the delivery the order cannot be placed without,
     * and does nothing to any other cart.
     *
     * The delivery step is left out of the tunnel of such a cart — there is no question
     * to ask the buyer — and that is exactly why this exists: the order is still refused
     * while the cart names no carrier and no address, and the screen that used to set
     * them is the one the buyer no longer sees. A theme calls it as the buyer reaches the
     * step that follows the cart, which is the moment the delivery would have been
     * settled; the rule itself is not a theme's to own, since every theme, the front API
     * and a command line meet the same refusal at placement.
     *
     * A cart already naming a carrier is settled and left untouched, so calling this on
     * every page of the tunnel writes nothing after the first time. One exception: a guest's
     * cart settled before it had a billing address, which gets a copy of it as its delivery
     * address once it has one (ShippingFacade::completeAGuestVirtualDelivery()).
     *
     * @throws PropelException
     */
    public function settleVirtualDeliveryIfNeeded(Cart $cart): void
    {
        if (null !== $cart->getDeliveryModuleId()) {
            // A guest's cart settled before it had a billing address got the carrier and no
            // address: the address alone is given once the billing address is there. Any
            // other settled cart is left as it is, on guards that read no line of it.
            if ($this->shippingFacade->completeAGuestVirtualDelivery($cart)) {
                $this->progressionService->forget();
            }

            return;
        }

        if (!$cart->isVirtual()) {
            return;
        }

        $this->shippingFacade->setupVirtualDelivery($cart);

        // The cart now has a carrier it did not have a line ago, and the progression
        // memoized the tunnel of the cart as it was.
        $this->progressionService->forget();
    }

    /**
     * Reset checkout selections on the given cart and clear postage.
     */
    public function resetCheckout(): void
    {
        $this->checkoutResetService->reset();
    }

    /**
     * Whether this cart was placed a moment ago and is asked for again as it was: the order
     * button clicked twice. A theme asks before its own checks, which would refuse a cart whose
     * consents and stock the order has used up, and goes straight to pay().
     *
     * @throws PropelException
     */
    public function isPlacementRepeated(Cart $cart): bool
    {
        return $this->repeatedPlacement->isRepeated($cart);
    }

    /**
     * Place and pay the order based on checkout selections.
     *
     * Expects the DTO to carry all necessary identifiers (deliveryAddressId, invoiceAddressId,
     * deliveryModuleId, paymentModuleId) already chosen on the cart.
     *
     * A repeated placement (isPlacementRepeated()) is answered what the first one was: nothing
     * is placed, sent or charged again.
     *
     * @return Response|null The payment response if available
     *
     * @throws \Exception If underlying services raise domain exceptions
     */
    public function pay(CheckoutDTO $dto): ?Response
    {
        $cart = $dto->getCart();

        if ($this->repeatedPlacement->isRepeated($cart)) {
            return $this->repeatedPlacement->answerTo($cart);
        }

        $this->validateForOrder($cart);
        $this->expressPaymentGuard->refuseAnOrdinaryPlacementOf($cart);

        try {
            $outcome = $this->paymentService->payAndReturnOutcome(new OrderPaymentRequest(
                $cart,
                // The address may have left the address book since: the copy on the cart is what is ordered.
                $dto->getDeliveryAddressId() ?? (int) $cart->getAddressDeliveryId(),
                $dto->getInvoiceAddressId() ?? (int) $cart->getAddressInvoiceId(),
                $dto->getDeliveryModuleId() ?? $cart->getDeliveryModuleId(),
                $dto->getPaymentModuleId() ?? $cart->getPaymentModuleId(),
                customerPaymentMethodId: $cart->getCustomerPaymentMethodId(),
            ));
        } catch (OrderApprovalRequestedException $approvalRequested) {
            $this->repeatedPlacement->rememberApprovalRequest($approvalRequested->request);

            throw $approvalRequested;
        }

        $this->repeatedPlacement->remember($cart, $outcome);

        return $outcome->paymentResponse;
    }

    /**
     * Cancel the current order.
     *
     * The tracking token stands in for the session a guest no longer has when they come
     * back from a payment that failed.
     *
     * @throws PropelException|\InvalidArgumentException
     */
    public function cancelOrder(int $orderId, ?string $guestOrderToken = null): Order
    {
        return $this->paymentService->cancel($orderId, $guestOrderToken);
    }
}
