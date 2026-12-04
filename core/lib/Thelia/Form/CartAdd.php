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

namespace Thelia\Form;

use Propel\Runtime\ActiveQuery\Criteria;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\NumberType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Validator\Constraints\Callback;
use Symfony\Component\Validator\Constraints\GreaterThanOrEqual;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Context\ExecutionContextInterface;
use Thelia\Core\HttpFoundation\Session\Session;
use Thelia\Core\Translation\Translator;
use Thelia\Domain\Catalog\Bundle\BundleDisplayedStock;
use Thelia\Domain\Catalog\Quantity\InvalidQuantityRuleException;
use Thelia\Domain\Catalog\Quantity\NotPositiveQuantityException;
use Thelia\Domain\Catalog\Quantity\QuantityJudge;
use Thelia\Domain\Catalog\Quantity\QuantityPolicy;
use Thelia\Domain\Catalog\Quantity\QuantityRefusedException;
use Thelia\Domain\Catalog\Quantity\QuantityRule;
use Thelia\Domain\Catalog\Quantity\UnreadableQuantityException;
use Thelia\Domain\Catalog\Stock\SellableStock;
use Thelia\Domain\Catalog\Stock\VisitorSellableStock;
use Thelia\Domain\SaleUnit\Stock\SaleUnitAvailableStock;
use Thelia\Form\Exception\ProductNotFoundException;
use Thelia\Form\Exception\StockNotFoundException;
use Thelia\Model\Cart;
use Thelia\Model\CartItemQuery;
use Thelia\Model\CartQuery;
use Thelia\Model\ConfigQuery;
use Thelia\Model\ProductQuery;
use Thelia\Model\ProductSaleElements;
use Thelia\Model\ProductSaleElementsQuery;

/**
 * Class CartAdd.
 *
 * @author Manuel Raynaud <manu@raynaud.io>
 */
class CartAdd extends BaseForm
{
    public function __construct(
        protected readonly ?SaleUnitAvailableStock $saleUnitAvailableStock = null,
        protected readonly ?BundleDisplayedStock $bundleDisplayedStock = null,
        protected readonly ?VisitorSellableStock $visitorSellableStock = null,
        protected readonly ?QuantityPolicy $quantityPolicy = null,
        protected readonly ?QuantityJudge $quantityJudge = null,
    ) {
    }

    /**
     * in this function you add all the fields you need for your Form.
     * Form this you have to call add method on $this->formBuilder attribute :.
     *
     * $this->formBuilder->add("name", TextType::class)
     *   ->add("email", EmailType::class, array(
     *           "attr" => array(
     *               "class" => "field"
     *           ),
     *           "label" => "email",
     *           "constraints" => array(
     *               new \Symfony\Component\Validator\Constraints\NotBlank()
     *           )
     *       )
     *   )
     *   ->add('age', IntegerType::class);
     */
    protected function buildForm(): void
    {
        $this->formBuilder
            ->add('product', TextType::class, [
                'constraints' => [
                    new NotBlank(),
                    new Callback($this->checkProduct(...)),
                ],
                'label' => 'product',
                'label_attr' => [
                    'for' => 'cart_product',
                ],
            ])
            ->add('product_sale_elements_id', TextType::class, [
                'constraints' => [
                    new NotBlank(),
                    new Callback($this->checkStockAvailability(...)),
                ],
                'required' => true,
            ])
            ->add('quantity', NumberType::class, [
                'constraints' => [
                    new NotBlank(),
                    new Callback($this->checkStock(...)),
                    new GreaterThanOrEqual(value: 0),
                    new Callback($this->checkQuantityRules(...)),
                ],
                'label' => Translator::getInstance()->trans('Quantity'),
                'label_attr' => [
                    'for' => 'quantity',
                ],
            ])
            ->add('append', IntegerType::class)
            ->add('newness', IntegerType::class);
    }

    public function checkProduct($value, ExecutionContextInterface $context): void
    {
        $product = ProductQuery::create()->findPk($value);

        if (null === $product || 0 === $product->getVisible()) {
            throw new ProductNotFoundException(\sprintf(Translator::getInstance()->trans('this product id does not exists : %d'), $value));
        }
    }

    public function checkStockAvailability($value, ExecutionContextInterface $context): void
    {
        if ($value) {
            $data = $context->getRoot()->getData();

            $productSaleElements = ProductSaleElementsQuery::create()
                ->filterById($value)
                ->filterByProductId($data['product'])
                ->count();

            if (0 === $productSaleElements) {
                throw new StockNotFoundException(\sprintf(Translator::getInstance()->trans('This product_sale_elements_id does not exists for this product : %d'), $value));
            }
        }
    }

    public function checkStock($value, ExecutionContextInterface $context): void
    {
        $data = $context->getRoot()->getData();

        if (null === $data['product_sale_elements_id']) {
            $context->buildViolation(Translator::getInstance()->trans('Invalid product_sale_elements'));
        } else {
            $productSaleElements = ProductSaleElementsQuery::create()
                ->filterById($data['product_sale_elements_id'])
                ->filterByProductId($data['product'])
                ->findOne();

            $product = $productSaleElements->getProduct();

            // A bundle is supplied by its components, never by the stock of the sale element
            // that stands for it: the form has no composition to offer, so it is judged on the
            // default one (the guard of the cart addition judges the one the line will hold).
            $bundleStock = $this->bundleDisplayedStock?->forProducts([(int) $product->getId()])[(int) $product->getId()] ?? null;

            if (null !== $bundleStock) {
                if (ConfigQuery::checkAvailableStock() && $bundleStock < $value) {
                    $context->addViolation(Translator::getInstance()->trans('quantity value is not valid'));
                }

                return;
            }

            // What the sale element may sell is what the cart and the checkout judge on: the stock of
            // the sale unit the visitor buys from when it keeps one, and what the sale mode of the
            // sale element allows below zero, less what the other carts hold (the cart of the visitor
            // excluded, every cart without one). Null: it sells without limit.
            $availableQuantity = null !== $this->visitorSellableStock
                ? $this->visitorSellableStock->forPse($productSaleElements)
                : SellableStock::ceilingOfPse(
                    $productSaleElements,
                    $this->saleUnitAvailableStock?->availableQuantity($productSaleElements),
                );

            if (null !== $availableQuantity && $availableQuantity < $value && 0 === $product->getVirtual() && ConfigQuery::checkAvailableStock()) {
                $context->addViolation(Translator::getInstance()->trans('quantity value is not valid'));
            }
        }
    }

    /**
     * The quantity is judged by the rules of its combination, the way the cart judges it,
     * and refused with the valid quantities. Zero is the cart's to refuse.
     */
    public function checkQuantityRules($value, ExecutionContextInterface $context): void
    {
        $data = $context->getRoot()->getData();

        if (!is_numeric($value) || $value <= 0 || null === ($data['product_sale_elements_id'] ?? null)) {
            return;
        }

        $productSaleElements = ProductSaleElementsQuery::create()
            ->filterById($data['product_sale_elements_id'])
            ->filterByProductId($data['product'])
            ->findOne();

        if (null === $productSaleElements) {
            return;
        }

        if (1 === (int) $productSaleElements->getProduct()?->getIsBundle()) {
            return;
        }

        try {
            $session = $this->getRequest()->hasSession() ? $this->getRequest()->getSession() : null;
            $cart = $this->cartOf($session);
            $customer = null === $cart ? ($session instanceof Session ? $session->getCustomerUser() : null) : (null === $cart->getCustomerId() ? null : $cart->getCustomer());
            $lineQuantity = (float) $value + (null !== $cart && 0 !== (int) ($data['append'] ?? 0) ? $this->quantityOnTheLine($cart, $productSaleElements) : 0.0);
            null === $this->quantityJudge
                ? ($this->quantityPolicy ?? new QuantityPolicy())->decide($lineQuantity, QuantityRule::ofCatalog($productSaleElements), QuantityJudge::mode())
                : $this->quantityJudge->decide($lineQuantity, $productSaleElements, $customer);
        } catch (QuantityRefusedException|NotPositiveQuantityException|UnreadableQuantityException|InvalidQuantityRuleException $refusal) {
            $context->addViolation($refusal->getMessage());
        }
    }

    private function cartOf(mixed $session): ?Cart
    {
        $cartId = $session instanceof Session ? (int) $session->get(Session::SESSION_CART_ID_NAME) : 0;

        return 0 === $cartId ? null : CartQuery::create()->findPk($cartId);
    }

    private function quantityOnTheLine(Cart $cart, ProductSaleElements $productSaleElements): float
    {
        $line = CartItemQuery::create()
            ->filterByCartId($cart->getId())
            ->filterByProductId($productSaleElements->getProductId())
            ->filterByProductSaleElementsId($productSaleElements->getId())
            ->filterByIsOffered(0)
            ->filterByBundleComposition(null, Criteria::ISNULL)
            ->findOne();

        return null === $line ? 0.0 : (float) $line->getQuantity();
    }

    /**
     * @return string the name of you form. This name must be unique
     */
    public static function getName(): string
    {
        return 'thelia_cart_add';
    }
}
