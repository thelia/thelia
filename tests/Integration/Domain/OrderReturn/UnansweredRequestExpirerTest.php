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

namespace Thelia\Tests\Integration\Domain\OrderReturn;

use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Thelia\Core\Event\OrderReturn\OrderReturnEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Domain\OrderReturn\Service\ReturnEligibilityChecker;
use Thelia\Domain\OrderReturn\Service\UnansweredRequestExpirer;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Map\OrderReturnTableMap;
use Thelia\Model\OrderProduct as OrderProductModel;
use Thelia\Model\OrderReturn;
use Thelia\Model\OrderReturnLine;
use Thelia\Model\OrderReturnQuery;
use Thelia\Model\OrderReturnStatus;
use Thelia\Model\OrderReturnStatusQuery;
use Thelia\Model\OrderStatus;
use Thelia\Test\ActionIntegrationTestCase;

/**
 * A request the merchant never answers expires by itself once the delay of the shop is
 * over, from the scheduled run: no request, no session. It frees the quantity it held.
 */
final class UnansweredRequestExpirerTest extends ActionIntegrationTestCase
{
    /** @var list<Request> */
    private array $requestsTakenAway = [];

    protected function setUp(): void
    {
        parent::setUp();

        ConfigQuery::write(ReturnEligibilityChecker::ENABLED_CONFIG_KEY, '1');
        ConfigQuery::write(ReturnEligibilityChecker::UNANSWERED_REQUEST_DAYS_CONFIG_KEY, '30');
    }

    protected function tearDown(): void
    {
        $requestStack = $this->getService(RequestStack::class);

        foreach (array_reverse($this->requestsTakenAway) as $request) {
            $requestStack->push($request);
        }

        ConfigQuery::resetCache();
        OrderReturnStatusQuery::resetCache();

        parent::tearDown();
    }

    public function testAnOverdueRequestExpiresFromTheCommandAndItsQuantityCanBeAskedAgain(): void
    {
        [$return, $orderProduct] = $this->returnInStatus(OrderReturnStatus::CODE_REQUESTED, lastChangedDaysAgo: 31);
        $eligibility = $this->getService(ReturnEligibilityChecker::class);

        self::assertSame(0.0, $eligibility->remainingReturnableQuantity($orderProduct), 'The open request holds the whole line.');

        $this->takeTheRequestsAway();
        $tester = new CommandTester((new Application(self::$kernel))->find('order-return:expire-unanswered'));

        self::assertSame(Command::SUCCESS, $tester->execute([]));

        self::assertSame(OrderReturnStatus::CODE_EXPIRED, $this->reloaded($return)->getStatusCode());
        self::assertSame(3.0, $eligibility->remainingReturnableQuantity($orderProduct));
        self::assertStringContainsString(\sprintf('Return #%d expired', $return->getId()), $tester->getDisplay());
    }

    public function testARequestChangedWithinTheDelayStaysOpen(): void
    {
        [$return] = $this->returnInStatus(OrderReturnStatus::CODE_REQUESTED, lastChangedDaysAgo: 1);

        self::assertNotContains((int) $return->getId(), $this->expirer()->overdueRequestIds(new \DateTimeImmutable()));
    }

    public function testADelayOfZeroLeavesEveryRequestOpen(): void
    {
        ConfigQuery::write(ReturnEligibilityChecker::UNANSWERED_REQUEST_DAYS_CONFIG_KEY, '0');
        $this->returnInStatus(OrderReturnStatus::CODE_REQUESTED, lastChangedDaysAgo: 400);

        self::assertSame([], $this->expirer()->overdueRequestIds(new \DateTimeImmutable()));
    }

    /**
     * An accepted return waits for its parcel, which has its own expiry.
     */
    public function testAnAcceptedReturnIsNotAnUnansweredRequest(): void
    {
        [$return] = $this->returnInStatus(OrderReturnStatus::CODE_ACCEPTED, lastChangedDaysAgo: 31);

        self::assertNotContains((int) $return->getId(), $this->expirer()->overdueRequestIds(new \DateTimeImmutable()));
    }

    /**
     * The merchant accepts the request between the reading of the overdue ones and its turn:
     * accepted may expire too, so only the status the run read keeps it from expiring.
     */
    public function testARequestAcceptedInTheMeantimeIsLeftAccepted(): void
    {
        [$return] = $this->returnInStatus(OrderReturnStatus::CODE_REQUESTED, lastChangedDaysAgo: 31);
        $overdue = $this->expirer()->overdueRequestIds(new \DateTimeImmutable());
        self::assertContains((int) $return->getId(), $overdue);

        $accepted = OrderReturnStatusQuery::create()->findOneByCode(OrderReturnStatus::CODE_ACCEPTED);
        $this->dispatch((new OrderReturnEvent($return))->setTargetStatusId((int) $accepted?->getId()), TheliaEvents::ORDER_RETURN_UPDATE_STATUS);

        self::assertFalse($this->expirer()->expire((int) $return->getId()));
        self::assertSame(OrderReturnStatus::CODE_ACCEPTED, $this->reloaded($return)->getStatusCode());
    }

    private function expirer(): UnansweredRequestExpirer
    {
        return $this->getService(UnansweredRequestExpirer::class);
    }

    private function reloaded(OrderReturn $return): OrderReturn
    {
        OrderReturnTableMap::clearInstancePool();

        return OrderReturnQuery::create()->findPk($return->getId()) ?? self::fail('The return is gone.');
    }

    private function takeTheRequestsAway(): void
    {
        $requestStack = $this->getService(RequestStack::class);

        while (null !== $request = $requestStack->pop()) {
            $this->requestsTakenAway[] = $request;
        }

        self::assertNull($requestStack->getCurrentRequest());
    }

    /**
     * @return array{OrderReturn, OrderProductModel}
     */
    private function returnInStatus(string $statusCode, int $lastChangedDaysAgo): array
    {
        $customer = $this->factory->customer($this->factory->customerTitle());
        $product = $this->factory->product($this->factory->category(), $this->factory->taxRule(), $this->factory->currency());
        $pse = $this->factory->productSaleElement($product, ['quantity' => 10]);
        $order = $this->factory->order($customer, ['statusCode' => OrderStatus::CODE_PAID]);

        $orderProduct = (new OrderProductModel())
            ->setOrderId((int) $order->getId())
            ->setProductRef('REF-'.uniqid())
            ->setProductSaleElementsRef((string) $pse->getRef())
            ->setProductSaleElementsId((int) $pse->getId())
            ->setTitle('A returnable product')
            ->setQuantity(3.0)
            ->setPrice('10.000000')
            ->setPromoPrice('10.000000')
            ->setWasNew(1)
            ->setWasInPromo(0)
            ->setVirtual(0);
        $orderProduct->save($this->getPropelConnection());

        $return = (new OrderReturn())
            ->setOrder($order)
            ->setCustomer($customer)
            ->setOrderReturnStatus(OrderReturnStatusQuery::create()->findOneByCode($statusCode));
        $return->save($this->getPropelConnection());

        (new OrderReturnLine())
            ->setOrderReturn($return)
            ->setOrderProduct($orderProduct)
            ->setProductSaleElementsId((int) $pse->getId())
            ->setQuantity(3.0)
            ->save($this->getPropelConnection());

        OrderReturnQuery::create()
            ->filterById($return->getId())
            ->update(['UpdatedAt' => new \DateTime(\sprintf('-%d days', $lastChangedDaysAgo))], $this->getPropelConnection());

        return [$return, $orderProduct];
    }
}
