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

use Thelia\Domain\Taxation\Enum\VatRegime;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Country;
use Thelia\Model\OrderApprovalRequestItemQuery;
use Thelia\Model\State;
use Thelia\Model\TaxRule;
use Thelia\Model\TaxRuleCountry;

/**
 * An approval request freezes the taxes of each line where the order would tax it: under the
 * rules of the Union, a line that is not shipped follows the invoice country, as in the cart.
 */
final class OrderApprovalVatRegimeTest extends OrderApprovalTestCase
{
    protected function tearDown(): void
    {
        ConfigQuery::resetCache();

        parent::tearDown();
    }

    public function testALineThatIsNotShippedIsFrozenWithTheTaxOfTheInvoiceCountry(): void
    {
        ConfigQuery::write(VatRegime::CONFIG_KEY, VatRegime::ONE_STOP_SHOP->value);
        [$buyer, $approver, $company] = $this->buyerAndApprover();
        $cart = $this->readyCart($buyer, '300');
        $deliveryCountry = $cart->getCartAddressRelatedByAddressDeliveryId()?->getCountry() ?? throw new \LogicException('The cart is delivered.');
        $invoiceCountry = $this->fixtures->country(['isocode' => '724', 'isoalpha2' => 'ES', 'isoalpha3' => 'ESX', 'shopCountry' => false]);

        $download = $this->fixtures->product(
            $this->fixtures->category(),
            $this->taxRuleOf([[$deliveryCountry, '10'], [$invoiceCountry, '21']]),
            $cart->getCurrency() ?? $this->fixtures->currency(),
            ['baseQuantity' => 100],
        );
        $download->setVirtual(1)->save($this->getPropelConnection());
        $this->fixtures->cartItem($cart, $download, null, ['price' => '50', 'promoPrice' => '50']);
        $billing = $this->fixtures->address($approver, $invoiceCountry);
        $billing->setCompanyId($company->getId())->save($this->getPropelConnection());
        $company->setBillingAddressId((int) $billing->getId())->save($this->getPropelConnection());
        $cart->setAddressInvoiceId($this->fixtures->cartAddress(null, $invoiceCountry)->getId())->save($this->getPropelConnection());
        $cart->clearCartItems();

        $request = $this->submit($cart, $buyer);

        $item = OrderApprovalRequestItemQuery::create()
            ->filterByOrderApprovalRequestId($request->getId())
            ->filterByProductId($download->getId())
            ->findOne();
        /** @var list<array{tax_rate: string|null, tax_country: string|null}> $taxes */
        $taxes = json_decode((string) $item?->getTaxes(), true, flags: \JSON_THROW_ON_ERROR);

        self::assertSame([['21', 'ES']], array_map(static fn (array $tax): array => [$tax['tax_rate'], $tax['tax_country']], $taxes));
    }

    public function testALineDeliveredToAStateIsFrozenWithTheTaxOfTheState(): void
    {
        [$buyer] = $this->buyerAndApprover();
        $cart = $this->readyCart($buyer, '300');
        $address = $cart->getCartAddressRelatedByAddressDeliveryId() ?? throw new \LogicException('The cart is delivered.');
        $country = $address->getCountry();
        $state = (new State())->setCountryId($country->getId())->setIsocode('TF')->setVisible(1);
        $state->save($this->getPropelConnection());
        $address->setStateId($state->getId())->save($this->getPropelConnection());

        $taxRule = $this->taxRuleOf([[$country, '21']]);
        (new TaxRuleCountry())
            ->setTaxRuleId($taxRule->getId())
            ->setCountryId($country->getId())
            ->setStateId($state->getId())
            ->setTaxId($this->fixtures->tax(['requirements' => ['percent' => '7'], 'title' => 'State VAT'])->getId())
            ->setPosition(1)
            ->save($this->getPropelConnection());
        $product = $this->fixtures->product($this->fixtures->category(), $taxRule, $cart->getCurrency() ?? $this->fixtures->currency(), ['baseQuantity' => 100]);
        $this->fixtures->cartItem($cart, $product, null, ['price' => '50', 'promoPrice' => '50']);
        $cart->clearCartItems();

        $item = OrderApprovalRequestItemQuery::create()
            ->filterByOrderApprovalRequestId($this->submit($cart, $buyer)->getId())
            ->filterByProductId($product->getId())
            ->findOne();
        /** @var list<array{tax_rate: string|null}> $taxes */
        $taxes = json_decode((string) $item?->getTaxes(), true, flags: \JSON_THROW_ON_ERROR);

        self::assertSame(['7'], array_column($taxes, 'tax_rate'));
    }

    /**
     * @param list<array{0: Country, 1: string}> $rates
     */
    private function taxRuleOf(array $rates): TaxRule
    {
        $taxRule = $this->fixtures->taxRule(['isDefault' => false]);

        foreach ($rates as [$country, $percent]) {
            (new TaxRuleCountry())
                ->setTaxRuleId($taxRule->getId())
                ->setCountryId($country->getId())
                ->setTaxId($this->fixtures->tax(['requirements' => ['percent' => $percent], 'title' => 'VAT '.$percent])->getId())
                ->setPosition(1)
                ->save($this->getPropelConnection());
        }

        return $taxRule;
    }
}
