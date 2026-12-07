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

namespace Thelia\Tests\Integration\Domain\Catalog\Quantity;

use Propel\Runtime\Propel;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\HttpFoundation\RequestStack;
use Thelia\Core\Event\Cart\CartEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Core\Form\TheliaFormFactory;
use Thelia\Core\HttpFoundation\Session\Session;
use Thelia\Domain\Cart\CartFacade;
use Thelia\Domain\Cart\DTO\CartItemAddDTO;
use Thelia\Domain\Cart\DTO\CartItemUpdateQuantityDTO;
use Thelia\Domain\Cart\Exception\CartQuantityRefusedException;
use Thelia\Domain\Catalog\Quantity\QuantityConstraints;
use Thelia\Domain\Catalog\Quantity\QuantityRule;
use Thelia\Domain\Catalog\Quantity\QuantityRuleMode;
use Thelia\Domain\Catalog\Quantity\QuantityRuleResolver;
use Thelia\Domain\Checkout\Exception\CartQuantitiesAdjustedException;
use Thelia\Domain\Checkout\Service\Step\CartStepProvider;
use Thelia\Domain\Customer\Service\CustomerGroupResolver;
use Thelia\Domain\Pricing\CatalogActivityProbe;
use Thelia\Form\CartAdd;
use Thelia\Model\Cart;
use Thelia\Model\CartItemQuery;
use Thelia\Model\Company;
use Thelia\Model\CompanyCustomer;
use Thelia\Model\CompanyRole;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Customer;
use Thelia\Model\CustomerGroup;
use Thelia\Model\Map\CartItemTableMap;
use Thelia\Model\Map\ProductSaleElementsTableMap;
use Thelia\Model\Map\ProductTableMap;
use Thelia\Model\Product;
use Thelia\Model\ProductSaleElements;
use Thelia\Model\ProductSaleElementsQuery;
use Thelia\Model\QuantityRule as QuantityRuleModel;
use Thelia\Model\QuantityRuleAssignment;
use Thelia\Model\QuantityRuleItem;
use Thelia\Test\ActionIntegrationTestCase;

final class QuantityRulesPerCustomerTest extends ActionIntegrationTestCase
{
    private Product $product;

    private ProductSaleElements $saleElements;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();

        $currency = $this->factory->currency();
        $this->product = $this->factory->product($this->factory->category(), $this->factory->taxRule(), $currency, ['baseQuantity' => 1000]);
        $this->saleElements = $this->product->getDefaultSaleElements();
        (new QuantityConstraints())->applyToProductSaleElements($this->saleElements);
        $this->saleElements->save($this->getPropelConnection());
        $this->customer = $this->factory->customer($this->factory->customerTitle());
        $this->forget();
    }

    protected function tearDown(): void
    {
        ConfigQuery::write(QuantityRuleMode::CONFIG_KEY, QuantityRuleMode::Refuse->value);
        ConfigQuery::resetCache();

        parent::tearDown();
    }

    public function testWithoutAnyConstraintTheRuleIsTheOneOfBefore(): void
    {
        $rule = $this->resolver()->ruleFor($this->saleElements, $this->customer);

        self::assertSame(1.0, $rule->minQuantity);
        self::assertSame(1.0, $rule->step);
        self::assertNull($rule->maxQuantity);
        self::assertNull($rule->packagingQuantity);
    }

    public function testACombinationThatLeavesItsConstraintsEmptyTakesTheOnesOfItsProduct(): void
    {
        $this->productConstraints(new QuantityConstraints(minQuantity: 12.0, step: 6.0, maxQuantity: 600.0, packagingQuantity: 12.0));

        $rule = $this->resolver()->ruleFor($this->saleElements, $this->customer);

        self::assertSame(12.0, $rule->minQuantity);
        self::assertSame(6.0, $rule->step);
        self::assertSame(600.0, $rule->maxQuantity);
        self::assertSame(12.0, $rule->packagingQuantity);
    }

    public function testTheConstraintsOfTheCombinationWinOverTheOnesOfItsProduct(): void
    {
        $this->productConstraints(new QuantityConstraints(minQuantity: 12.0, step: 6.0));
        (new QuantityConstraints(minQuantity: 24.0))->applyToProductSaleElements($this->saleElements);
        $this->saleElements->save($this->getPropelConnection());

        $rule = $this->resolver()->ruleFor($this->saleElements, $this->customer);

        self::assertSame(24.0, $rule->minQuantity);
        self::assertSame(6.0, $rule->step);
    }

    public function testARuleAssignedToACustomerReplacesTheCatalogForThemOnly(): void
    {
        $this->productConstraints(new QuantityConstraints(minQuantity: 1.0));
        $this->assign($this->rule('wholesale', 100, [$this->saleElementsItem(new QuantityConstraints(minQuantity: 100.0))]), customer: $this->customer);

        self::assertSame(100.0, $this->resolver()->ruleFor($this->saleElements, $this->customer)->minQuantity);
        self::assertSame(1.0, $this->resolver()->ruleFor($this->saleElements, $this->factory->customer($this->factory->customerTitle()))->minQuantity);
        self::assertSame(1.0, $this->resolver()->ruleFor($this->saleElements, null)->minQuantity);
    }

    public function testARuleOfAnInactiveSetAppliesToNobody(): void
    {
        $rule = $this->rule('off', 100, [$this->saleElementsItem(new QuantityConstraints(minQuantity: 100.0))]);
        $rule->setActive(0)->save($this->getPropelConnection());
        $this->assign($rule, customer: $this->customer);

        self::assertSame(1.0, $this->resolver()->ruleFor($this->saleElements, $this->customer)->minQuantity);
    }

    public function testARuleAssignedToTheGroupOfTheCustomerApplies(): void
    {
        $group = $this->factory->customerGroup();
        $this->customer->setCustomerGroupId($group->getId())->save($this->getPropelConnection());
        $this->assign($this->rule('group', 100, [$this->saleElementsItem(new QuantityConstraints(minQuantity: 50.0))]), group: $group);

        self::assertSame(50.0, $this->resolver()->ruleFor($this->saleElements, $this->customer)->minQuantity);
    }

    public function testARuleAssignedToTheCompanyOfTheCustomerApplies(): void
    {
        $this->assign($this->rule('company', 100, [$this->saleElementsItem(new QuantityConstraints(minQuantity: 40.0))]), company: $this->companyOf($this->customer));

        self::assertSame(40.0, $this->resolver()->ruleFor($this->saleElements, $this->customer)->minQuantity);
        self::assertSame(1.0, $this->resolver()->ruleFor($this->saleElements, $this->factory->customer($this->factory->customerTitle()))->minQuantity);
    }

    public function testTheLowestPriorityWinsThenTheCustomerThenTheCompanyThenTheGroup(): void
    {
        $group = $this->factory->customerGroup();
        $this->customer->setCustomerGroupId($group->getId())->save($this->getPropelConnection());
        $company = $this->companyOf($this->customer);

        $this->assign($this->rule('group-first', 10, [$this->saleElementsItem(new QuantityConstraints(minQuantity: 10.0))]), group: $group);
        $this->assign($this->rule('customer-later', 20, [$this->saleElementsItem(new QuantityConstraints(minQuantity: 20.0))]), customer: $this->customer);
        self::assertSame(10.0, $this->resolver()->ruleFor($this->saleElements, $this->customer)->minQuantity, 'The priority decides first.');

        $this->forget();
        $this->assign($this->rule('company-tie', 10, [$this->saleElementsItem(new QuantityConstraints(minQuantity: 30.0))]), company: $company);
        self::assertSame(30.0, $this->resolver()->ruleFor($this->saleElements, $this->customer)->minQuantity, 'At a tie, the company wins over the group.');

        $this->forget();
        $this->assign($this->rule('customer-tie', 10, [$this->saleElementsItem(new QuantityConstraints(minQuantity: 40.0))]), customer: $this->customer);
        self::assertSame(40.0, $this->resolver()->ruleFor($this->saleElements, $this->customer)->minQuantity, 'At a tie, the customer wins over the company.');
    }

    public function testALineOnTheCombinationWinsOverALineOnItsProductInTheSameRule(): void
    {
        $rule = $this->rule('both', 100, [
            $this->productItem(new QuantityConstraints(minQuantity: 10.0, step: 5.0)),
            $this->saleElementsItem(new QuantityConstraints(minQuantity: 20.0)),
        ]);
        $this->assign($rule, customer: $this->customer);

        $resolved = $this->resolver()->ruleFor($this->saleElements, $this->customer);

        self::assertSame(20.0, $resolved->minQuantity);
        self::assertSame(1.0, $resolved->step, 'The line on the combination is the line of the rule; what it leaves empty comes from the catalog.');
    }

    public function testALineOnTheProductCoversEveryCombinationOfIt(): void
    {
        $other = $this->factory->productSaleElement($this->product);
        (new QuantityConstraints())->applyToProductSaleElements($other);
        $other->save($this->getPropelConnection());
        $this->assign($this->rule('product', 100, [$this->productItem(new QuantityConstraints(step: 12.0))]), customer: $this->customer);

        $rules = $this->resolver()->rulesFor([$this->saleElements, $other], $this->customer);

        self::assertSame(12.0, $rules[(int) $this->saleElements->getId()]->step);
        self::assertSame(12.0, $rules[(int) $other->getId()]->step);
    }

    public function testARuleThatDoesNotFitTheCombinationLeavesTheCatalogRule(): void
    {
        $this->assign($this->rule('broken', 100, [$this->saleElementsItem(new QuantityConstraints(minQuantity: 0.5))]), customer: $this->customer);

        self::assertSame(1.0, $this->resolver()->ruleFor($this->saleElements, $this->customer)->minQuantity, 'Half a piece cannot be sold: the catalog rule applies.');
    }

    public function testTheValueInheritedFromTheProductIsKeptEmptyAndAnyOtherOneIsWrittenOneIncluded(): void
    {
        $this->productConstraints(new QuantityConstraints(minQuantity: 12.0, step: 6.0));

        (new QuantityRule(minQuantity: 12, step: 6))->applyTo($this->saleElements);

        self::assertNull($this->saleElements->getMinQuantity(), 'The minimum of the product, sent back as read, keeps following the product.');
        self::assertNull($this->saleElements->getQuantityStep());

        (new QuantityRule(minQuantity: 1, step: 6))->applyTo($this->saleElements);

        self::assertSame('1.000000', $this->saleElements->getMinQuantity(), 'A minimum of 1 on a product sold from 12 is the choice of the combination.');
        self::assertNull($this->saleElements->getQuantityStep());
    }

    public function testADefaultOfTheProductThatDoesNotFitTheCombinationIsSetAsideAloneAndTheOthersStillApply(): void
    {
        $this->productConstraints(new QuantityConstraints(minQuantity: 0.5, maxQuantity: 40.0));

        $rule = QuantityRule::ofCatalog($this->saleElements);
        self::assertSame(1.0, $rule->minQuantity, 'Half a piece cannot be sold: the product default is set aside, not the sale.');
        self::assertSame(40.0, $rule->maxQuantity, 'The maximum of the product fits the combination and still applies.');
        self::assertSame(40.0, $this->resolver()->ruleFor($this->saleElements, $this->customer)->maxQuantity);
    }

    public function testAMaximumOfTheProductBelowTheMinimumOfTheCombinationIsSetAside(): void
    {
        $this->saleElements->setMinQuantity('50.000000')->save($this->getPropelConnection());
        $this->productConstraints(new QuantityConstraints(step: 5.0, maxQuantity: 40.0));

        $rule = QuantityRule::ofCatalog($this->saleElements);
        self::assertSame(50.0, $rule->minQuantity);
        self::assertSame(5.0, $rule->step, 'The step of the product fits and still applies.');
        self::assertNull($rule->maxQuantity);
    }

    public function testTheCartRefusesBelowTheMinimumOfTheCustomerRule(): void
    {
        $this->assign($this->rule('wholesale', 100, [$this->saleElementsItem(new QuantityConstraints(minQuantity: 100.0))]), customer: $this->customer);
        $cart = $this->factory->cart($this->customer);

        try {
            $this->add($cart, 12);
            self::fail('Twelve is below the minimum of the customer.');
        } catch (CartQuantityRefusedException $refusal) {
            self::assertSame('The smallest quantity you can order is 100.', $refusal->getMessage());
        }

        $this->add($cart, 100);
        self::assertSame([100.0], $this->quantities($cart));
    }

    public function testTheCartFormJudgesWithTheCustomerOfTheCartLikeTheCart(): void
    {
        $this->assign($this->rule('wholesale', 100, [$this->saleElementsItem(new QuantityConstraints(minQuantity: 100.0))]), customer: $this->customer);
        $cart = $this->factory->cart($this->customer);
        $session = $this->getService(RequestStack::class)->getMainRequest()?->getSession();
        self::assertInstanceOf(Session::class, $session);
        self::assertNull($session->getCustomerUser());
        $session->set(Session::SESSION_CART_ID_NAME, $cart->getId());

        $form = $this->getService(TheliaFormFactory::class)
            ->createForm(CartAdd::class, FormType::class, [], ['csrf_protection' => false])
            ->getForm();
        $form->submit([
            'product' => (string) $this->product->getId(),
            'product_sale_elements_id' => (string) $this->saleElements->getId(),
            'quantity' => '12',
            'append' => '1',
            'newness' => '0',
        ]);

        self::assertSame(['The smallest quantity you can order is 100.'], array_values(array_map(
            static fn ($error): string => $error->getMessage(),
            iterator_to_array($form->get('quantity')->getErrors()),
        )));
    }

    public function testTheCartRefusesAboveTheMaximumOnAdditionAndOnUpdate(): void
    {
        $this->productConstraints(new QuantityConstraints(maxQuantity: 100.0));
        $cart = $this->factory->cart($this->customer);

        $this->expectRefusal(fn () => $this->add($cart, 120), 'The largest quantity you can order is 100.');

        $this->add($cart, 60);
        $this->expectRefusal(fn () => $this->add($cart, 60), 'The largest quantity you can order is 100.');

        $line = CartItemQuery::create()->filterByCartId($cart->getId())->findOne($this->getPropelConnection());
        $this->expectRefusal(
            fn () => $this->getService(CartFacade::class)->updateItemQuantity(new CartItemUpdateQuantityDTO($cart, (int) $line->getId(), 120)),
            'The largest quantity you can order is 100.',
        );

        self::assertSame([60.0], $this->quantities($cart));
    }

    public function testTheRoundUpModeRaisesTheQuantityAndTellsIt(): void
    {
        $this->productConstraints(new QuantityConstraints(minQuantity: 12.0, step: 6.0));
        ConfigQuery::write(QuantityRuleMode::CONFIG_KEY, QuantityRuleMode::RoundUp->value);
        $cart = $this->factory->cart($this->customer);
        $decisions = [];
        $listener = static function (CartEvent $event) use (&$decisions): void {
            $decisions[] = $event->getQuantityDecision();
        };
        $this->dispatcher->addListener(TheliaEvents::CART_ADDITEM, $listener, -1000);

        try {
            $this->add($cart, 15);
        } finally {
            $this->dispatcher->removeListener(TheliaEvents::CART_ADDITEM, $listener);
        }

        self::assertSame([18.0], $this->quantities($cart));
        self::assertTrue($decisions[0]?->roundedUp);
        self::assertSame('The quantity was raised to 18.', $decisions[0]?->message());

        $line = CartItemQuery::create()->filterByCartId($cart->getId())->findOne($this->getPropelConnection());
        $this->getService(CartFacade::class)->updateItemQuantity(new CartItemUpdateQuantityDTO($cart, (int) $line->getId(), 20));
        self::assertSame([24.0], $this->quantities($cart));
    }

    public function testTheCheckoutRefusesACartBuiltBeforeTheRuleOfTheCustomerHardened(): void
    {
        $cart = $this->factory->cart($this->customer);
        $this->add($cart, 12);
        $this->assign($this->rule('hardened', 100, [$this->saleElementsItem(new QuantityConstraints(maxQuantity: 6.0))]), customer: $this->customer);

        try {
            $this->getService(CartStepProvider::class)->check($cart);
            self::fail('The cart holds more than the customer may order.');
        } catch (CartQuantitiesAdjustedException $refusal) {
            self::assertSame(6.0, $refusal->violationDetails()['lines'][0]['quantity']);
        }

        self::assertSame([6.0], $this->quantities($cart));
    }

    public function testTheCheckoutTakesOutALineBelowAMinimumTheCustomerGotAfterBuildingTheCart(): void
    {
        $cart = $this->factory->cart($this->customer);
        $this->add($cart, 6);
        $this->assign($this->rule('raised-minimum', 100, [$this->saleElementsItem(new QuantityConstraints(minQuantity: 12.0))]), customer: $this->customer);

        try {
            $this->getService(CartStepProvider::class)->check($cart);
            self::fail('The cart holds less than the customer may order.');
        } catch (CartQuantitiesAdjustedException $refusal) {
            $line = $refusal->violationDetails()['lines'][0];
            self::assertSame(6.0, $line['requested']);
            self::assertNull($line['quantity']);
            self::assertSame('This line was removed: the smallest quantity you can order is 12.', $line['message']);
        }

        self::assertSame([], $this->quantities($cart));
    }

    public function testWithoutAnActiveRuleTheResolverAsksNothingOfTheRuleTables(): void
    {
        $resolver = $this->resolver();
        $this->getService(CatalogActivityProbe::class)->read();
        $saleElements = $this->unloadedSaleElements();
        $connection = Propel::getConnection('TheliaMain');
        $connection->useDebug(true);

        try {
            $before = $connection->getQueryCount();
            $resolver->ruleFor($saleElements, $this->customer);
            $resolver->ruleFor($saleElements, null);
            $queries = $connection->getQueryCount() - $before;
        } finally {
            $connection->useDebug(false);
        }

        self::assertSame(1, $queries, 'The product, for the defaults the combination inherits, and nothing of the rule tables.');
    }

    public function testWithRulesTheResolverReadsOncePerCustomerAndCombination(): void
    {
        $this->assign($this->rule('wholesale', 100, [$this->saleElementsItem(new QuantityConstraints(minQuantity: 100.0))]), customer: $this->customer);
        $resolver = $this->resolver();
        $this->getService(CatalogActivityProbe::class)->read();
        $this->getService(CustomerGroupResolver::class)->groupIdOf($this->customer);
        $saleElements = $this->unloadedSaleElements();
        $connection = Propel::getConnection('TheliaMain');
        $connection->useDebug(true);

        try {
            $before = $connection->getQueryCount();
            $resolver->ruleFor($saleElements, $this->customer);
            $first = $connection->getQueryCount() - $before;
            $before = $connection->getQueryCount();
            $resolver->ruleFor($saleElements, $this->customer);
            $again = $connection->getQueryCount() - $before;
        } finally {
            $connection->useDebug(false);
        }

        self::assertSame(3, $first, 'The rules of the customer, the lines of the combination, then its product for the defaults it inherits.');
        self::assertSame(0, $again);
    }

    private function expectRefusal(\Closure $write, string $message): void
    {
        try {
            $write();
            self::fail('The write is refused.');
        } catch (CartQuantityRefusedException $refusal) {
            self::assertSame($message, $refusal->getMessage());
        }
    }

    /**
     * The combination as a request reads it: without its product in memory, so that the
     * read of the product the inheritance costs is counted.
     */
    private function unloadedSaleElements(): ProductSaleElements
    {
        ProductTableMap::clearInstancePool();
        ProductSaleElementsTableMap::clearInstancePool();

        return ProductSaleElementsQuery::create()->findPk($this->saleElements->getId(), $this->getPropelConnection());
    }

    private function resolver(): QuantityRuleResolver
    {
        return $this->getService(QuantityRuleResolver::class);
    }

    private function forget(): void
    {
        $this->getService(QuantityRuleResolver::class)->reset();
        $this->getService(CatalogActivityProbe::class)->reset();
        $this->getService(CustomerGroupResolver::class)->reset();
    }

    private function productConstraints(QuantityConstraints $constraints): void
    {
        $constraints->applyToProduct($this->product);
        $this->product->save($this->getPropelConnection());
        $this->forget();
    }

    /**
     * @param list<QuantityRuleItem> $items
     */
    private function rule(string $code, int $priority, array $items): QuantityRuleModel
    {
        $rule = (new QuantityRuleModel())->setCode($code)->setPriority($priority)->setActive(1);
        $rule->save($this->getPropelConnection());

        foreach ($items as $item) {
            $item->setQuantityRuleId($rule->getId())->save($this->getPropelConnection());
        }

        $this->forget();

        return $rule;
    }

    private function saleElementsItem(QuantityConstraints $constraints): QuantityRuleItem
    {
        $item = (new QuantityRuleItem())->setProductSaleElementsId($this->saleElements->getId());
        $constraints->applyToQuantityRuleItem($item);

        return $item;
    }

    private function productItem(QuantityConstraints $constraints): QuantityRuleItem
    {
        $item = (new QuantityRuleItem())->setProductId($this->product->getId());
        $constraints->applyToQuantityRuleItem($item);

        return $item;
    }

    private function assign(QuantityRuleModel $rule, ?Customer $customer = null, ?CustomerGroup $group = null, ?Company $company = null): void
    {
        (new QuantityRuleAssignment())
            ->setQuantityRuleId($rule->getId())
            ->setCustomerId($customer?->getId())
            ->setCustomerGroupId($group?->getId())
            ->setCompanyId($company?->getId())
            ->save($this->getPropelConnection());
        $this->forget();
    }

    private function companyOf(Customer $customer): Company
    {
        $company = (new Company())->setName('Acme '.$customer->getId());
        $company->save($this->getPropelConnection());
        $role = (new CompanyRole())->setCode('buyer-'.$customer->getId())->setCompanyId($company->getId())->setPermissions('[]');
        $role->setLocale('en_US')->setTitle('Buyer');
        $role->save($this->getPropelConnection());
        (new CompanyCustomer())
            ->setCompanyId($company->getId())
            ->setCustomerId($customer->getId())
            ->setCompanyRoleId($role->getId())
            ->save($this->getPropelConnection());
        $this->forget();

        return $company;
    }

    private function add(Cart $cart, float $quantity): void
    {
        $this->getService(CartFacade::class)->addItem(new CartItemAddDTO(
            cart: $cart,
            productId: $this->product->getId(),
            productSaleElementId: $this->saleElements->getId(),
            quantity: $quantity,
        ));
    }

    /**
     * @return list<float>
     */
    private function quantities(Cart $cart): array
    {
        CartItemTableMap::clearInstancePool();
        $quantities = [];

        foreach (CartItemQuery::create()->filterByCartId($cart->getId())->orderById()->find($this->getPropelConnection()) as $line) {
            $quantities[] = round((float) $line->getQuantity(), 6);
        }

        return $quantities;
    }
}
