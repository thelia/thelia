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

namespace Thelia\Tests\Integration\Api;

use Thelia\Api\Service\DataAccess\AttributeAccessService;
use Thelia\Domain\Promotion\Coupon\Service\CouponManager;
use Thelia\Domain\Promotion\Coupon\Type\BuyXGetY;
use Thelia\Domain\Promotion\Coupon\Type\CouponInterface;
use Thelia\Domain\Taxation\Enum\VatExemptionMode;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Content;
use Thelia\Model\Country;
use Thelia\Model\Currency;
use Thelia\Model\Product;
use Thelia\Test\IntegrationTestCase;

/**
 * Content::getDefaultFolderId() and Product::getDefaultCategoryId() return 0,
 * not null, when no default link exists. The attribute accessors must treat
 * that 0 as "no parent" and return an empty string, like every other guard in
 * the service, instead of querying folder/category 0 and ending up in the
 * NotFoundHttpException of dataAccessWithI18n().
 */
final class AttributeAccessServiceTest extends IntegrationTestCase
{
    private AttributeAccessService $attributeAccess;

    protected function setUp(): void
    {
        parent::setUp();
        $this->attributeAccess = static::getContainer()->get(AttributeAccessService::class);
    }

    protected function tearDown(): void
    {
        ConfigQuery::resetCache();
        Country::resetDefaultCountryCache();

        parent::tearDown();
    }

    public function testFolderAttributeIsEmptyForContentWithoutDefaultFolder(): void
    {
        $content = new Content();
        $content->setVisible(1);
        $content->setLocale('en_US');
        $content->setTitle('Content without folder');
        $content->setDescription('<p>A body</p>');
        $content->save($this->getPropelConnection());

        self::assertSame(0, $content->getDefaultFolderId());

        $this->setRequestParam('content_id', $content->getId());

        self::assertSame('', $this->attributeAccess->attributeFolder('TITLE'));
    }

    public function testCategoryAttributeIsEmptyForProductWithoutDefaultCategory(): void
    {
        $factory = $this->createFixtureFactory();

        $product = new Product();
        $product->setRef('PROD-WITHOUT-CATEGORY');
        $product->setVisible(1);
        $product->setPosition(1);
        $product->setTaxRuleId($factory->taxRule()->getId());
        $product->setLocale('en_US');
        $product->setTitle('Product without category');
        $product->save($this->getPropelConnection());

        self::assertSame(0, $product->getDefaultCategoryId());

        $this->setRequestParam('product_id', $product->getId());

        self::assertSame('', $this->attributeAccess->attributeCategory('TITLE'));
    }

    public function testCartAttributesExposeTheVatExemptionState(): void
    {
        $factory = $this->createFixtureFactory();
        ConfigQuery::write(VatExemptionMode::CONFIG_KEY, VatExemptionMode::VERIFIED_VAT_NUMBER->value);
        ConfigQuery::write('store_vat_exempt', '0');
        $shopCountry = $factory->country(['isocode' => 'FR', 'isoalpha2' => 'FR', 'isoalpha3' => 'FRX', 'shopCountry' => true]);
        ConfigQuery::write('store_country', (string) $shopCountry->getId());

        $title = $factory->customerTitle();
        $buyerCountry = $factory->country(['isocode' => 'BE', 'isoalpha2' => 'BE', 'isoalpha3' => 'BEX']);
        $invoiceAddress = $factory->cartAddress(null, $buyerCountry, $title);
        $invoiceAddress
            ->setVatNumber('BE0123456789')
            ->setVatVerifiedAt(new \DateTime('-10 days'))
            ->save($this->getPropelConnection());

        $cart = $factory->cart();
        $cart->setAddressInvoiceId($invoiceAddress->getId())->save($this->getPropelConnection());

        static::getContainer()->get('request_stack')->getCurrentRequest()->getSession()->setSessionCart($cart);

        self::assertTrue($this->attributeAccess->attributeCart('is_vat_exempted'));
        self::assertSame('BE0123456789', $this->attributeAccess->attributeCart('invoice_vat_number'));
        self::assertSame('exempted', $this->attributeAccess->attributeCart('vat_exemption_state'));

        $invoiceAddress->setVatVerifiedAt(new \DateTime('-400 days'))->save($this->getPropelConnection());
        $cart->reload(true);

        self::assertFalse($this->attributeAccess->attributeCart('is_vat_exempted'));
        self::assertSame('verification_expired', $this->attributeAccess->attributeCart('vat_exemption_state'));
    }

    public function testCartAttributesTellWhyAVerificationThatFellStopsExempting(): void
    {
        $factory = $this->createFixtureFactory();
        ConfigQuery::write(VatExemptionMode::CONFIG_KEY, VatExemptionMode::VERIFIED_VAT_NUMBER->value);
        ConfigQuery::write('store_vat_exempt', '0');
        $shopCountry = $factory->country(['isocode' => 'FR', 'isoalpha2' => 'FR', 'isoalpha3' => 'FRX', 'shopCountry' => true]);
        ConfigQuery::write('store_country', (string) $shopCountry->getId());

        $buyerCountry = $factory->country(['isocode' => 'BE', 'isoalpha2' => 'BE', 'isoalpha3' => 'BEX']);
        $invoiceAddress = $factory->cartAddress(null, $buyerCountry, $factory->customerTitle());
        $invoiceAddress
            ->setVatNumber('BE0123456789')
            ->setVatVerifiedAt(new \DateTime('-10 days'))
            ->save($this->getPropelConnection());

        $cart = $factory->cart();
        $cart->setAddressInvoiceId($invoiceAddress->getId())->save($this->getPropelConnection());

        static::getContainer()->get('request_stack')->getCurrentRequest()->getSession()->setSessionCart($cart);

        self::assertSame('exempted', $this->attributeAccess->attributeCart('vat_exemption_state'));

        $invoiceAddress->setVatVerifiedAt(null)->save($this->getPropelConnection());
        $cart->reload(true);

        self::assertFalse($this->attributeAccess->attributeCart('is_vat_exempted'));
        self::assertSame('not_verified', $this->attributeAccess->attributeCart('vat_exemption_state'));
        self::assertSame('BE0123456789', $this->attributeAccess->attributeCart('invoice_vat_number'), 'The summary names the number it refuses to exempt.');

        $invoiceAddress->setVatNumber(null)->save($this->getPropelConnection());
        $cart->reload(true);

        self::assertSame('not_applicable', $this->attributeAccess->attributeCart('vat_exemption_state'));
    }

    public function testOrderAttributesExposeTheFrozenVatExemptionState(): void
    {
        $order = $this->createFixtureFactory()->order();
        $order->getOrderAddressRelatedByInvoiceOrderAddressId()
            ->setVatExempted(1)
            ->setVatNumber('BE0123456789')
            ->save($this->getPropelConnection());

        static::getContainer()->get('request_stack')->getCurrentRequest()->getSession()->setOrder($order);

        self::assertTrue($this->attributeAccess->orderDataAccess('vat_exempted'));
        self::assertSame('BE0123456789', $this->attributeAccess->orderDataAccess('invoice_vat_number'));
    }

    /**
     * A promotion pricing a half cent (0.7 of a unit at 0.75) and another pricing 1.00 share a stored
     * discount of 1.53: the first is credited its own cent only when its raw amount is rounded up. Covers
     * cartDiscounts(): the stored discounts, the raw amounts, the untaxed shares and their running sum.
     */
    public function testThePromotionsOfACartShareItsDiscountFromAmountsRoundedToTheCent(): void
    {
        $this->cartWithALine(2.0, '10.00', discount: '1.53');
        $service = $this->attributeAccessWithCoupons([$this->couponPricing(0.75 * 0.7), $this->couponPricing(1.0)]);

        $discounts = $service->attributeCart('discounts');

        self::assertSame([0.53, 1.0], array_column($discounts, 'taxed_amount'));
        self::assertSame(1.28, round(array_sum(array_column($discounts, 'amount')), 2));
    }

    /**
     * The share of the stored discount an offered line carries is scaled by the same factor: the
     * promotion prices 0.53 on a stored discount of 0.53, so the line carries all of it. Covers
     * offeredDiscounts() (stored discount, raw amounts, shares).
     */
    public function testAnOfferedLineCarriesItsShareOfTheDiscountRoundedToTheCent(): void
    {
        $this->cartWithALine(1.0, '0.53', discount: '0.53', offered: true);
        $service = $this->attributeAccessWithCoupons([$this->couponPricing(0.75 * 0.7)]);

        $items = $service->attributeCart('cart_items');

        self::assertSame(0.53, $items[0]['offered_taxed_discount']);
        self::assertSame(0.53, $items[0]['offered_discount']);
    }

    /**
     * A promotion pricing 0.004999995 (0.333333 at 1.5 %, 0.0000005 below half a cent) on a stored discount
     * of 0.01: stored at six decimals it is 0.005, the cent is 0.01, and the offered line carries it. Covers
     * offeredDiscounts() (raw amounts, shares).
     */
    public function testAnOfferedLineCarriesAPromotionOfSevenDecimalsJustBelowHalfACentRoundedUp(): void
    {
        $this->cartWithALine(1.0, '0.01', discount: '0.01', offered: true);
        $service = $this->attributeAccessWithCoupons([$this->couponPricing(0.333333 * 0.015)]);

        $items = $service->attributeCart('cart_items');

        self::assertSame(0.01, $items[0]['offered_taxed_discount']);
        self::assertSame(0.01, $items[0]['offered_discount']);
    }

    private function cartWithALine(float $quantity, string $price, ?string $discount = null, bool $offered = false): void
    {
        $factory = $this->createFixtureFactory();
        $product = $factory->product($factory->category(), $factory->taxRule(), Currency::getDefaultCurrency(), ['basePrice' => (float) $price, 'baseQuantity' => 10]);
        $cart = $factory->cart();
        $factory->cartItem($cart, $product, null, ['quantity' => $quantity, 'price' => $price, 'promoPrice' => $price, 'isOffered' => $offered ? 1 : 0]);

        if (null !== $discount) {
            $cart->setDiscount($discount)->save($this->getPropelConnection());
        }

        static::getContainer()->get('request_stack')->getCurrentRequest()->getSession()->setSessionCart($cart);
    }

    private function couponPricing(float $amount): CouponInterface
    {
        $coupon = $this->createStub(BuyXGetY::class);
        $coupon->method('exec')->willReturn($amount);
        $coupon->method('taxedDiscountOnOfferedLine')->willReturn($amount);
        $coupon->method('untaxedDiscountOnOfferedLine')->willReturn($amount);

        return $coupon;
    }

    /**
     * @param list<CouponInterface> $coupons
     */
    private function attributeAccessWithCoupons(array $coupons): AttributeAccessService
    {
        $couponManager = $this->createStub(CouponManager::class);
        $couponManager->method('getCouponsKept')->willReturn($coupons);

        $container = static::getContainer();
        $reflection = new \ReflectionClass(AttributeAccessService::class);
        $arguments = [];
        foreach ($reflection->getConstructor()->getParameters() as $parameter) {
            $type = $parameter->getType()->getName();
            $arguments[] = CouponManager::class === $type ? $couponManager : ($parameter->getName() === 'eventDispatcher' || $parameter->getName() === 'dispatcher' ? $container->get('event_dispatcher') : $container->get($type));
        }

        return new AttributeAccessService(...$arguments);
    }

    private function setRequestParam(string $key, mixed $value): void
    {
        static::getContainer()->get('request_stack')->getCurrentRequest()->attributes->set($key, $value);
    }
}
