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

use Thelia\Core\Event\Delivery\DeliveryPostageEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Domain\Credit\Service\OnAccountModules;
use Thelia\Domain\TradeTerms\TradeTermsModuleFilter;
use Thelia\Domain\TradeTerms\TradeTermsResolver;
use Thelia\Model\Area;
use Thelia\Model\AreaDeliveryModule;
use Thelia\Model\Cart;
use Thelia\Model\Country;
use Thelia\Model\CountryArea;
use Thelia\Model\Customer;
use Thelia\Model\Module;
use Thelia\Model\ModuleQuery;
use Thelia\Model\OrderPostage;
use Thelia\Model\TradeTerms;
use Thelia\Model\TradeTermsAssignment;
use Thelia\Model\TradeTermsModule;
use Thelia\Tests\Integration\Company\OrderCompanyTestCase;
use Thelia\Tests\Support\Payment\OnAccountTestPaymentModule;
use Thelia\Tests\Support\Payment\UsesInstantPaymentModules;

/**
 * What the tests of the payment on account at checkout share: a customer with trade terms, a
 * module on account, carts priced and placed the way the checkout places them.
 */
abstract class OnAccountCheckoutTestCase extends OrderCompanyTestCase
{
    use UsesInstantPaymentModules;

    /** @var list<array{string, callable}> */
    private array $heard = [];

    protected function setUp(): void
    {
        parent::setUp();

        foreach ([TradeTermsResolver::class, TradeTermsModuleFilter::class, OnAccountModules::class, \Thelia\Domain\Credit\Service\OutstandingCalculator::class] as $service) {
            $this->getService($service)->reset();
        }
    }

    protected function tearDown(): void
    {
        $this->signOut();
        $this->uninstallThePaymentModules(static::getContainer());

        foreach ($this->heard as [$eventName, $listener]) {
            $this->dispatcher->removeListener($eventName, $listener);
        }

        parent::tearDown();
    }

    protected function listen(string $eventName, callable $listener, int $priority): void
    {
        $this->dispatcher->addListener($eventName, $listener, $priority);
        $this->heard[] = [$eventName, $listener];
    }

    /**
     * @param array<string, mixed> $values columns by their name in the model
     */
    protected function terms(string $code, array $values = []): TradeTerms
    {
        $terms = new TradeTerms();
        $terms->setCode($code.uniqid());
        $terms->setLocale('en_US')->setTitle($code);

        foreach ($values as $column => $value) {
            $terms->{'set'.$column}($value);
        }

        $terms->save($this->getPropelConnection());

        return $terms;
    }

    protected function assignTo(TradeTerms $terms, Customer $customer): void
    {
        (new TradeTermsAssignment())->setTradeTermsId($terms->getId())->setCustomerId($customer->getId())->save($this->getPropelConnection());
    }

    protected function moduleRule(TradeTerms $terms, Module $module, string $access): void
    {
        (new TradeTermsModule())->setTradeTermsId($terms->getId())->setModuleId($module->getId())->setAccess($access)->save($this->getPropelConnection());
    }

    /**
     * A customer who may owe $limit on account, with the delay of the terms given.
     *
     * @param array<string, mixed> $values
     */
    protected function creditCustomer(string $limit, array $values = []): Customer
    {
        $customer = $this->customer();
        $this->assignTo($this->terms('credit', ['CreditLimit' => $limit, 'PaymentDelayDays' => 30] + $values), $customer);

        return $customer;
    }

    protected function onAccountModule(): Module
    {
        return $this->installPaymentModule(OnAccountTestPaymentModule::class, static::getContainer(), $this->getPropelConnection());
    }

    protected function chequeModule(): Module
    {
        return ModuleQuery::create()->findOneByCode('Cheque') ?? throw new \RuntimeException('No payment module installed.');
    }

    protected function deliveryModule(): Module
    {
        return ModuleQuery::create()->findOneByCode('CustomDelivery') ?? throw new \RuntimeException('No delivery module installed.');
    }

    /**
     * A cart of one line worth $price, ready to be ordered: both addresses, a carrier that serves
     * them for nothing, and $payment as its payment module.
     */
    protected function readyCart(Customer $buyer, string $price, ?Module $payment = null): Cart
    {
        $country = $this->fixtures->country();
        $delivery = $this->deliveryModule();
        $this->serveCountryWith($delivery->getId(), $country);
        $this->listen(TheliaEvents::MODULE_DELIVERY_GET_POSTAGE, static function (DeliveryPostageEvent $event): void {
            $event->setValidModule(true);
            $event->setPostage(new OrderPostage(0.0, 0.0, 'VAT'));
            $event->stopPropagation();
        }, 512);

        $this->fixtures->address($buyer, $country);
        $cart = $this->cartOf($buyer, $price);
        $cart
            ->setAddressDeliveryId($this->fixtures->cartAddress(null, $country)->getId())
            ->setAddressInvoiceId($this->fixtures->cartAddress(null, $country)->getId())
            ->setDeliveryModuleId($delivery->getId())
            ->setPaymentModuleId(($payment ?? $this->onAccountModule())->getId())
            ->save($this->getPropelConnection());

        return $cart;
    }

    protected function serveCountryWith(int $moduleId, Country $country): void
    {
        $area = (new Area())->setName('On account area '.uniqid());
        $area->save($this->getPropelConnection());
        (new CountryArea())->setAreaId($area->getId())->setCountryId($country->getId())->save($this->getPropelConnection());
        (new AreaDeliveryModule())->setAreaId($area->getId())->setDeliveryModuleId($moduleId)->save($this->getPropelConnection());
    }

    /**
     * Signs the customer in with their cart, as the theme reads the options through the session.
     */
    protected function signIn(?Customer $customer, Cart $cart): void
    {
        $session = static::getContainer()->get('request_stack')->getCurrentRequest()?->getSession();
        \assert($session instanceof \Thelia\Core\HttpFoundation\Session\Session);
        $session->setCustomerUser($customer);
        $session->setSessionCart($cart);
    }

    protected function signOut(): void
    {
        $session = static::getContainer()->get('request_stack')->getCurrentRequest()?->getSession();
        \assert($session instanceof \Thelia\Core\HttpFoundation\Session\Session);
        $session->setSessionCart(null);
        $session->setCustomerUser(null);
    }
}
