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

use Thelia\Domain\TradeTerms\TradeTermsModuleFilter;
use Thelia\Model\Module;
use Thelia\Model\TradeTermsModuleQuery;
use Thelia\Module\BaseModule;

/**
 * What a set of trade terms leaves open once a module it allowed is deleted.
 */
final class TradeTermsModuleDeletionTest extends OnAccountCheckoutTestCase
{
    public function testDeletingTheOnlyPaymentModuleTheTermsAllowOpensNoOther(): void
    {
        $customer = $this->customer();
        $this->moduleRule($terms = $this->terms('one-payment'), $only = $this->module(BaseModule::PAYMENT_MODULE_TYPE), 'allow');
        $this->assignTo($terms, $customer);

        $only->delete($this->getPropelConnection());

        self::assertFalse($this->filter()->isPaymentModuleAllowed((int) $this->chequeModule()->getId(), $customer));
        self::assertTrue($this->filter()->isDeliveryModuleAllowed((int) $this->deliveryModule()->getId(), $customer), 'The other kind is left alone.');
    }

    public function testDeletingTheOnlyCarrierTheTermsAllowOpensNoOther(): void
    {
        $customer = $this->customer();
        $this->moduleRule($terms = $this->terms('one-carrier'), $only = $this->module(BaseModule::DELIVERY_MODULE_TYPE), 'allow');
        $this->assignTo($terms, $customer);

        $only->delete($this->getPropelConnection());

        self::assertFalse($this->filter()->isDeliveryModuleAllowed((int) $this->deliveryModule()->getId(), $customer));
        self::assertTrue($this->filter()->isPaymentModuleAllowed((int) $this->chequeModule()->getId(), $customer));
    }

    public function testAllowingAModuleAgainIsTheWayOut(): void
    {
        $customer = $this->customer();
        $this->moduleRule($terms = $this->terms('replaced'), $only = $this->module(BaseModule::PAYMENT_MODULE_TYPE), 'allow');
        $this->assignTo($terms, $customer);
        $only->delete($this->getPropelConnection());

        $this->moduleRule($terms, $this->chequeModule(), 'allow');

        self::assertTrue($this->filter()->isPaymentModuleAllowed((int) $this->chequeModule()->getId(), $customer));
        self::assertFalse($this->filter()->isPaymentModuleAllowed((int) $this->onAccountModule()->getId(), $customer));

        // Taken off by hand, the last rule of the list opens the kind again, as it always did.
        TradeTermsModuleQuery::create()->filterByTradeTermsId($terms->getId())->findOne()->delete($this->getPropelConnection());

        self::assertTrue($this->filter()->isPaymentModuleAllowed((int) $this->onAccountModule()->getId(), $customer));
    }

    public function testDeletingAModuleTheTermsDenyClosesNothing(): void
    {
        $customer = $this->customer();
        $this->moduleRule($terms = $this->terms('denied'), $denied = $this->module(BaseModule::PAYMENT_MODULE_TYPE), 'deny');
        $this->assignTo($terms, $customer);

        $denied->delete($this->getPropelConnection());

        self::assertTrue($this->filter()->isPaymentModuleAllowed((int) $this->chequeModule()->getId(), $customer));
    }

    private function filter(): TradeTermsModuleFilter
    {
        $this->getService('services_resetter')->reset();

        return $this->getService(TradeTermsModuleFilter::class);
    }

    private function module(int $type): Module
    {
        $code = 'Replaced'.uniqid();
        $module = (new Module())->setCode($code)->setFullNamespace($code.'\\'.$code)->setVersion('1.0.0')->setType($type)->setCategory('classic')->setActivate(BaseModule::IS_ACTIVATED);
        $module->save($this->getPropelConnection());

        return $module;
    }
}
