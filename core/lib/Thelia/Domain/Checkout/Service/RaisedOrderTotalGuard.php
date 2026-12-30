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

namespace Thelia\Domain\Checkout\Service;

use Psr\Cache\CacheItemPoolInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Thelia\Core\Event\Order\OrderPayTotalEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Core\Translation\Translator;
use Thelia\Domain\Checkout\Exception\OrderTotalRaisedException;
use Thelia\Domain\Module\Payment\PaymentCartContext;
use Thelia\Domain\Payment\DTO\PaymentComposition;
use Thelia\Domain\Payment\OrderPaymentComposer;
use Thelia\Model\Cart;
use Thelia\Model\Order;

/**
 * A buyer is never charged more for an unpaid order than what they were shown.
 *
 * The payment step shows the cart, and the shop can raise the order afterwards. The first attempt
 * is then refused with the new amount; what the buyer was told is remembered, so the same call goes
 * through next unless the amount moved again. Kept in the cache, which works without a session and
 * leaves the order untouched: an entry that is lost only means the buyer is told once more.
 *
 * A call that follows the refusal too closely was sent before the buyer could read it (a button
 * pressed twice): it is refused as well.
 */
final readonly class RaisedOrderTotalGuard
{
    private const int TOLD_FOR_SECONDS = 3600;
    private const int READ_IN_SECONDS = 3;

    public function __construct(
        private EventDispatcherInterface $dispatcher,
        private OrderPaymentComposer $orderPaymentComposer,
        private PaymentCartContext $paymentCartContext,
        #[Autowire(service: 'cache.app')]
        private CacheItemPoolInterface $cache,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws OrderTotalRaisedException
     */
    public function refuseToChargeMoreThanShown(Order $order, Cart $cart, PaymentComposition $composition): void
    {
        $charged = $this->amountAskedFor($order, $cart);
        // Without parts, the order is compared rather than what the module reads: a fee a listener adds
        // to every payment is not a raise of the shop, and an amount it takes off does not hide one.
        $raise = $composition->isEmpty()
            ? $order->getTotalAmount() - (float) $this->orderPaymentComposer->totalShownOn($cart)
            : $charged - (float) $composition->balance;

        if (round($raise, 2) <= 0.0) {
            return;
        }

        // The date tells apart two orders of the same id and reference, as a database reloaded from a dump writes them.
        $told = $this->cache->getItem('thelia.checkout.raised_order_total.'.hash('xxh128', $order->getId().'|'.$order->getRef().'|'.$order->getCreatedAt()?->format('U.u')));
        $amount = number_format($charged, 2, '.', '');

        $now = $this->clock->now()->getTimestamp();
        ['amount' => $toldAmount, 'at' => $toldAt] = $told->isHit() ? $told->get() : ['amount' => null, 'at' => $now];

        if ($toldAmount !== $amount) {
            $this->cache->save($told->set(['amount' => $amount, 'at' => $now])->expiresAfter(self::TOLD_FOR_SECONDS));
        } elseif ($now - $toldAt >= self::READ_IN_SECONDS) {
            return;
        }

        throw new OrderTotalRaisedException((string) (new \NumberFormatter(Translator::getInstance()->getLocale(), \NumberFormatter::CURRENCY))->formatCurrency($charged, (string) $order->getCurrency()?->getCode()));
    }

    /**
     * What the payment module reads as the amount of the order: the balance left to it when other
     * means hold a part.
     */
    private function amountAskedFor(Order $order, Cart $cart): float
    {
        $event = new OrderPayTotalEvent($order);
        $event->setTax(0)->setIncludePostage(true)->setIncludeDiscount(true);

        $this->paymentCartContext->within(
            $cart,
            fn () => $this->dispatcher->dispatch($event, TheliaEvents::ORDER_PAY_GET_TOTAL),
        );

        return (float) $event->getTotal();
    }
}
