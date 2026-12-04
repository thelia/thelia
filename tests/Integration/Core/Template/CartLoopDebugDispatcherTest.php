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

use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Debug\TraceableEventDispatcher;
use Symfony\Component\Stopwatch\Stopwatch;
use Symfony\Contracts\Translation\TranslatorInterface;
use Thelia\Core\HttpFoundation\Session\Session;
use Thelia\Core\Security\SecurityContext;
use Thelia\Core\Template\Loop\Cart;
use Thelia\Test\ActionIntegrationTestCase;

/**
 * In debug mode the loops are given the traced dispatcher of the profiler: the cart loop read
 * the session cart through a getter typed on the concrete dispatcher, and every cart loop of a
 * shop in development failed on a TypeError.
 */
final class CartLoopDebugDispatcherTest extends ActionIntegrationTestCase
{
    public function testTheCartLoopReadsTheCartWithTheDispatcherOfTheDebugMode(): void
    {
        $product = $this->factory->product($this->factory->category(), $this->factory->taxRule(), $this->factory->currency());
        $cart = $this->factory->cart(null, ['currency' => $this->factory->currency()]);
        $line = $this->factory->cartItem($cart, $product);

        $requestStack = $this->getService(RequestStack::class);
        $session = $requestStack->getCurrentRequest()?->getSession();
        self::assertInstanceOf(Session::class, $session);
        $session->setSessionCart($cart);

        $loop = $this->getService(Cart::class);
        $loop->init(
            static::getContainer(),
            $requestStack,
            new TraceableEventDispatcher($this->getService(EventDispatcherInterface::class), new Stopwatch()),
            $this->getService(SecurityContext::class),
            $this->getService(TranslatorInterface::class),
            [],
            'dev',
        );
        $loop->initializeArgs(['type' => 'cart']);

        $lines = $loop->buildArray();

        self::assertCount(1, $lines);
        self::assertSame($line->getId(), $lines[0]->getId());
    }
}
