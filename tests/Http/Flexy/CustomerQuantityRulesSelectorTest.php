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

namespace Thelia\Tests\Http\Flexy;

use Propel\Runtime\ActiveQuery\Criteria;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Thelia\Core\Template\TemplateHelperInterface;
use Thelia\Domain\Catalog\Quantity\PackagingCode;
use Thelia\Domain\Catalog\Quantity\QuantityConstraints;
use Thelia\Model\Cart;
use Thelia\Model\CartItemQuery;
use Thelia\Model\CartQuery;
use Thelia\Model\Customer;
use Thelia\Model\Product;
use Thelia\Model\ProductSaleElements;
use Thelia\Model\QuantityRule as QuantityRuleModel;
use Thelia\Model\QuantityRuleAssignment;
use Thelia\Model\QuantityRuleItem;
use Thelia\Test\FixtureFactory;
use Thelia\Test\WebIntegrationTestCase;
use Thelia\Tests\Support\Flexy\CustomerSessionInjector;

final class CustomerQuantityRulesSelectorTest extends WebIntegrationTestCase
{
    private const SELECTOR_TEMPLATE = 'components/Organisms/PseSelector/Base.html.twig';

    private const RESOLVED_RULES_MARKER = 'enteredPackages';

    private const URL = 'flexy-customer-quantity-rules-test.html';

    private ?CustomerSessionInjector $injector = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->skipUnlessTheThemeCarries(self::SELECTOR_TEMPLATE, self::RESOLVED_RULES_MARKER);
        $this->injector = new CustomerSessionInjector();
        $this->getService(EventDispatcherInterface::class)->addSubscriber($this->injector);
    }

    protected function tearDown(): void
    {
        $this->injector?->clear();

        parent::tearDown();
    }

    public function testTheSelectorStartsAtTheMinimumTheCombinationInheritsFromItsProduct(): void
    {
        $this->productSoldBy(new QuantityConstraints(minQuantity: 12.0, step: 6.0));

        $choices = $this->openTheSheet()->filter('select[name$="[quantity]"] option')->each(
            static fn (Crawler $option): string => (string) $option->attr('value'),
        );

        self::assertSame(['12', '18', '24'], \array_slice($choices, 0, 3));
    }

    public function testTheMaximumBoundsTheStepperOfAProductWithoutStockToCount(): void
    {
        $product = $this->productSoldBy(new QuantityConstraints(maxQuantity: 10.0));
        $product->setVirtual(1)->save($this->getPropelConnection());

        self::assertSame('10', $this->openTheSheet()->filter('input[name$="[quantity]"]')->attr('max'));
    }

    public function testTheMaximumAndTheStockBoundTheStepperTogether(): void
    {
        $this->productSoldBy(new QuantityConstraints(maxQuantity: 10.0));

        self::assertSame('10', $this->openTheSheet()->filter('input[name$="[quantity]"]')->attr('max'), 'the maximum, under the stock');
    }

    public function testTheStockBoundsTheStepperWhenItIsUnderTheMaximum(): void
    {
        $this->productSoldBy(new QuantityConstraints(maxQuantity: 10.0), 7);

        self::assertSame('7', $this->openTheSheet()->filter('input[name$="[quantity]"]')->attr('max'));
    }

    public function testARefusedQuantityIsOfferedTheOneTheCartTakesAndAddsItInOneClick(): void
    {
        $this->productSoldBy(new QuantityConstraints(minQuantity: 12.0));
        $cart = $this->openASessionWithACart();

        $refused = $this->liveAction($this->openTheSheet(), 'save', ['quantity' => '5']);

        self::assertSame(422, $this->client->getResponse()->getStatusCode());
        $button = $refused->filter('[role="alert"] button[data-live-action-param="addSuggestedQuantity"]');
        self::assertCount(1, $button, 'the refusal comes with the quantity the cart takes');
        self::assertSame('12', $button->attr('data-live-quantity-param'));
        self::assertSame(0, CartItemQuery::create()->filterByCartId($cart->getId())->count());

        $this->liveAction($refused, 'addSuggestedQuantity', [], ['quantity' => 12]);

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        $line = CartItemQuery::create()->filterByCartId($cart->getId())->findOne();
        self::assertNotNull($line);
        self::assertSame(12.0, (float) $line->getQuantity());
    }

    public function testARefusedQuantityWithTheProductInTheCartIsOfferedTheQuantityToAdd(): void
    {
        $this->productSoldBy(new QuantityConstraints(minQuantity: 12.0, step: 6.0));
        $cart = $this->openASessionWithACart();
        $this->liveAction($this->openTheSheet(), 'save', ['quantity' => '12']);

        $refused = $this->liveAction($this->openTheSheet(), 'save', ['quantity' => '13']);

        self::assertSame(422, $this->client->getResponse()->getStatusCode());
        self::assertSame('18', $refused->filter('[role="alert"] button[data-live-action-param="addSuggestedQuantity"]')->attr('data-live-quantity-param'));

        $this->liveAction($refused, 'addSuggestedQuantity', [], ['quantity' => 18]);

        self::assertSame(30.0, (float) CartItemQuery::create()->filterByCartId($cart->getId())->findOne()?->getQuantity());
    }

    public function testAProductSoldByThePieceIsTypedInUnitsEvenWithACarton(): void
    {
        $this->productSoldBy(new QuantityConstraints(packagingQuantity: 12.0, packagingCode: PackagingCode::CARTON), 5);
        $sheet = $this->openTheSheet();

        self::assertCount(0, $sheet->filter('input[data-molecules--button--quantity-target="output"]'), 'one piece is sold: no whole number of cartons');
        self::assertSame('1', $sheet->filter('input[name$="[quantity]"]')->attr('value'));
    }

    public function testACartonSheetBringsAQuantityAboveTheStockDownToWholeCartons(): void
    {
        $this->productSoldBy(new QuantityConstraints(step: 12.0, packagingQuantity: 12.0, packagingCode: PackagingCode::CARTON), 40);
        $cart = $this->openASessionWithACart();

        $this->liveAction($this->openTheSheet(), 'save', ['quantity' => '48']);

        self::assertSame(36.0, (float) CartItemQuery::create()->filterByCartId($cart->getId())->findOne()?->getQuantity());
    }

    public function testACartonSheetAddsTheCartonsItShowsRatherThanAQuantityOutOfThem(): void
    {
        $this->productSoldBy(new QuantityConstraints(step: 12.0, packagingQuantity: 12.0, packagingCode: PackagingCode::CARTON));
        $cart = $this->openASessionWithACart();

        $this->liveAction($this->openTheSheet(), 'save', ['quantity' => '18']);

        self::assertSame(12.0, (float) CartItemQuery::create()->filterByCartId($cart->getId())->findOne()?->getQuantity());
    }

    public function testCartonsAreTypedAndTheCartReceivesTheUnitsTheyHold(): void
    {
        $this->productSoldBy(new QuantityConstraints(step: 12.0, packagingQuantity: 12.0, packagingCode: PackagingCode::CARTON));
        $cart = $this->openASessionWithACart();
        $sheet = $this->openTheSheet();

        $posted = $sheet->filter('input[type="hidden"][name$="[quantity]"][data-molecules--button--quantity-target="output"]');
        self::assertCount(1, $posted, 'the units travel in a hidden field');
        self::assertSame('12', $posted->attr('value'));
        self::assertSame('1', $sheet->filter('input[data-molecules--button--quantity-target="input"]')->attr('value'), 'one carton to start with');

        $this->liveAction($sheet, 'save', ['quantity' => '24']);

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertSame(24.0, (float) CartItemQuery::create()->filterByCartId($cart->getId())->findOne()?->getQuantity());
    }

    public function testHalfACartonSoldIsTypedInUnits(): void
    {
        $this->productSoldBy(new QuantityConstraints(step: 6.0, packagingQuantity: 12.0, packagingCode: PackagingCode::CARTON));
        $cart = $this->openASessionWithACart();
        $sheet = $this->openTheSheet();

        self::assertCount(0, $sheet->filter('input[data-molecules--button--quantity-target="output"]'), 'six is sold: half a carton');

        $this->liveAction($sheet, 'save', ['quantity' => '18']);

        self::assertSame(18.0, (float) CartItemQuery::create()->filterByCartId($cart->getId())->findOne()?->getQuantity());
    }

    public function testTheCartTellsTheCartonsALineOfUnitsHolds(): void
    {
        $this->productSoldBy(new QuantityConstraints(step: 6.0, packagingQuantity: 12.0, packagingCode: PackagingCode::CARTON));
        $this->openASessionWithACart();
        $this->liveAction($this->openTheSheet(), 'save', ['quantity' => '24']);

        $this->assertPageRenders('/checkout/cart');
        $line = $this->client->getCrawler()->filter('.CartItem')->reduce(static fn (Crawler $item): bool => str_contains($item->text(), 'A wholesale product'));

        self::assertCount(1, $line);
        self::assertSame('24', $line->filter('.CartItem-quantity input[data-model]')->attr('value'));
        self::assertSame('2 × carton', trim($line->filter('.CartItem-packaging')->text()));
    }

    public function testAWholesaleCustomerIsOfferedItsOwnMinimumAndAnyoneElseTheCatalogOne(): void
    {
        $product = $this->productSoldBy(new QuantityConstraints());
        $wholesale = $this->fixtures()->customer($this->fixtures()->customerTitle());
        $this->assign($this->saleElementOf($product), new QuantityConstraints(minQuantity: 100.0), $wholesale);

        self::assertSame('1', $this->openTheSheet()->filter('input[name$="[quantity]"]')->attr('min'));

        $this->injector?->setCustomer($wholesale);

        self::assertSame('100', $this->openTheSheet()->filter('input[name$="[quantity]"]')->attr('min'));
    }

    private function productSoldBy(QuantityConstraints $constraints, int $stock = 1000): Product
    {
        $fixtures = $this->fixtures();
        $product = $fixtures->product($fixtures->category(), $fixtures->taxRule(), $fixtures->currency(), ['title' => 'A wholesale product', 'baseQuantity' => $stock]);
        $product->setRewrittenUrl('en_US', self::URL);
        $constraints->applyToProduct($product);
        $product->save($this->getPropelConnection());

        $saleElement = $this->saleElementOf($product);
        (new QuantityConstraints())->applyToProductSaleElements($saleElement);
        $saleElement->save($this->getPropelConnection());

        return $product;
    }

    private function saleElementOf(Product $product): ProductSaleElements
    {
        $saleElement = $product->getProductSaleElementss()->getFirst();
        \assert($saleElement instanceof ProductSaleElements);

        return $saleElement;
    }

    private function assign(ProductSaleElements $saleElement, QuantityConstraints $constraints, Customer $customer): void
    {
        $rule = (new QuantityRuleModel())->setCode('flexy-wholesale-'.$saleElement->getId())->setPriority(100)->setActive(1);
        $rule->save($this->getPropelConnection());
        $item = (new QuantityRuleItem())->setProductSaleElementsId($saleElement->getId())->setQuantityRuleId($rule->getId());
        $constraints->applyToQuantityRuleItem($item);
        $item->save($this->getPropelConnection());
        (new QuantityRuleAssignment())->setQuantityRuleId($rule->getId())->setCustomerId($customer->getId())->save($this->getPropelConnection());
    }

    private function openTheSheet(): Crawler
    {
        $this->assertPageRenders('/'.self::URL);

        return $this->client->getCrawler();
    }

    /**
     * @param array<string, string> $updatedFormValues
     * @param array<string, mixed>  $args
     */
    private function liveAction(Crawler $page, string $action, array $updatedFormValues, array $args = []): Crawler
    {
        $component = $page->filter('form.PseSelector-form')->ancestors()->filter('[data-live-url-value]')->first();

        if (0 === $component->count()) {
            $component = $page->filter('[data-live-url-value]')->reduce(static fn (Crawler $node): bool => $node->filter('form.PseSelector-form')->count() > 0)->first();
        }

        self::assertCount(1, $component, 'The selector must live inside a live component.');

        $props = json_decode((string) $component->attr('data-live-props-value'), true, 512, \JSON_THROW_ON_ERROR);
        $formName = $this->formHolding($props);
        $updated = [];

        foreach ($updatedFormValues as $field => $value) {
            $updated[$formName.'.'.$field] = $value;
        }

        $this->client->request(
            'POST',
            \sprintf('%s/%s', $component->attr('data-live-url-value'), $action),
            ['data' => json_encode([
                'props' => $props,
                'updated' => [] === $updated ? new \stdClass() : $updated,
                'args' => [] === $args ? new \stdClass() : $args,
            ], \JSON_THROW_ON_ERROR)],
            [],
            [
                'HTTP_ACCEPT' => 'application/vnd.live-component+html',
                'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest',
            ],
        );

        return $this->client->getCrawler();
    }

    /**
     * @param array<string, mixed> $props
     */
    private function formHolding(array $props): string
    {
        foreach ($props as $name => $value) {
            if (\is_array($value) && \array_key_exists('quantity', $value) && \array_key_exists('product_sale_elements_id', $value)) {
                return $name;
            }
        }

        self::fail('The selector carries no form values.');
    }

    private function openASessionWithACart(): Cart
    {
        $highestCartIdBefore = (int) CartQuery::create()->orderById(Criteria::DESC)->findOne()?->getId();

        $this->client->request('GET', '/checkout/cart');

        $cart = CartQuery::create()->filterById($highestCartIdBefore, Criteria::GREATER_THAN)->orderById(Criteria::DESC)->findOne();

        if (!$cart instanceof Cart) {
            self::fail('The cart page did not open a cart for this session.');
        }

        return $cart;
    }

    private function skipUnlessTheThemeCarries(string $file, string $marker): void
    {
        $themeRoot = $this->getService(TemplateHelperInterface::class)->getActiveFrontTemplate()->getAbsolutePath();
        $path = $themeRoot.\DIRECTORY_SEPARATOR.str_replace('/', \DIRECTORY_SEPARATOR, $file);

        if (!file_exists($path) || !str_contains((string) file_get_contents($path), $marker)) {
            self::markTestSkipped(\sprintf('The installed front-office theme has no "%s" in %s.', $marker, $file));
        }
    }

    private function fixtures(): FixtureFactory
    {
        return new FixtureFactory($this->getPropelConnection());
    }
}
