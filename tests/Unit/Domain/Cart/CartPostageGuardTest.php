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

namespace Thelia\Tests\Unit\Domain\Cart;

use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\RequestStack;
use Thelia\Core\Translation\Translator;
use Thelia\Domain\Cart\Exception\CartPostageChangedException;
use Thelia\Domain\Cart\Service\CartPostageGuard;
use Thelia\Domain\Cart\Service\FreeDeliverySurcharge;
use Thelia\Domain\Checkout\Enum\CheckoutViolationCode;
use Thelia\Domain\Promotion\Coupon\Service\CouponManager;
use Thelia\Domain\Quote\Cart\QuoteCartGuard;
use Thelia\Domain\Quote\Cart\QuoteCartInspector;
use Thelia\Domain\Shipping\Service\PostageHandler;
use Thelia\Model\Cart;
use Thelia\Model\OrderPostage;

final class CartPostageGuardTest extends TestCase
{
    private CouponManager&MockObject $couponManager;
    private PostageHandler&MockObject $postageHandler;
    private FreeDeliverySurcharge&MockObject $freeDeliverySurcharge;
    private CartPostageGuard $guard;

    protected function setUp(): void
    {
        // The checkout exceptions translate their message, which needs the singleton translator.
        new Translator(new RequestStack());
        $this->couponManager = $this->createMock(CouponManager::class);
        $this->postageHandler = $this->createMock(PostageHandler::class);
        $this->freeDeliverySurcharge = $this->createMock(FreeDeliverySurcharge::class);
        $this->guard = new CartPostageGuard($this->couponManager, $this->postageHandler, new QuoteCartGuard(new QuoteCartInspector()), $this->freeDeliverySurcharge);
    }

    public function testACartWithAPostageIsLeftAlone(): void
    {
        $this->couponManager->method('isCouponRemovingPostage')->willReturn(false);
        $this->postageHandler->expects(self::never())->method('handlePostageOnCart');

        $this->guard->settleOrRefuse($this->cart(postage: '5.000000'));
    }

    public function testACartWhoseCouponStillOffersTheDeliveryIsLeftAlone(): void
    {
        $this->couponManager->method('isCouponRemovingPostage')->willReturn(true);
        $this->postageHandler->expects(self::never())->method('handlePostageOnCart');

        $this->guard->settleOrRefuse($this->cart());
    }

    public function testTheCartOfAQuoteIsLeftAlone(): void
    {
        $this->couponManager->method('isCouponRemovingPostage')->willReturn(false);
        $this->postageHandler->expects(self::never())->method('handlePostageOnCart');

        $this->guard->settleOrRefuse($this->cart(quoteId: 7));
    }

    public function testACartWithNoCarrierIsLeftAlone(): void
    {
        $this->couponManager->method('isCouponRemovingPostage')->willReturn(false);
        $this->postageHandler->expects(self::never())->method('handlePostageOnCart');

        $this->guard->settleOrRefuse($this->cart(deliveryModuleId: null));
    }

    public function testACartWithNoDeliveryAddressIsLeftAlone(): void
    {
        $this->couponManager->method('isCouponRemovingPostage')->willReturn(false);
        $this->postageHandler->expects(self::never())->method('handlePostageOnCart');

        $this->guard->settleOrRefuse($this->cart(addressDeliveryId: null));
    }

    public function testAFreeCartNoCouponExplainsGetsItsPostageBackAndIsRefused(): void
    {
        $cart = $this->cart();
        $this->couponManager->method('isCouponRemovingPostage')->willReturn(false);
        $this->postageHandler->expects(self::once())->method('handlePostageOnCart')
            ->willReturnCallback(static function (Cart $cart): void {
                $cart->setPostage('12.000000');
            });

        try {
            $this->guard->settleOrRefuse($cart);
            self::fail('The cart was not refused.');
        } catch (CartPostageChangedException $refusal) {
            self::assertNotSame('', $refusal->getMessage());
            self::assertSame(CheckoutViolationCode::CartPostageChanged->value, $refusal->violationCode());
            self::assertSame('cart-postage-changed', $refusal->violationCode());
        }
    }

    public function testACarrierThatQuotesNothingLeavesTheCartThrough(): void
    {
        $cart = $this->cart();
        $this->couponManager->method('isCouponRemovingPostage')->willReturn(false);
        $this->postageHandler->expects(self::once())->method('handlePostageOnCart')
            ->willReturnCallback(static function (Cart $cart): void {
                $cart->setPostage('0.000000');
            });

        $this->guard->settleOrRefuse($cart);

        $this->addToAssertionCount(1);
    }

    public function testACarrierThatFailsToQuoteIsARefusalNotAnError(): void
    {
        $this->couponManager->method('isCouponRemovingPostage')->willReturn(false);
        $this->postageHandler->method('handlePostageOnCart')->willThrowException(new \RuntimeException('Failed to set postage'));

        $this->expectException(CartPostageChangedException::class);

        $this->guard->settleOrRefuse($this->cart());
    }

    public function testACartCarryingTheSurchargesAloneGetsTheDeliveryBackAndIsRefused(): void
    {
        $cart = $this->cart(postage: '10.000000', postageTax: '2.000000');
        $this->couponManager->method('isCouponRemovingPostage')->willReturn(false);
        $this->freeDeliverySurcharge->method('of')->willReturn(new OrderPostage(10.0, 2.0));
        $this->postageHandler->expects(self::once())->method('handlePostageOnCart')
            ->willReturnCallback(static function (Cart $cart): void {
                $cart->setPostage('22.000000')->setPostageTax('4.000000');
            });

        $this->expectException(CartPostageChangedException::class);

        $this->guard->settleOrRefuse($cart);
    }

    public function testACartWhosePostageIsNotTheSurchargesIsLeftAlone(): void
    {
        $this->couponManager->method('isCouponRemovingPostage')->willReturn(false);
        $this->freeDeliverySurcharge->method('of')->willReturn(new OrderPostage(10.0, 2.0));
        $this->postageHandler->expects(self::never())->method('handlePostageOnCart');

        $this->guard->settleOrRefuse($this->cart(postage: '22.000000', postageTax: '4.000000'));
    }

    public function testACartWithAPostageAndNoSurchargeIsLeftAlone(): void
    {
        $this->couponManager->method('isCouponRemovingPostage')->willReturn(false);
        $this->freeDeliverySurcharge->method('of')->willReturn(null);
        $this->postageHandler->expects(self::never())->method('handlePostageOnCart');

        $this->guard->settleOrRefuse($this->cart(postage: '10.000000', postageTax: '2.000000'));
    }

    public function testACarrierWhoseOwnPriceIsNothingGivesTheSurchargesBackAndTheCartIsLeftThrough(): void
    {
        $cart = $this->cart(postage: '10.000000', postageTax: '2.000000');
        $this->couponManager->method('isCouponRemovingPostage')->willReturn(false);
        $this->freeDeliverySurcharge->method('of')->willReturn(new OrderPostage(10.0, 2.0));
        $this->postageHandler->expects(self::once())->method('handlePostageOnCart')
            ->willReturnCallback(static function (Cart $cart): void {
                $cart->setPostage('10.000000')->setPostageTax('2.000000');
            });

        $this->guard->settleOrRefuse($cart);

        $this->addToAssertionCount(1);
    }

    public function testACartCarryingTheSurchargesAloneWhoseCouponStillOffersTheDeliveryIsLeftAlone(): void
    {
        $this->couponManager->method('isCouponRemovingPostage')->willReturn(true);
        $this->freeDeliverySurcharge->method('of')->willReturn(new OrderPostage(10.0, 2.0));
        $this->postageHandler->expects(self::never())->method('handlePostageOnCart');

        $this->guard->settleOrRefuse($this->cart(postage: '10.000000', postageTax: '2.000000'));
    }

    private function cart(?string $postage = null, ?int $deliveryModuleId = 3, ?int $addressDeliveryId = 4, ?int $quoteId = null, ?string $postageTax = null): Cart
    {
        return (new Cart())
            ->setPostage($postage)
            ->setPostageTax($postageTax)
            ->setDeliveryModuleId($deliveryModuleId)
            ->setAddressDeliveryId($addressDeliveryId)
            ->setQuoteId($quoteId);
    }
}
