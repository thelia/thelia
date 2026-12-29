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

namespace Thelia\Tests\Integration\Core\Template;

use Symfony\Component\HttpFoundation\RequestStack;
use Thelia\Core\HttpFoundation\Session\Session;
use Thelia\Core\Template\Loop\LoopExecutor;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Country;
use Thelia\Model\Currency;
use Thelia\Model\LangQuery;
use Thelia\Model\Product;
use Thelia\Model\ProductPriceQuery;
use Thelia\Model\TaxRuleCountry;
use Thelia\Test\ActionIntegrationTestCase;
use Thelia\Tests\Support\Trait\ResetsPriceMemos;

/**
 * 0.6375 taxed at 20% is 0.7649999… as a float: unrounded, a theme formats the taxed price of a
 * loop as 0.76 while the cart charges 0.77 and the front API publishes 0.77.
 */
final class LoopTaxedPriceRoundingTest extends ActionIntegrationTestCase
{
    use ResetsPriceMemos;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();
        // The figures of this class are the ones of the historical rounding, not of a new shop.
        ConfigQuery::write('order_rounding_mode', (string) ConfigQuery::ROUNDING_MODE_SUM_OF_ROUNDINGS);

        $taxRule = $this->factory->taxRule(['isDefault' => false]);
        $tax = $this->factory->tax(['requirements' => ['percent' => '20.000000'], 'title' => 'VAT 20']);

        (new TaxRuleCountry())
            ->setTaxRuleId($taxRule->getId())
            ->setCountryId(Country::getDefaultCountry()->getId())
            ->setTaxId($tax->getId())
            ->setPosition(1)
            ->save($this->getPropelConnection());

        $this->product = $this->factory->product($this->factory->category(), $taxRule, Currency::getDefaultCurrency(), ['basePrice' => 0.6375, 'baseQuantity' => 10, 'title' => 'Taxed price rounding product']);
        ProductPriceQuery::create()
            ->filterByProductSaleElementsId($this->product->getDefaultSaleElements()->getId())
            ->update(['PromoPrice' => '0.6375'], null, true);
        $this->resetPriceMemos();
    }

    protected function tearDown(): void
    {
        $this->resetPriceMemos();

        parent::tearDown();
    }

    public function testTheProductLoopPublishesItsTaxedPricesToTheCent(): void
    {
        $row = $this->row('product', ['id' => $this->product->getId()]);

        self::assertSame(0.77, $row['TAXED_PRICE']);
        self::assertSame(0.77, $row['TAXED_PROMO_PRICE']);
        self::assertSame(0.77, $row['BEST_TAXED_PRICE']);
        self::assertEqualsWithDelta(0.1325, $row['PRICE_TAX'], 1e-9, 'The tax is what the rounded taxed price adds to the untaxed one.');
    }

    public function testTheComplexProductLoopPublishesItsTaxedPriceToTheCent(): void
    {
        $row = $this->row('product', ['id' => $this->product->getId(), 'complex' => 1]);

        self::assertSame(0.77, $row['BEST_TAXED_PRICE']);
        self::assertEqualsWithDelta(0.1325, $row['BEST_PRICE_TAX'], 1e-9);
    }

    public function testTheSaleElementLoopPublishesItsTaxedPricesToTheCent(): void
    {
        $row = $this->row('product_sale_elements', ['id' => $this->product->getDefaultSaleElements()->getId()]);

        self::assertSame(0.77, $row['TAXED_PRICE']);
        self::assertSame(0.77, $row['TAXED_PROMO_PRICE']);
        self::assertEqualsWithDelta(0.1325, $row['PRICE_TAX'], 1e-9);
    }

    public function testTheCartLoopPublishesTheUnitTaxedPricesItCharges(): void
    {
        $cart = $this->factory->cart(null, ['currency' => Currency::getDefaultCurrency()]);
        $this->factory->cartItem($cart, $this->product, null, ['quantity' => 2.0, 'price' => '0.6375', 'promoPrice' => '0.6375']);
        $this->session()->setSessionCart($cart);

        $lang = LangQuery::create()->filterByByDefault(1)->findOne() ?? LangQuery::create()->findOne();
        $row = $this->row('cart', ['lang' => $lang?->getId()]);

        self::assertSame(0.77, $row['TAXED_PRICE']);
        self::assertSame(0.77, $row['PROMO_TAXED_PRICE']);
        self::assertSame(0.77, $row['REAL_TAXED_PRICE']);
        self::assertSame(1.54, $row['TOTAL_TAXED_PRICE'], 'The unit price times the quantity is the line total.');
    }

    private function session(): Session
    {
        $session = $this->getService(RequestStack::class)->getCurrentRequest()?->getSession();
        self::assertInstanceOf(Session::class, $session);

        return $session;
    }

    /**
     * @param array<string, mixed> $arguments
     *
     * @return array<string, mixed>
     */
    private function row(string $loop, array $arguments): array
    {
        $rows = [];

        foreach ($this->getService(LoopExecutor::class)->execute($loop, $arguments) as $row) {
            $rows[] = $row->getVarVal();
        }

        self::assertCount(1, $rows);

        return $rows[0];
    }
}
