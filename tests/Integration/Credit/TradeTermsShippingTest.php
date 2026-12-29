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

namespace Thelia\Tests\Integration\Credit;

use Thelia\Api\Resource\DeliveryModuleOption;
use Thelia\Core\Template\Loop\LoopExecutor;
use Thelia\Domain\Cart\Service\CartGuard;
use Thelia\Domain\Checkout\Exception\InvalidDeliveryException;
use Thelia\Domain\Shipping\ProductRule\ProductShippingRuleQuoter;
use Thelia\Domain\Shipping\Service\DeliveryModuleEligibilityChecker;
use Thelia\Domain\TradeTerms\TradeTermsModuleFilter;
use Thelia\Model\Cart;
use Thelia\Model\Customer;
use Thelia\Model\LangQuery;
use Thelia\Model\Module;
use Thelia\Model\ModuleQuery;
use Thelia\Model\OrderPostage;
use Thelia\Module\BaseModule;

/**
 * What the trade terms of a customer do to the carriers they are offered and to what the delivery costs them.
 */
final class TradeTermsShippingTest extends OnAccountCheckoutTestCase
{
    public function testACustomerWithoutTermsIsOfferedTheCarrier(): void
    {
        $customer = $this->customer();
        $cart = $this->readyCart($customer, '10');

        self::assertTrue($this->isEligible($cart));
        $this->getService(CartGuard::class)->checkValidDelivery($cart);
        self::assertContains($this->deliveryModule()->getId(), $this->loopIds($customer, $cart));
    }

    public function testACarrierTheTermsDenyIsNeitherOfferedNorAcceptedAtTheValidation(): void
    {
        $customer = $this->customer();
        $this->moduleRule($terms = $this->terms('no-carrier'), $this->deliveryModule(), 'deny');
        $this->assignTo($terms, $customer);
        $cart = $this->readyCart($customer, '10');

        self::assertFalse($this->isEligible($cart));
        self::assertNotContains($this->deliveryModule()->getId(), $this->loopIds($customer, $cart));

        $this->expectException(InvalidDeliveryException::class);
        $this->getService(CartGuard::class)->checkValidDelivery($cart);
    }

    public function testARestrictiveAllowClosesTheCarriersItDoesNotList(): void
    {
        $customer = $this->customer();
        $other = $this->otherDeliveryModule();
        $this->moduleRule($terms = $this->terms('only-other'), $other, 'allow');
        $this->assignTo($terms, $customer);
        $cart = $this->readyCart($customer, '10');

        self::assertFalse($this->isEligible($cart));
    }

    public function testTheDeliveryTheShopSetsOnAVirtualCartStaysOpenUnlessItIsDenied(): void
    {
        $virtualDelivery = ModuleQuery::create()->findOneByCode('VirtualProductDelivery') ?? throw new \LogicException('Seeded.');
        $filter = $this->getService(TradeTermsModuleFilter::class);

        $oneCarrier = $this->customer();
        $this->moduleRule($terms = $this->terms('one-carrier'), $this->deliveryModule(), 'allow');
        $this->assignTo($terms, $oneCarrier);
        $denied = $this->customer();
        $this->moduleRule($terms = $this->terms('no-virtual'), $virtualDelivery, 'deny');
        $this->assignTo($terms, $denied);

        self::assertTrue($filter->isDeliveryModuleAllowed((int) $virtualDelivery->getId(), $oneCarrier));
        self::assertFalse($filter->isDeliveryModuleAllowed((int) $this->otherDeliveryModule()->getId(), $oneCarrier));
        self::assertFalse($filter->isDeliveryModuleAllowed((int) $virtualDelivery->getId(), $denied));
    }

    public function testAnAllowOnAPaymentModuleLeavesTheCarriersAlone(): void
    {
        $customer = $this->customer();
        $this->moduleRule($terms = $this->terms('only-cheque'), $this->chequeModule(), 'allow');
        $this->assignTo($terms, $customer);

        self::assertTrue($this->isEligible($this->readyCart($customer, '10')));
    }

    public function testTheOwnFreeDeliveryWaivesThePostageFromTheThreshold(): void
    {
        $customer = $this->customer();
        $this->assignTo($this->terms('franco', ['FreeShippingFrom' => '100']), $customer);

        self::assertSame(0.0, $this->quotedPostage($this->readyCart($customer, '100'))->getAmount(), 'The threshold itself is reached.');
        self::assertSame(0.0, $this->quotedPostage($this->readyCart($customer, '250'))->getAmount());
        self::assertSame(9.9, $this->quotedPostage($this->readyCart($customer, '99.99'))->getAmount());
    }

    public function testTermsWithoutAThresholdAndOtherCustomersKeepTheirPostage(): void
    {
        $noThreshold = $this->customer();
        $this->assignTo($this->terms('no-franco'), $noThreshold);
        $franco = $this->customer();
        $this->assignTo($this->terms('franco', ['FreeShippingFrom' => '100']), $franco);

        self::assertSame(9.9, $this->quotedPostage($this->readyCart($noThreshold, '500'))->getAmount());
        self::assertSame(9.9, $this->quotedPostage($this->readyCart($this->customer(), '500'))->getAmount());
    }

    public function testTheListedDeliveryOptionsFollowTheOwnFreeDelivery(): void
    {
        $customer = $this->customer();
        $this->assignTo($this->terms('franco', ['FreeShippingFrom' => '100']), $customer);

        self::assertSame(0.0, $this->quotedOption($this->readyCart($customer, '250'))->getPostage());
        self::assertSame(9.9, $this->quotedOption($this->readyCart($customer, '99.99'))->getPostage());
    }

    private function quotedOption(Cart $cart): DeliveryModuleOption
    {
        $address = $cart->getCartAddressRelatedByAddressDeliveryId();
        $this->getService(\Thelia\Domain\TradeTerms\TradeTermsResolver::class)->reset();

        $options = $this->getService(ProductShippingRuleQuoter::class)->quoteOptions(
            $this->deliveryModule(),
            $cart,
            $address->getCountry(),
            static fn (): array => [(new DeliveryModuleOption())->setCode('standard')->setPostage(9.9)->setPostageTax(0.0)->setPostageUntaxed(9.9)],
            $address->getState(),
        );

        return $options[0] ?? throw new \LogicException('The carrier listed nothing.');
    }

    private function isEligible(Cart $cart): bool
    {
        $address = $cart->getCartAddressRelatedByAddressDeliveryId();

        return $this->getService(DeliveryModuleEligibilityChecker::class)->isEligible($this->deliveryModule(), $cart, $address->getCountry(), $address->getState(), $address->getZipcode());
    }

    private function quotedPostage(Cart $cart): OrderPostage
    {
        $address = $cart->getCartAddressRelatedByAddressDeliveryId();
        $this->getService(\Thelia\Domain\TradeTerms\TradeTermsResolver::class)->reset();

        $postage = $this->getService(ProductShippingRuleQuoter::class)->quote(
            $this->deliveryModule(),
            $cart,
            $address->getCountry(),
            $address->getState(),
            static fn (): OrderPostage => new OrderPostage(9.9, 0.0, 'VAT'),
        );

        return $postage ?? throw new \LogicException('The carrier quoted nothing.');
    }

    /**
     * @return list<int>
     */
    private function loopIds(Customer $customer, Cart $cart): array
    {
        $this->signIn($customer, $cart);
        $this->getService(\Thelia\Domain\TradeTerms\TradeTermsResolver::class)->reset();
        $address = $cart->getCartAddressRelatedByAddressDeliveryId();
        $lang = LangQuery::create()->filterByByDefault(1)->findOne() ?? LangQuery::create()->findOne();
        $ids = [];

        foreach ($this->getService(LoopExecutor::class)->execute('delivery', ['lang' => $lang->getId(), 'country' => $address->getCountryId()]) as $row) {
            $ids[] = (int) $row->getVarVal()['ID'];
        }

        return $ids;
    }

    private function otherDeliveryModule(): Module
    {
        $module = (new Module())
            ->setCode('OtherCarrier'.uniqid())
            ->setFullNamespace('OtherCarrier\\OtherCarrier')
            ->setVersion('1.0.0')
            ->setType(BaseModule::DELIVERY_MODULE_TYPE)
            ->setCategory('delivery')
            ->setActivate(BaseModule::IS_ACTIVATED);
        $module->save($this->getPropelConnection());

        return $module;
    }
}
