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

namespace Thelia\Tests\Integration\Action;

use Symfony\Component\HttpFoundation\RequestStack;
use Thelia\Core\Event\Currency\CurrencyChangeEvent;
use Thelia\Core\Event\Delivery\DeliveryPostageEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Core\HttpFoundation\Session\Session;
use Thelia\Domain\Checkout\Service\GiftWrappingProvider;
use Thelia\Domain\Taxation\TaxEngine\TaxCalculatorFactoryInterface;
use Thelia\Domain\Taxation\TaxEngine\TaxType\FixAmountTaxType;
use Thelia\Model\Cart;
use Thelia\Model\Country;
use Thelia\Model\Currency;
use Thelia\Model\GiftWrapping;
use Thelia\Model\OrderPostage;
use Thelia\Model\OrderProductQuery;
use Thelia\Model\TaxRuleCountry;
use Thelia\Tests\Integration\Quote\Cart\QuoteCartTestCase;

/**
 * A visitor who picks another currency once the checkout is under way: every amount of the cart
 * follows, not the lines alone.
 */
final class CartCurrencyChangeTest extends QuoteCartTestCase
{
    private const float RATE = 2.0;

    protected function setUp(): void
    {
        parent::setUp();

        // A carrier that answers in the currency of the cart, before the one of the shared set up.
        $this->dispatcher->addListener(
            TheliaEvents::MODULE_DELIVERY_GET_POSTAGE,
            static function (DeliveryPostageEvent $event): void {
                $rate = (float) $event->getCart()?->getCurrency()?->getRate();
                $event->setValidModule(true);
                $event->setPostage(new OrderPostage(12.0 * $rate, 2.0 * $rate, 'VAT 20'));
                $event->stopPropagation();
            },
            600,
        );
    }

    public function testThePostageIsQuotedAgainInTheNewCurrency(): void
    {
        $cart = $this->ordinaryCart();
        $cart->setPostage('12')->setPostageTax('2')->save($this->getPropelConnection());

        $cart = $this->afterTheChange($cart);

        self::assertSame(24.0, (float) $cart->getPostage());
        self::assertSame(4.0, (float) $cart->getPostageTax());
    }

    public function testACartWithoutACarrierGetsNoPostage(): void
    {
        $cart = $this->ordinaryCart();
        $cart->setDeliveryModuleId(null)->setPostage(null)->save($this->getPropelConnection());

        self::assertNull($this->afterTheChange($cart)->getPostage());
    }

    public function testThePostageAgreedInAQuoteStays(): void
    {
        $cart = $this->quoteCart();
        $postage = (float) $cart->getPostage();

        $cart = $this->afterTheChange($cart);

        self::assertSame($postage, (float) $cart->getPostage());
        self::assertSame((int) Currency::getDefaultCurrency()->getId(), (int) $cart->getCurrencyId());
    }

    public function testThePercentageOffTheCartIsPricedAgainInTheNewCurrency(): void
    {
        $this->tenPercentOffPromotion();

        $cart = $this->afterTheChange($this->ordinaryCart());

        self::assertSame(200.0, (float) $this->lineOf($cart)->getPrice());
        self::assertSame(240.0, (float) $cart->getDiscount(), '10 % of 12 units at 200.');
    }

    public function testATaxOfAFixedAmountFollowsTheCurrencyFromTheCartToTheOrder(): void
    {
        $connection = $this->getPropelConnection();
        $country = Country::getDefaultCountry();
        $taxRule = $this->factory->taxRule(['isDefault' => false]);
        $tax = $this->factory->tax(['type' => FixAmountTaxType::class, 'requirements' => ['amount' => '3'], 'title' => 'Eco-participation']);
        (new TaxRuleCountry())->setTaxRuleId($taxRule->getId())->setCountryId($country->getId())->setTaxId($tax->getId())->setPosition(1)->save($connection);
        $product = $this->factory->product($this->factory->category(), $taxRule, $this->factory->currency(), ['basePrice' => 100.0, 'baseQuantity' => 50]);
        $cart = $this->ordinaryCart();
        $this->lineOf($cart)->delete($connection);
        $cart->clearCartItems();
        $this->factory->cartItem($cart, $product, overrides: ['quantity' => 1.0, 'price' => '100.000000', 'promoPrice' => '100.000000']);

        foreach ([$cart->getCartAddressRelatedByAddressDeliveryId(), $cart->getCartAddressRelatedByAddressInvoiceId()] as $address) {
            $address->setCountryId($country->getId())->save($connection);
        }

        $cart = $this->afterTheChange($cart);
        $line = $this->lineOf($cart);

        self::assertSame(206.0, $line->getTaxedPrice($country));
        self::assertSame(200.0, $this->getService(TaxCalculatorFactoryInterface::class)->createTaxCalculator()->inCurrency($cart->getCurrency())->load($product, $country)->getUntaxedPrice(206.0));

        $order = $this->pay($cart);
        $orderTax = 0.0;
        $order->getTotalAmount($orderTax, false);

        self::assertSame(6.0, $orderTax);
    }

    public function testTheGiftWrappingIsChargedInTheCurrencyOfTheCart(): void
    {
        $wrapping = (new GiftWrapping())->setCode('box')->setPrice('5.000000')->setActive(1)->setTaxRuleId($this->vatRule()->getId())->setLocale('en_US')->setTitle('Box');
        $wrapping->save($this->getPropelConnection());
        $provider = $this->getService(GiftWrappingProvider::class);
        $provider->forgetCache();
        $cart = $this->ordinaryCart();
        $cart->setGiftWrappingId($wrapping->getId())->save($this->getPropelConnection());

        $cart = $this->afterTheChange($cart);
        $country = Country::getDefaultCountry();

        self::assertSame(10.0, $cart->getUntaxedGiftWrapping());
        self::assertSame(12.0, $cart->getTaxedGiftWrapping($country));
        self::assertSame(12.0, $provider->taxedPrice($wrapping, $country, null, $cart->getCurrency()), 'What the choice shows is what the summary adds.');

        $line = OrderProductQuery::create()->filterByOrderId($this->pay($cart)->getId())->findOneByProductRef('box');

        self::assertSame(10.0, (float) $line?->getPrice());
    }

    private function afterTheChange(Cart $cart): Cart
    {
        $currency = $this->factory->currency(['code' => 'ZZD', 'symbol' => 'Z', 'rate' => self::RATE]);
        $request = $this->getService(RequestStack::class)->getMainRequest();
        $session = $request?->getSession();
        self::assertInstanceOf(Session::class, $session);

        try {
            $session->set(Session::SESSION_CART_ID_NAME, $cart->getId());
            $session->setCurrency($currency);
            $this->dispatcher->dispatch(new CurrencyChangeEvent($currency, $request), TheliaEvents::CHANGE_DEFAULT_CURRENCY);
        } finally {
            $session->setCurrency(Currency::getDefaultCurrency());
        }

        return $this->reloaded($cart);
    }
}
