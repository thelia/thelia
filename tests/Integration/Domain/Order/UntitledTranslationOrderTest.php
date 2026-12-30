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

namespace Thelia\Tests\Integration\Domain\Order;

use Thelia\Condition\ConditionCollection;
use Thelia\Condition\ConditionFactory;
use Thelia\Condition\Implementation\MatchForEveryone;
use Thelia\Core\Event\Cart\CartEvent;
use Thelia\Core\Event\Order\OrderEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Core\Security\SecurityContext;
use Thelia\Domain\Order\OrderFacade;
use Thelia\Model\Attribute;
use Thelia\Model\AttributeAv;
use Thelia\Model\LangQuery;
use Thelia\Model\ModuleQuery;
use Thelia\Model\Order;
use Thelia\Model\OrderCouponQuery;
use Thelia\Model\OrderProductAttributeCombination;
use Thelia\Model\OrderProductAttributeCombinationQuery;
use Thelia\Model\OrderProductQuery;
use Thelia\Model\OrderStatusQuery;
use Thelia\Tests\Integration\Domain\Promotion\ActionIntegrationPromotionTestCase;

/**
 * A translation may exist without a title: a merchant who only wrote the summary of an
 * attribute in French. The order placed in that language is written all the same, under
 * the title the shop has.
 */
final class UntitledTranslationOrderTest extends ActionIntegrationPromotionTestCase
{
    public function testAnAttributeWithoutATitleInTheLanguageOfTheOrderTakesTheDefaultOne(): void
    {
        [$attribute, $value] = $this->colour('en_US');
        $this->translateWithoutATitle($attribute, $value, 'fr_FR');

        $combination = $this->combinationOf($this->placeFrenchOrderOf($attribute, $value));

        self::assertSame('Colour', $combination->getAttributeTitle());
        self::assertSame('Red', $combination->getAttributeAvTitle());
    }

    public function testAnAttributeTitledInAnotherLanguageOnlyKeepsThatTitle(): void
    {
        [$attribute, $value] = $this->colour('de_DE');
        $this->translateWithoutATitle($attribute, $value, 'fr_FR');
        $this->translateWithoutATitle($attribute, $value, 'en_US');

        $combination = $this->combinationOf($this->placeFrenchOrderOf($attribute, $value));

        self::assertSame('Colour', $combination->getAttributeTitle());
        self::assertSame('Red', $combination->getAttributeAvTitle());
    }

    public function testAnAttributeWithNoTitleAtAllStillGetsAnOrder(): void
    {
        [$attribute, $value] = $this->colour('en_US');
        $this->translateWithoutATitle($attribute, $value, 'fr_FR');
        $attribute->setLocale('en_US')->setTitle(null)->save();
        $value->setLocale('en_US')->setTitle(null)->save();

        $combination = $this->combinationOf($this->placeFrenchOrderOf($attribute, $value));

        self::assertSame('DEFAULT TITLE', $combination->getAttributeTitle());
        self::assertSame('DEFAULT TITLE', $combination->getAttributeAvTitle());
    }

    public function testACouponNotWrittenInTheLanguageOfTheOrderKeepsItsWording(): void
    {
        $conditions = new ConditionCollection();
        $conditions[] = $this->getService(MatchForEveryone::class);
        $coupon = $this->factory->coupon([
            'title' => 'Welcome',
            'locale' => 'en_US',
            'conditions' => $this->getService(ConditionFactory::class)->serializeConditionCollection($conditions),
        ]);
        $this->session()->setLang(LangQuery::create()->findOneByLocale('fr_FR'));
        $this->session()->setConsumedCoupons([$coupon->getCode()]);

        $order = $this->placeFrenchOrderOf(...$this->colour('en_US'));

        self::assertSame('Welcome', OrderCouponQuery::create()->filterByOrderId($order->getId())->findOne()?->getTitle());
    }

    /**
     * @return array{0: Attribute, 1: AttributeAv}
     */
    private function colour(string $locale): array
    {
        $attribute = $this->factory->attribute(['title' => 'Colour', 'locale' => $locale]);

        return [$attribute, $this->factory->attributeAv($attribute, ['title' => 'Red', 'locale' => $locale])];
    }

    private function translateWithoutATitle(Attribute $attribute, AttributeAv $value, string $locale): void
    {
        $attribute->setLocale($locale)->setChapo('Summary')->save();
        $value->setLocale($locale)->setChapo('Summary')->save();
    }

    private function placeFrenchOrderOf(Attribute $attribute, AttributeAv $value): Order
    {
        $product = $this->product();
        $saleElements = $this->defaultPseFor($product);
        $saleElements->setQuantity(10)->save();
        $this->factory->attributeCombination($saleElements, $value);

        $cart = $this->newEmptyCart();
        $this->dispatch(
            (new CartEvent($cart))
                ->setProductId($product->getId())
                ->setProductSaleElementsId($saleElements->getId())
                ->setQuantity(1)
                ->setNewness(true)
                ->setAppend(false),
            TheliaEvents::CART_ADDITEM,
        );
        $cart->reload();

        $customer = $this->factory->customer($this->factory->customerTitle());
        $this->getService(SecurityContext::class)->setCustomerUser($customer);
        $sessionOrder = $this->session()->getOrder();
        $sessionOrder
            ->setDeliveryOrderAddressId($this->factory->orderAddress()->getId())
            ->setInvoiceOrderAddressId($this->factory->orderAddress()->getId())
            ->setStatusId(OrderStatusQuery::getNotPaidStatus()?->getId())
            ->setDeliveryModuleId(ModuleQuery::create()->findOneByCode('CustomDelivery')?->getId())
            ->setPaymentModuleId(ModuleQuery::create()->findOneByCode('Cheque')?->getId())
            ->setPostage('0')
            ->setPostageTax('0');

        $order = $this->getService(OrderFacade::class)->createOrder(
            $this->dispatcher,
            $sessionOrder,
            $this->session()->getCurrency(),
            LangQuery::create()->findOneByLocale('fr_FR'),
            $cart,
            $customer,
            useOrderDefinedAddresses: true,
        );
        $this->dispatch(new OrderEvent($order), TheliaEvents::ORDER_BEFORE_PAYMENT);

        return $order;
    }

    private function combinationOf(Order $order): OrderProductAttributeCombination
    {
        $line = OrderProductQuery::create()->filterByOrderId($order->getId())->findOne();
        self::assertNotNull($line);

        $combination = OrderProductAttributeCombinationQuery::create()->filterByOrderProductId($line->getId())->findOne();
        self::assertNotNull($combination);

        return $combination;
    }
}
