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

namespace Thelia\Core\Template\Loop;

use Propel\Runtime\Exception\PropelException;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Thelia\Core\Template\Element\ArraySearchLoopInterface;
use Thelia\Core\Template\Element\BaseLoop;
use Thelia\Core\Template\Element\LoopResult;
use Thelia\Core\Template\Element\LoopResultRow;
use Thelia\Core\Template\Loop\Argument\Argument;
use Thelia\Core\Template\Loop\Argument\ArgumentCollection;
use Thelia\Domain\Cart\Bundle\CartLineAvailability;
use Thelia\Domain\Catalog\Stock\NoReservedQuantity;
use Thelia\Domain\Catalog\Stock\SellableStock;
use Thelia\Domain\Pricing\MoneyRounding;
use Thelia\Domain\SaleUnit\Stock\SaleUnitAvailableStock;
use Thelia\Model\Cart as CartModel;
use Thelia\Model\CartItem as CartItemModel;
use Thelia\Model\ConfigQuery;
use Thelia\Type\EnumListType;
use Thelia\Type\TypeCollection;

/**
 * Cart Loop.
 *
 * Class Cart
 *
 * @method string[] getOrder()
 */
class Cart extends BaseLoop implements ArraySearchLoopInterface
{
    public function __construct(
        protected readonly ?SaleUnitAvailableStock $saleUnitAvailableStock = null,
        protected readonly ?CartLineAvailability $cartLineAvailability = null,
        protected readonly ?SellableStock $sellableStock = null,
    ) {
    }

    private ?CartModel $sessionCart = null;

    protected function getArgDefinitions(): ArgumentCollection
    {
        return new ArgumentCollection(
            new Argument(
                'order',
                new TypeCollection(
                    new EnumListType(['normal', 'reverse']),
                ),
                'normal',
            ),
        );
    }

    /**
     * @return mixed[]
     */
    public function buildArray(): array
    {
        /** @var CartModel|null $cart */
        $cart = $this->findSession()?->getSessionCart($this->dispatcher);

        if (null === $cart) {
            return [];
        }

        $this->sessionCart = $cart;

        $returnArray = iterator_to_array($cart->getCartItems());

        $orders = $this->getOrder();

        foreach ($orders as $order) {
            if ('reverse' === $order) {
                $returnArray = array_reverse($returnArray, false);
            }
        }

        return $returnArray;
    }

    /**
     * @throws PropelException
     */
    public function parseResults(LoopResult $loopResult): LoopResult
    {
        $taxEngine = $this->container->get('thelia.taxEngine');
        $taxCountry = $taxEngine->getDeliveryCountry();
        $taxState = $taxEngine->getDeliveryState();
        $locale = $this->sessionLang()->getLocale();
        $checkAvailability = ConfigQuery::checkAvailableStock();
        $defaultAvailability = (int) ConfigQuery::read('default-available-stock', 100);
        $sellableLines = $checkAvailability && null !== $this->sessionCart
            ? ($this->sellableStock ?? new SellableStock(new NoReservedQuantity(), $this->saleUnitAvailableStock))->forCart($this->sessionCart)
            : [];
        $bundleAvailabilities = $checkAvailability ? $this->bundleAvailabilitiesOf($loopResult) : [];

        /** @var CartItemModel $cartItem */
        foreach ($loopResult->getResultDataCollection() as $cartItem) {
            $product = $cartItem->getProduct(null, $locale);
            $productSaleElement = $cartItem->getProductSaleElements();

            $loopResultRow = new LoopResultRow($cartItem);

            $loopResultRow->set('ITEM_ID', $cartItem->getId());
            $loopResultRow->set('TITLE', $product->getTitle());
            $loopResultRow->set('REF', $product->getRef());
            $loopResultRow->set('QUANTITY', $cartItem->getQuantity());
            $loopResultRow->set('PRODUCT_ID', $product->getId());
            $loopResultRow->set('PRODUCT_URL', $product->getUrl($this->sessionLang()->getLocale()));

            if (isset($bundleAvailabilities[(int) $cartItem->getId()])) {
                // A bundle line is supplied by its components, never by the stock of the sale element that stands for it.
                $available = $bundleAvailabilities[(int) $cartItem->getId()];
                $loopResultRow->set('STOCK', $available >= CartLineAvailability::UNLIMITED ? $defaultAvailability : (int) $available);
            } elseif (!$checkAvailability || 1 === $product->getVirtual() || null !== $cartItem->getBundleComposition()) {
                $loopResultRow->set('STOCK', $defaultAvailability);
            } else {
                // What the line may still be raised to: the stock (the sale unit's own when it keeps one) and what
                // the sale mode of the sale element allows below zero, less what the other carts hold: the number
                // the cart refuses above. The default availability when it sells without limit.
                $available = $sellableLines[(int) $cartItem->getId()]['available'] ?? null;
                $loopResultRow->set('STOCK', $available ?? $defaultAvailability);
            }

            $loopResultRow
                ->set('PRICE', $cartItem->getPrice())
                ->set('PROMO_PRICE', $cartItem->getPromoPrice())
                ->set('TAXED_PRICE', MoneyRounding::toTheCent($cartItem->getTaxedPrice($taxCountry, $taxState)))
                ->set('PROMO_TAXED_PRICE', MoneyRounding::toTheCent($cartItem->getTaxedPromoPrice($taxCountry, $taxState)))
                ->set('IS_PROMO', 1 === $cartItem->getPromo() ? 1 : 0);

            $loopResultRow
                ->set('TOTAL_PRICE', $cartItem->getTotalPrice())
                ->set('TOTAL_PROMO_PRICE', $cartItem->getTotalPromoPrice())
                ->set('TOTAL_TAXED_PRICE', $cartItem->getTotalTaxedPrice($taxCountry, $taxState))
                ->set('TOTAL_PROMO_TAXED_PRICE', $cartItem->getTotalTaxedPromoPrice($taxCountry, $taxState));

            $loopResultRow
                ->set('REAL_PRICE', $cartItem->getRealPrice())
                ->set('REAL_TAXED_PRICE', MoneyRounding::toTheCent($cartItem->getRealTaxedPrice($taxCountry, $taxState)))
                ->set('REAL_TOTAL_PRICE', $cartItem->getTotalRealPrice())
                ->set('REAL_TOTAL_TAXED_PRICE', $cartItem->getTotalRealTaxedPrice($taxCountry, $taxState));

            $loopResultRow->set('PRODUCT_SALE_ELEMENTS_ID', $productSaleElement->getId());
            $loopResultRow->set('PRODUCT_SALE_ELEMENTS_REF', $productSaleElement->getRef());
            $this->addOutputFields($loopResultRow, $cartItem);
            $loopResult->addRow($loopResultRow);
        }

        return $loopResult;
    }

    /**
     * @deprecated since 3.5.0, to be removed in 4.0: read $this->dispatcher, which is typed on the
     *             interface and may be a traced dispatcher in debug mode
     */
    public function getDispatcher(): EventDispatcher
    {
        return $this->dispatcher;
    }

    /**
     * What the components allow for the bundle lines of the cart, asked together.
     *
     * @return array<int, float> keyed by line id, the bundle lines only
     */
    private function bundleAvailabilitiesOf(LoopResult $loopResult): array
    {
        if (null === $this->cartLineAvailability) {
            return [];
        }

        $lines = [];

        /** @var CartItemModel $cartItem */
        foreach ($loopResult->getResultDataCollection() as $cartItem) {
            if (null !== $composition = $cartItem->getBundleCompositionValue()) {
                $lines[(int) $cartItem->getId()] = [$cartItem->getProductSaleElements(), $composition];
            }
        }

        return $this->cartLineAvailability->forBundleLines($lines);
    }
}
