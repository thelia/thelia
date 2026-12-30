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

namespace Thelia\Tests\Integration\Domain\Taxation;

use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Contracts\Translation\TranslatorInterface;
use Thelia\Condition\ConditionCollection;
use Thelia\Condition\ConditionFactory;
use Thelia\Condition\Operators;
use Thelia\Core\Security\SecurityContext;
use Thelia\Core\Template\Element\BaseLoop;
use Thelia\Core\Template\Element\LoopResultRow;
use Thelia\Core\Template\Loop\Cart as CartLoop;
use Thelia\Core\Template\Loop\ProductSaleElements as ProductSaleElementsLoop;
use Thelia\Domain\Catalog\Bundle\BundleComposition;
use Thelia\Domain\Catalog\Bundle\BundleCompositionService;
use Thelia\Domain\Catalog\DTO\ReferenceQuantity;
use Thelia\Domain\Catalog\DTO\ReferenceQuantityLines;
use Thelia\Domain\Order\OrderFacade;
use Thelia\Domain\Pricing\BundleQuoter;
use Thelia\Domain\Promotion\Coupon\Type\BuyXGetY;
use Thelia\Domain\Promotion\Coupon\Type\FreeProduct;
use Thelia\Domain\QuickOrder\Service\ReferenceResolver;
use Thelia\Model\Cart;
use Thelia\Model\Country;
use Thelia\Model\Currency;
use Thelia\Model\Customer;
use Thelia\Model\ModuleQuery;
use Thelia\Model\OrderStatusQuery;
use Thelia\Model\Product;
use Thelia\Model\State;
use Thelia\Model\TaxRule;
use Thelia\Model\TaxRuleCountry;
use Thelia\Tests\Integration\Domain\Catalog\Bundle\BuildsBundles;
use Thelia\Tests\Integration\Domain\Promotion\ActionIntegrationPromotionTestCase;

/**
 * A shop whose state has a rate of its own (10 %) under the rate of its country (20 %), and a buyer
 * living there: every price shown and every discount granted is reckoned at the rate the order is
 * charged with.
 */
final class StateTaxAgreementTest extends ActionIntegrationPromotionTestCase
{
    use BuildsBundles;

    private State $state;

    private TaxRule $stateTaxRule;

    private Customer $buyer;

    protected function setUp(): void
    {
        parent::setUp();

        $country = Country::getDefaultCountry();
        $this->state = (new State())->setCountryId($country->getId())->setIsocode('ZZ')->setVisible(1);
        $this->state->setLocale('en_US')->setTitle('State with a reduced rate');
        $this->state->save($this->getPropelConnection());

        $this->stateTaxRule = $this->factory->taxRule(['isDefault' => false]);
        $this->rate($this->stateTaxRule, null, '20');
        $this->rate($this->stateTaxRule, $this->state, '10');

        $this->buyer = $this->factory->customer($this->factory->customerTitle());
        $this->factory->address($this->buyer, $country)
            ->setStateId($this->state->getId())
            ->setIsDefault(1)
            ->save($this->getPropelConnection());
        $this->getService(SecurityContext::class)->setCustomerUser($this->buyer);
    }

    public function testTheCombinationAndTheCartLoopsShowThePricesOfTheState(): void
    {
        $product = $this->taxedProduct();
        $cart = $this->cartOfTwo($product);
        $this->session()->setSessionCart($cart);

        $combination = $this->firstRowOf(ProductSaleElementsLoop::class, ['product' => $product->getId()]);
        $line = $this->firstRowOf(CartLoop::class, []);

        self::assertSame(110.0, (float) $combination->get('TAXED_PRICE'));
        self::assertSame(110.0, (float) $line->get('TAXED_PRICE'));
        self::assertSame(220.0, (float) $line->get('TOTAL_TAXED_PRICE'));
        self::assertSame(220.0, (float) $line->get('REAL_TOTAL_TAXED_PRICE'));
    }

    public function testAPercentageDiscountIsOfTheAmountChargedAndTheOrderTotalsWhatTheCartShowed(): void
    {
        $this->automaticPromotion('thelia.coupon.type.remove_x_percent', ['percentage' => 10], $this->atLeastOneLine());
        $cart = $this->cartOfTwo($this->taxedProduct());
        $this->recomputeDiscount();
        $cart->reload();

        self::assertSame(22.0, (float) $cart->getDiscount());

        $shown = $cart->getTaxedAmount(Country::getDefaultCountry(), true, $this->state);

        self::assertSame(198.0, $shown);
        $tax = 0.0;
        $charged = $this->placeOrder($cart)->getTotalAmount($tax);

        self::assertSame($shown, $charged);
    }

    public function testAUnitOfferedByALotIsWorthWhatItIsChargedAt(): void
    {
        $this->automaticPromotion('thelia.coupon.type.buy_x_get_y', [
            BuyXGetY::TRIGGER_SCOPE_FIELD => BuyXGetY::TRIGGER_SCOPE_CART,
            BuyXGetY::TRIGGER_QUANTITY_FIELD => 2,
            BuyXGetY::TARGET_MODE_FIELD => BuyXGetY::TARGET_MODE_CHEAPEST,
            BuyXGetY::OFFERED_QUANTITY_FIELD => 1,
            BuyXGetY::DISCOUNT_TYPE_FIELD => BuyXGetY::DISCOUNT_TYPE_FREE,
        ], $this->atLeastOneLine());
        $cart = $this->cartOfTwo($this->taxedProduct());
        $this->recomputeDiscount();
        $cart->reload();

        self::assertSame(110.0, (float) $cart->getDiscount());
    }

    public function testAFreeProductIsWorthWhatItsLineCounts(): void
    {
        $trigger = $this->taxedProduct();
        $gift = $this->taxedProduct();
        $this->automaticPromotion('thelia.coupon.type.free_product', [
            FreeProduct::PRODUCTS_LIST => [$trigger->getId()],
            FreeProduct::CATEGORY_ID => 0,
            FreeProduct::OFFERED_PRODUCT_ID => $gift->getId(),
            FreeProduct::OFFERED_CATEGORY_ID => $gift->getDefaultCategoryId(),
        ], $this->atLeastOneLine());
        $cart = $this->cartOfTwo($trigger);
        $this->recomputeDiscount();
        $cart->reload();

        self::assertSame(110.0, (float) $cart->getDiscount());
    }

    public function testABundleIsQuotedAtTheRateOfTheState(): void
    {
        $compositions = $this->getService(BundleCompositionService::class);
        $example = $this->exampleBundle($this->factory, $compositions);
        $bundle = $example['bundle'];
        $bundle->setTaxRuleId($this->stateTaxRule->getId())->save($this->getPropelConnection());

        $quote = $this->getService(BundleQuoter::class)->quote(
            (int) $bundle->getId(),
            (int) $this->saleElementsOf($bundle)->getId(),
            BundleComposition::fromArray([
                ['bundleItemId' => $example['bike']->getId(), 'quantity' => 1],
                ['bundleItemId' => $example['helmet']->getId(), 'quantity' => 2],
                ['bundleItemId' => $example['lock']->getId(), 'quantity' => 0],
            ]),
            Currency::getDefaultCurrency(),
        );

        self::assertNotNull($quote);
        self::assertEqualsWithDelta($quote->untaxedPrice * 1.1, $quote->taxedPrice, 0.001);
    }

    public function testAQuickOrderLineIsPricedAtTheRateOfTheState(): void
    {
        $reference = (string) $this->defaultPseFor($this->taxedProduct())->getRef();

        $table = $this->getService(ReferenceResolver::class)->resolve(
            $this->buyer,
            new ReferenceQuantityLines([new ReferenceQuantity($reference, 1.0, null)]),
            Currency::getDefaultCurrency(),
        );

        self::assertSame(110.0, $table->lines[0]->taxedUnitPrice);
    }

    private function rate(TaxRule $taxRule, ?State $state, string $percent): void
    {
        $tax = $this->factory->tax(['requirements' => ['percent' => $percent.'.000000'], 'title' => 'VAT '.$percent]);
        (new TaxRuleCountry())
            ->setTaxRuleId($taxRule->getId())
            ->setCountryId(Country::getDefaultCountry()->getId())
            ->setStateId($state?->getId())
            ->setTaxId($tax->getId())
            ->setPosition(1)
            ->save($this->getPropelConnection());
    }

    private function taxedProduct(): Product
    {
        return $this->factory->product($this->factory->category(), $this->stateTaxRule, Currency::getDefaultCurrency(), [
            'basePrice' => 100.0,
            'baseQuantity' => 100,
        ]);
    }

    private function cartOfTwo(Product $product): Cart
    {
        $cart = $this->newEmptyCart();
        $this->addItem($cart, $product, 2);

        return $cart;
    }

    /**
     * @param class-string<BaseLoop> $class
     * @param array<string, mixed>   $arguments
     */
    private function firstRowOf(string $class, array $arguments): LoopResultRow
    {
        $loop = $this->getService($class);
        $loop->init(
            static::getContainer(),
            $this->getService(RequestStack::class),
            $this->dispatcher,
            $this->getService(SecurityContext::class),
            $this->getService(TranslatorInterface::class),
            [],
            'test',
        );
        $loop->initializeArgs($arguments);
        $pagination = null;

        foreach ($loop->exec($pagination) as $row) {
            return $row;
        }

        self::fail('The loop returned no row.');
    }

    private function atLeastOneLine(): string
    {
        $conditions = new ConditionCollection();
        $conditions[] = $this->getService(ConditionFactory::class)->build(
            'thelia.condition.match_for_x_articles',
            ['quantity' => Operators::SUPERIOR_OR_EQUAL],
            ['quantity' => 1],
        );

        return $this->getService(ConditionFactory::class)->serializeConditionCollection($conditions);
    }

    private function placeOrder(Cart $cart): \Thelia\Model\Order
    {
        $address = $this->factory->orderAddress();
        $address->setStateId($this->state->getId())->setCountryId(Country::getDefaultCountry()->getId())->save($this->getPropelConnection());

        $sessionOrder = $this->session()->getOrder();
        $sessionOrder
            ->setDeliveryOrderAddressId($address->getId())
            ->setInvoiceOrderAddressId($address->getId())
            ->setStatusId(OrderStatusQuery::getNotPaidStatus()?->getId())
            ->setDeliveryModuleId(ModuleQuery::create()->findOneByCode('CustomDelivery')?->getId())
            ->setPaymentModuleId(ModuleQuery::create()->findOneByCode('Cheque')?->getId())
            ->setPostage('0')
            ->setPostageTax('0');

        $cartAddress = $this->factory->cartAddress(null, Country::getDefaultCountry());
        $cartAddress->setStateId($this->state->getId())->save($this->getPropelConnection());
        $cart->setAddressDeliveryId($cartAddress->getId())->setAddressInvoiceId($cartAddress->getId())->save($this->getPropelConnection());

        return $this->getService(OrderFacade::class)->createOrder(
            $this->dispatcher,
            $sessionOrder,
            Currency::getDefaultCurrency(),
            $this->factory->lang(),
            $cart,
            $this->buyer,
            useOrderDefinedAddresses: true,
        );
    }
}
