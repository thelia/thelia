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

namespace Thelia\Api\State\Processor;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Thelia\Api\Resource\CheckoutPlacementInput;
use Thelia\Api\Resource\CheckoutPlacementOutput;
use Thelia\Api\Resource\CheckoutValidationOutput;
use Thelia\Api\Security\CheckoutCartLocator;
use Thelia\Domain\Cart\Exception\CartPostageChangedException;
use Thelia\Domain\Cart\Exception\CartPricesChangedException;
use Thelia\Domain\Catalog\Stock\Exception\StockReservationRateLimitedException;
use Thelia\Domain\Checkout\DTO\CheckoutPlacementRequest;
use Thelia\Domain\Checkout\DTO\CheckoutViolation;
use Thelia\Domain\Checkout\Exception\CheckoutPlacementInProgressException;
use Thelia\Domain\Checkout\Exception\CheckoutRefusedException;
use Thelia\Domain\Checkout\Exception\GuestCheckoutNotAllowedException;
use Thelia\Domain\Checkout\Exception\InvalidPaymentException;
use Thelia\Domain\Checkout\Exception\OrderApprovalRequestedException;
use Thelia\Domain\Checkout\Service\CheckoutPlacementService;
use Thelia\Domain\Checkout\Service\ExpressPaymentCheckoutGuard;
use Thelia\Domain\Order\Exception\BundleLineNotOrderableException;
use Thelia\Domain\Order\Exception\OrderPlacementConflictException;
use Thelia\Domain\Order\Exception\StockShortageException;
use Thelia\Model\Cart;
use Thelia\Model\CheckoutStep;
use Thelia\Model\Currency;
use Thelia\Model\Customer;

/**
 * Turning the cart of an account into an order, with nobody at a browser.
 *
 * Almost nothing to post: every choice the order is built from is already on the cart,
 * put there by the four selection operations. Restating them here would be a second
 * chance to disagree with the cart the buyer was shown, and an amount or a carrier
 * stated at the last moment is exactly what must not be takeable.
 *
 * The consents are the exception, and the body is optional for that alone. An answer to
 * a box has nowhere to wait: the shop keeps no record of what a cart abandoned at the
 * payment step agreed to, and the firewall of the API is stateless, so the request that
 * writes the order is the only one that can carry it. The body is read by hand rather
 * than deserialized, because a placement posted without one is the placement this
 * endpoint has always taken and must go on taking.
 *
 * What a session used to answer is answered from what the request has: the currency is
 * the one the cart was priced in, and the language is the one the account reads the shop
 * in. Neither is read off a session, and neither is taken from the body.
 */
final readonly class CheckoutPlacementProcessor implements ProcessorInterface
{
    public function __construct(
        private CheckoutCartLocator $cartLocator,
        private CheckoutPlacementService $placementService,
        private Security $security,
        private RequestStack $requestStack,
        private ExpressPaymentCheckoutGuard $expressPaymentGuard,
    ) {
    }

    /**
     * @param array<string, mixed> $uriVariables
     * @param array<string, mixed> $context
     */
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): JsonResponse
    {
        $cart = $this->cartLocator->ownedCart($uriVariables);
        $customer = $this->security->getUser();
        $input = CheckoutPlacementInput::ofRequest($this->requestStack->getCurrentRequest());

        // The locator already established the cart belongs to an authenticated account,
        // so this cannot be anything else — it is read again rather than assumed because
        // the order is written from it.
        if (!$customer instanceof Customer) {
            throw new NotFoundHttpException(CheckoutCartLocator::NOT_FOUND_MESSAGE);
        }

        try {
            $this->expressPaymentGuard->refuseAnOrdinaryPlacementOf($cart);
        } catch (InvalidPaymentException $refusal) {
            throw new UnprocessableEntityHttpException($refusal->getMessage(), $refusal);
        }

        try {
            $result = $this->placementService->place(new CheckoutPlacementRequest(
                $cart,
                $customer,
                $this->currencyOf($cart),
                $customer->getCustomerLang(),
                $input->consentAnswers,
            ));
        } catch (CheckoutRefusedException $refusal) {
            return $this->refusalResponse($refusal);
        } catch (OrderApprovalRequestedException $approvalRequested) {
            // Not a refusal: the company of the buyer sends the order to an approver. The cart is
            // frozen in the request and emptied, nothing was placed; the client tells the buyer
            // to wait, and the e-mail of the decision brings them back to pay.
            return new JsonResponse([
                'approvalRequestId' => (int) $approvalRequested->request->getId(),
                'status' => (string) $approvalRequested->request->getStatus(),
                'expiresAt' => $approvalRequested->request->getExpiresAt()?->format(\DATE_ATOM),
                'message' => $approvalRequested->getMessage(),
            ], Response::HTTP_ACCEPTED);
        } catch (CheckoutPlacementInProgressException $inProgress) {
            // 409 and not 202: there is nothing to poll, and the caller is expected to
            // post again — by then the request that holds the placement has an order to
            // hand back.
            throw new ConflictHttpException($inProgress->getMessage(), $inProgress);
        } catch (GuestCheckoutNotAllowedException $refusal) {
            throw new AccessDeniedHttpException($refusal->getMessage(), $refusal);
        } catch (CartPricesChangedException $pricesChanged) {
            // The lines were priced again before the refusal: the cart now reads the prices
            // the buyer will pay, and the same request, posted again, is placed on them. A
            // conflict with the state of the cart rather than a malformed request, like the
            // stock below, answered in the shape of the validation so that a front reads the
            // code and the lines that moved rather than a sentence.
            return $this->refusalResponse(
                new CheckoutRefusedException([CheckoutViolation::fromRefusal(CheckoutStep::CODE_CART, $pricesChanged)], previous: $pricesChanged),
                Response::HTTP_CONFLICT,
            );
        } catch (CartPostageChangedException $postageChanged) {
            // The delivery a coupon offered is gone and its postage was quoted again: the same
            // conflict with the state of the cart as the prices, in the same shape.
            return $this->refusalResponse(
                new CheckoutRefusedException([CheckoutViolation::fromRefusal(CheckoutStep::CODE_CART, $postageChanged)], previous: $postageChanged),
                Response::HTTP_CONFLICT,
            );
        } catch (StockReservationRateLimitedException $tooOften) {
            // Defence: the placement itself holds nothing (the steps before it do, and answer 429),
            // but a module that holds stock while it places an order answers the same way.
            // Not a shortage: the delay to wait is told.
            throw new TooManyRequestsHttpException($tooOften->retryAfterSeconds, $tooOften->getMessage(), $tooOften);
        } catch (StockShortageException $shortage) {
            // The shop cannot sell what it no longer holds. It is a conflict with the
            // state of the stock rather than a bad request: the same request posted a
            // minute earlier would have gone through, and the message names the product
            // the buyer has to take out — a reference off the catalogue, not an internal
            // detail.
            //
            // Only this one. Every other TheliaProcessException — a missing customer id,
            // a module that answered nothing, a third-party module that raised its own —
            // is a defect of the shop: it is left to become a 500 with no message, rather
            // than a 409 telling a client to retry something that will never work and
            // handing it a sentence written for a log.
            throw new ConflictHttpException($shortage->getMessage(), $shortage);
        } catch (BundleLineNotOrderableException $refusal) {
            // The step of the cart reports a pack the catalogue changed under it before the
            // placement starts; this is the same refusal met while the order was written,
            // the pack changed in between. Answered in the shape and with the code the
            // validation would have given a moment later, naming the pack.
            return $this->refusalResponse(new CheckoutRefusedException([CheckoutViolation::fromRefusal(CheckoutStep::CODE_CART, $refusal)], previous: $refusal));
        } catch (OrderPlacementConflictException $conflict) {
            // Another order placed at the same moment on the same stock, and the database
            // broke the tie: nothing was written, and the same request posted again is
            // judged on the stock the other order left.
            throw new ConflictHttpException($conflict->getMessage(), $conflict);
        }

        return new JsonResponse(CheckoutPlacementOutput::fromResult($result)->toArray());
    }

    /**
     * The refusal is answered in the very shape `GET .../validation` answers in, so that
     * a client has one payload to read and one list of codes to branch on, whether it
     * asked before placing or found out while placing.
     */
    private function refusalResponse(CheckoutRefusedException $refusal, int $status = Response::HTTP_UNPROCESSABLE_ENTITY): JsonResponse
    {
        return new JsonResponse(
            CheckoutValidationOutput::ofDomainViolations($refusal->violations)->toArray(),
            $status,
        );
    }

    private function currencyOf(Cart $cart): Currency
    {
        return $cart->getCurrency() ?? Currency::getDefaultCurrency();
    }
}
