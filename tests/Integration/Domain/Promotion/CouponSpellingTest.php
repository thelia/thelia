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

namespace Thelia\Tests\Integration\Domain\Promotion;

use PHPUnit\Framework\Attributes\DataProvider;
use Thelia\Condition\ConditionCollection;
use Thelia\Condition\ConditionFactory;
use Thelia\Condition\Implementation\MatchForEveryone;
use Thelia\Core\Event\Coupon\CouponConsumeEvent;
use Thelia\Core\Event\Order\OrderEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Core\Security\SecurityContext;
use Thelia\Domain\Promotion\Coupon\Service\CouponManager;
use Thelia\Model\Coupon;
use Thelia\Model\OrderCouponQuery;

/**
 * The database reads a code the same whatever its case or the space after it: however a
 * buyer types it, and however many times, it is one coupon.
 */
final class CouponSpellingTest extends ActionIntegrationPromotionTestCase
{
    public function testACouponTypedUnderSeveralSpellingsAppliesOnce(): void
    {
        $this->cumulativeCoupon('NOEL10');
        $cart = $this->newEmptyCart();
        $this->addItem($cart, $this->product(), 10);

        $this->type('NOEL10');
        $discount = (float) $this->session()->getSessionCart($this->dispatcher)->getDiscount();
        self::assertGreaterThan(0.0, $discount);

        foreach (['noel10', 'Noel10', 'NOEL10 ', 'NOEL10'] as $spelling) {
            $this->type($spelling);
            self::assertSame($discount, (float) $this->session()->getSessionCart($this->dispatcher)->getDiscount(), $spelling);
        }

        self::assertSame(['NOEL10'], array_values($this->session()->getConsumedCoupons()));
    }

    /**
     * @param list<string> $codes
     */
    #[DataProvider('sessionsOpenedBefore')]
    public function testACodeAlreadyKeptUnderSeveralSpellingsAppliesOnceAndIsPutBackInOrder(array $codes): void
    {
        $this->cumulativeCoupon('NOEL10');
        $cart = $this->newEmptyCart();
        $this->addItem($cart, $this->product(), 10);
        $this->session()->setConsumedCoupons($codes);

        $manager = $this->getService(CouponManager::class);
        $manager->invalidateCurrentCoupons();

        self::assertCount(1, $manager->getCouponsKept());
        self::assertSame(['NOEL10'], $this->session()->getConsumedCoupons());

        $this->type('nOEL10');
        self::assertCount(1, $manager->getCouponsKept());
    }

    /** @return iterable<string, array{list<string>}> */
    public static function sessionsOpenedBefore(): iterable
    {
        yield 'two cases' => [['NOEL10', 'noel10', 'Noel10']];
        yield 'one, in another case' => [['noel10']];
        yield 'a trailing space' => [['NOEL10 ', 'NOEL10']];
    }

    public function testTheOrderRecordsTheCouponOnce(): void
    {
        $coupon = $this->cumulativeCoupon('NOEL10', ['maxUsage' => 1, 'perCustomerUsageCount' => true]);
        $customer = $this->factory->customer($this->factory->customerTitle());
        $this->getService(SecurityContext::class)->setCustomerUser($customer);
        $cart = $this->newEmptyCart();
        $this->addItem($cart, $this->product(), 10);

        foreach (['NOEL10', 'noel10', 'Noel10'] as $spelling) {
            $this->type($spelling);
        }

        $order = $this->factory->order($customer);
        $this->dispatch(new OrderEvent($order), TheliaEvents::ORDER_BEFORE_PAYMENT);

        self::assertSame([$coupon->getCode()], array_map(
            static fn ($orderCoupon): string => $orderCoupon->getCode(),
            iterator_to_array(OrderCouponQuery::create()->filterByOrderId($order->getId())->find()),
        ));
    }

    private function type(string $code): void
    {
        $this->dispatch(new CouponConsumeEvent($code), TheliaEvents::COUPON_CONSUME);
    }

    /** @param array<string, mixed> $overrides */
    private function cumulativeCoupon(string $code, array $overrides = []): Coupon
    {
        $conditions = new ConditionCollection();
        $conditions[] = $this->getService(MatchForEveryone::class);

        return $this->factory->coupon($overrides + [
            'code' => $code,
            'type' => 'thelia.coupon.type.remove_x_percent',
            'effects' => ['percentage' => 10.0],
            'isCumulative' => true,
            'conditions' => $this->getService(ConditionFactory::class)->serializeConditionCollection($conditions),
        ]);
    }
}
