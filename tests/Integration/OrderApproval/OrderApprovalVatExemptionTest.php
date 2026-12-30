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

namespace Thelia\Tests\Integration\OrderApproval;

use Symfony\Contracts\EventDispatcher\Event;
use Thelia\Action\Coupon as CouponAction;
use Thelia\Condition\ConditionCollection;
use Thelia\Condition\ConditionFactory;
use Thelia\Condition\Operators;
use Thelia\Core\HttpFoundation\Session\Session;
use Thelia\Domain\Taxation\Enum\VatExemptionMode;
use Thelia\Model\Address;
use Thelia\Model\Cart;
use Thelia\Model\CartAddress;
use Thelia\Model\CartQuery;
use Thelia\Model\Company;
use Thelia\Model\ConfigQuery;
use Thelia\Model\CountryQuery;
use Thelia\Model\Customer;
use Thelia\Model\ProductQuery;
use Thelia\Model\TaxRuleCountry;

/**
 * A request is approved for the VAT regime its amounts were frozen under: the taxes and the
 * discount of one regime are never written on an order of the other.
 */
final class OrderApprovalVatExemptionTest extends OrderApprovalTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        ConfigQuery::write(VatExemptionMode::CONFIG_KEY, VatExemptionMode::VERIFIED_VAT_NUMBER->value);
        ConfigQuery::write('store_vat_exempt', '0');
        ConfigQuery::resetCache();
    }

    protected function tearDown(): void
    {
        ConfigQuery::resetCache();

        parent::tearDown();
    }

    public function testAnExemptedRequestIsOrderedWithoutVat(): void
    {
        [$buyer, $approver, $company] = $this->buyerAndApprover();
        $request = $this->submit($this->taxedCart($buyer, $this->billingAddressOf($company, $approver, verified: true)), $buyer);
        $this->accept($request, $approver);

        $order = $this->place($this->resume($request, $buyer), $buyer);

        self::assertSame(['1000.000000', 1000.0], [$request->getTotalAmount(), round($order->getTotalAmount(), 2)]);
        self::assertSame((int) $order->getId(), (int) $this->fresh($request)->getOrderId());
    }

    public function testAnExemptionLostSinceTheFreezeIsSentToAnApproverAgainWithItsVat(): void
    {
        [$buyer, $approver, $company] = $this->buyerAndApprover();
        $billing = $this->billingAddressOf($company, $approver, verified: true);
        $request = $this->submit($this->taxedCart($buyer, $billing), $buyer);
        $billing->setVatVerifiedAt(null)->save($this->getPropelConnection());
        $this->accept($request, $approver);

        $cart = $this->resume($request, $buyer);
        $this->theCatalogAsks('1000', $cart);
        $again = $this->submit($cart, $buyer);

        self::assertSame('1200.000000', $again->getTotalAmount());
        self::assertNull($this->fresh($request)->getOrderId());

        $this->accept($again, $approver);
        $tax = 0.0;
        $order = $this->place($this->resume($again, $buyer), $buyer);
        self::assertSame([1200.0, 200.0], [round($order->getTotalAmount($tax), 2), round($tax, 2)]);
    }

    public function testAnExemptionObtainedSinceTheFreezeDoesNotTakeATaxedDiscountOffUntaxedLines(): void
    {
        [$buyer, $approver, $company] = $this->buyerAndApprover();
        $billing = $this->billingAddressOf($company, $approver, verified: false);
        $request = $this->submit($this->withTwentyPercentOff($this->taxedCart($buyer, $billing), $buyer), $buyer);
        self::assertSame(['960.000000', '240.000000'], [$request->getTotalAmount(), $request->getDiscount()]);
        $billing->setVatVerifiedAt(new \DateTime('-1 day'))->save($this->getPropelConnection());
        $this->accept($request, $approver);

        $cart = $this->resume($request, $buyer);
        $this->theCatalogAsks('1000', $cart);
        $again = $this->submit($cart, $buyer);

        // The coupon was let go with the request: typed again, it takes 20 % off what is paid now.
        self::assertSame(['1000.000000', '0.000000'], [$again->getTotalAmount(), $again->getDiscount()]);
        self::assertNull($this->fresh($request)->getOrderId());
    }

    public function testTheRequestIsFrozenUnderTheRegimeOfTheAddressTheOrderIsInvoicedTo(): void
    {
        [$buyer, $approver, $company] = $this->buyerAndApprover();
        $cart = $this->taxedCart($buyer, $this->billingAddressOf($company, $approver, verified: false));
        // The company changes its billing address once the cart holds the former one.
        $this->billingAddressOf($company, $approver, verified: true);

        $request = $this->submit($cart, $buyer);
        self::assertSame(['1000.000000', 1], [$request->getTotalAmount(), (int) $request->getVatExempted()]);

        $this->accept($request, $approver);
        $order = $this->place($this->resume($request, $buyer), $buyer);
        self::assertSame((int) $order->getId(), (int) $this->fresh($request)->getOrderId(), 'The approver is not asked twice.');
    }

    private function withTwentyPercentOff(Cart $cart, Customer $buyer): Cart
    {
        $conditions = new ConditionCollection();
        $conditions[] = $this->getService(ConditionFactory::class)->build(
            'thelia.condition.match_for_x_articles',
            ['quantity' => Operators::SUPERIOR_OR_EQUAL],
            ['quantity' => 1],
        );
        $coupon = $this->fixtures->coupon([
            'type' => 'thelia.coupon.type.remove_x_percent',
            'effects' => ['percentage' => 20],
            'conditions' => $this->getService(ConditionFactory::class)->serializeConditionCollection($conditions),
        ]);
        $session = static::getContainer()->get('request_stack')->getCurrentRequest()?->getSession();
        self::assertInstanceOf(Session::class, $session);
        $session->setCustomerUser($buyer);
        $session->setSessionCart($cart);
        $session->setConsumedCoupons([$coupon->getCode()]);
        $this->getService(CouponAction::class)->updateOrderDiscount(new Event(), 'test.recompute', $this->dispatcher);

        return CartQuery::create()->findPk($cart->getId()) ?? $cart;
    }

    private function billingAddressOf(Company $company, Customer $member, bool $verified): Address
    {
        $address = $this->fixtures->address($member, CountryQuery::create()->findOneByIsoalpha2('BE'));
        $address
            ->setCompanyId($company->getId())
            ->setCompany('Acme')
            ->setVatNumber('BE0123456789')
            ->setVatVerifiedAt($verified ? new \DateTime('-1 day') : null)
            ->save($this->getPropelConnection());
        $company->setBillingAddressId((int) $address->getId())->save($this->getPropelConnection());

        return $address;
    }

    /**
     * 1 000 without taxes, 20 % of VAT where it is delivered, invoiced to the company.
     */
    private function taxedCart(Customer $buyer, Address $billing): Cart
    {
        $connection = $this->getPropelConnection();
        $cart = $this->readyCart($buyer, '1000');
        $taxRule = $this->fixtures->taxRule(['isDefault' => false]);
        (new TaxRuleCountry())
            ->setTaxRuleId($taxRule->getId())
            ->setCountryId($cart->getCartAddressRelatedByAddressDeliveryId()->getCountryId())
            ->setTaxId($this->fixtures->tax(['requirements' => ['percent' => '20'], 'title' => 'VAT 20'])->getId())
            ->setPosition(1)
            ->save($connection);
        $product = $cart->getCartItems()->getFirst()->getProduct();
        ProductQuery::create()->filterById($product->getId())->update(['TaxRuleId' => $taxRule->getId()], $connection);
        $product->reload();

        $invoice = new CartAddress();
        $invoice->copyFrom($billing);
        $invoice->save($connection);
        $cart->setAddressInvoiceId($invoice->getId())->save($connection);

        return $cart;
    }
}
