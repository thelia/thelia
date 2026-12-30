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

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;
use Thelia\Core\Event\Delivery\DeliveryPostageEvent;
use Thelia\Core\Event\Payment\IsValidPaymentEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Domain\Checkout\DTO\CheckoutPlacementRequest;
use Thelia\Domain\Checkout\DTO\CheckoutPlacementResult;
use Thelia\Domain\Checkout\Exception\OrderApprovalRequestedException;
use Thelia\Domain\Checkout\Service\CheckoutPlacementService;
use Thelia\Domain\Checkout\Service\ConsentProvider;
use Thelia\Domain\Company\Service\CompanyMembershipReader;
use Thelia\Domain\OrderApproval\OrderApprovalActor;
use Thelia\Domain\OrderApproval\Service\OrderApprovalDecider;
use Thelia\Domain\OrderApproval\Service\OrderApprovalLinks;
use Thelia\Domain\OrderApproval\Service\OrderApprovalResumer;
use Thelia\Domain\Pricing\CustomerPrice\CustomerPriceContext;
use Thelia\Model\Area;
use Thelia\Model\AreaDeliveryModule;
use Thelia\Model\Cart;
use Thelia\Model\CartItemQuery;
use Thelia\Model\Company;
use Thelia\Model\ConsentQuery;
use Thelia\Model\Country;
use Thelia\Model\CountryArea;
use Thelia\Model\Currency;
use Thelia\Model\Customer;
use Thelia\Model\ModuleQuery;
use Thelia\Model\OrderApprovalRequest;
use Thelia\Model\OrderApprovalRequestQuery;
use Thelia\Model\OrderPostage;
use Thelia\Model\ProductPriceQuery;
use Thelia\Tests\Integration\Company\OrderCompanyTestCase;

/**
 * A buyer of a company at the checkout, placing through the service the front API and the themes
 * go through, with an approver in the same company. The carrier and the payment module answer
 * without a gateway; the mandatory consents are turned off.
 */
abstract class OrderApprovalTestCase extends OrderCompanyTestCase
{
    /** @var list<array{string, callable}> */
    private array $registeredListeners = [];

    private ?Country $servedCountry = null;

    /** What the carrier quotes for any cart, taxes included. */
    protected float $carrierPostage = 0.0;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (ConsentQuery::create()->filterByMandatory(1)->find($this->getPropelConnection()) as $consent) {
            $consent->setActive(0)->save($this->getPropelConnection());
        }

        $this->getService(ConsentProvider::class)->forgetCache();
        $this->getService(CompanyMembershipReader::class)->reset();
    }

    protected function tearDown(): void
    {
        foreach ($this->registeredListeners as [$eventName, $listener]) {
            $this->dispatcher->removeListener($eventName, $listener);
        }

        $this->getService(ConsentProvider::class)->forgetCache();
        $this->getService(CompanyMembershipReader::class)->reset();

        parent::tearDown();
    }

    /**
     * A buyer with an order limit of 200, and an approver, of the same company.
     *
     * @return array{0: Customer, 1: Customer, 2: Company}
     */
    protected function buyerAndApprover(string $orderLimit = '200.000000'): array
    {
        $company = $this->company();

        return [$this->buyerOf($company, orderLimit: $orderLimit), $this->buyerOf($company, 'approver'), $company];
    }

    /**
     * A cart ready to be paid: a carrier serving the country of its addresses, a payment module.
     */
    protected function readyCart(Customer $buyer, string $price, ?Currency $currency = null, string $postage = '0'): Cart
    {
        $country = $this->servedCountry();
        $delivery = ModuleQuery::create()->findOneByCode('CustomDelivery') ?? throw new \RuntimeException('No delivery module installed.');
        $payment = ModuleQuery::create()->findOneByCode('Cheque') ?? throw new \RuntimeException('No payment module installed.');

        $cart = $this->cartOf($buyer, $price, postage: $postage, currency: $currency);
        $cart
            ->setAddressDeliveryId($this->fixtures->cartAddress(null, $country)->getId())
            ->setAddressInvoiceId($this->fixtures->cartAddress(null, $country)->getId())
            ->setDeliveryModuleId($delivery->getId())
            ->setPaymentModuleId($payment->getId())
            ->save($this->getPropelConnection());

        return $cart;
    }

    protected function place(Cart $cart, Customer $customer, bool $atTheKeyboard = true, ?Currency $currency = null): \Thelia\Model\Order
    {
        $result = $this->checkout($cart, $customer, $currency);

        return \Thelia\Model\OrderQuery::create()->findPk($result->orderId) ?? throw new \LogicException('The order was just placed.');
    }

    protected function checkout(Cart $cart, Customer $customer, ?Currency $currency = null): CheckoutPlacementResult
    {
        return $this->getService(CheckoutPlacementService::class)->place(
            new CheckoutPlacementRequest($cart, $customer, $currency ?? $cart->getCurrency() ?? $this->fixtures->currency(), $this->fixtures->lang(), []),
        );
    }

    /**
     * What the catalog asks today for every line of the cart, for the next request to read.
     */
    protected function theCatalogAsks(string $price, Cart $cart): void
    {
        foreach (CartItemQuery::create()->filterByCartId($cart->getId())->find($this->getPropelConnection()) as $line) {
            foreach (ProductPriceQuery::create()->filterByProductSaleElementsId($line->getProductSaleElementsId())->find($this->getPropelConnection()) as $productPrice) {
                $productPrice->setPrice($price)->setPromoPrice($price)->save($this->getPropelConnection());
            }
        }

        // A request keeps the prices it has read, and the one that follows reads them again.
        $this->getService(CustomerPriceContext::class)->reset();
    }

    /**
     * Pays the cart and expects the payment to stop on an approval.
     */
    protected function submit(Cart $cart, Customer $buyer): OrderApprovalRequest
    {
        try {
            $this->checkout($cart, $buyer);
        } catch (OrderApprovalRequestedException $requested) {
            return OrderApprovalRequestQuery::create()->findPk($requested->request->getId()) ?? throw new \LogicException('The request was just written.');
        }

        self::fail('The payment did not stop on an approval.');
    }

    protected function accept(OrderApprovalRequest $request, Customer $approver): OrderApprovalRequest
    {
        return $this->getService(OrderApprovalDecider::class)->accept((int) $request->getId(), OrderApprovalActor::customer($approver));
    }

    protected function resumeUrl(OrderApprovalRequest $request): string
    {
        return $this->getService(OrderApprovalLinks::class)->resumeUrl($request);
    }

    protected function resume(OrderApprovalRequest $request, Customer $buyer): Cart
    {
        return $this->resumer()->resume($this->resumeUrl($request), $buyer);
    }

    /**
     * The resumer of the container, with a limiter of its own: the one of the shop keeps its
     * counts in the cache from one run of the suite to the next.
     */
    protected function resumer(int $limit = 1000): OrderApprovalResumer
    {
        return new OrderApprovalResumer(
            $this->getService(OrderApprovalLinks::class),
            $this->getService(\Thelia\Domain\OrderApproval\Service\OrderApprovalLineInspector::class),
            $this->getService(\Thelia\Domain\OrderApproval\Service\OrderApprovalPlacement::class),
            $this->getService(\Thelia\Domain\OrderApproval\Service\OrderApprovalHistory::class),
            $this->getService(\Symfony\Component\Lock\LockFactory::class),
            $this->getService(\Psr\Clock\ClockInterface::class),
            $this->requestStackWithAClient(),
            new RateLimiterFactory(['id' => 'order_approval_resume_test_'.uniqid(), 'policy' => 'sliding_window', 'limit' => $limit, 'interval' => '1 hour'], new InMemoryStorage()),
            $this->getService(\Thelia\Domain\Catalog\Stock\StockReservationService::class),
        );
    }

    private function requestStackWithAClient(): RequestStack
    {
        $stack = new RequestStack();
        $stack->push(Request::create('/checkout/approval/resume', server: ['REMOTE_ADDR' => '192.0.2.10']));

        return $stack;
    }

    protected function fresh(OrderApprovalRequest $request): OrderApprovalRequest
    {
        $request->reload();

        return $request;
    }

    protected function listen(string $eventName, callable $listener, int $priority): void
    {
        $this->dispatcher->addListener($eventName, $listener, $priority);
        $this->registeredListeners[] = [$eventName, $listener];
    }

    protected function servedCountry(): Country
    {
        if (null !== $this->servedCountry) {
            return $this->servedCountry;
        }

        $country = $this->fixtures->country();
        $delivery = ModuleQuery::create()->findOneByCode('CustomDelivery') ?? throw new \RuntimeException('No delivery module installed.');

        $area = (new Area())->setName('Order approval area '.uniqid());
        $area->save($this->getPropelConnection());
        (new CountryArea())->setAreaId($area->getId())->setCountryId($country->getId())->save($this->getPropelConnection());
        (new AreaDeliveryModule())->setAreaId($area->getId())->setDeliveryModuleId($delivery->getId())->save($this->getPropelConnection());

        $this->listen(TheliaEvents::MODULE_DELIVERY_GET_POSTAGE, function (DeliveryPostageEvent $event): void {
            $event->setValidModule(true);
            $event->setPostage(new OrderPostage($this->carrierPostage, 0.0, 'VAT'));
            $event->stopPropagation();
        }, 512);
        $this->listen(TheliaEvents::MODULE_PAYMENT_IS_VALID, static function (IsValidPaymentEvent $event): void {
            $event->setValidModule(true);
            $event->stopPropagation();
        }, 512);

        return $this->servedCountry = $country;
    }
}
