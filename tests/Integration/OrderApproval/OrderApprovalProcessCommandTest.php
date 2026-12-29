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

use App\Kernel;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Mailer\Event\MessageEvent;
use Thelia\Model\ConfigQuery;
use Thelia\Tools\URL;

/**
 * The scheduled run mails the approvers from a process that never had a request.
 */
final class OrderApprovalProcessCommandTest extends OrderApprovalTestCase
{
    public function testTheReminderShowsTheLogoAtTheAddressOfTheShop(): void
    {
        [$buyer] = $this->buyerAndApprover();
        $request = $this->submit($this->readyCart($buyer, '300'), $buyer);
        $request->setExpiresAt(new \DateTimeImmutable('+2 hours'))->save($this->getPropelConnection());
        ConfigQuery::write('url_site', 'https://shop.example.com');
        ConfigQuery::write('store_email', 'shop@example.com');

        $bodies = $this->mailedFromAConsole('order-approval:process');

        self::assertCount(1, $bodies);
        self::assertStringContainsString('https://shop.example.com/account/approvals/'.$request->getId(), $bodies[0]);
        self::assertStringContainsString('src="https://shop.example.com/cache/images/store/', $bodies[0]);
    }

    /**
     * A kernel of its own and no address of the shop known yet, as in a console process.
     *
     * @return list<string> the HTML of the messages sent
     */
    private function mailedFromAConsole(string $command): array
    {
        $bodies = [];
        $requestStack = $this->getService(RequestStack::class);
        /** @var list<Request> $requests */
        $requests = [];

        while (null !== $request = $requestStack->pop()) {
            $requests[] = $request;
        }

        $url = new \ReflectionProperty(URL::class, 'instance');
        $urlOfTheTests = $url->getValue();
        $url->setValue(null, null);
        $kernel = new Kernel('test', false);

        try {
            $kernel->boot();
            $kernel->getContainer()->get('event_dispatcher')->addListener(MessageEvent::class, static function (MessageEvent $event) use (&$bodies): void {
                if (!$event->isQueued()) {
                    $bodies[] = (string) $event->getMessage()->getHtmlBody();
                }
            }, -1000);

            self::assertSame(0, (new CommandTester((new Application($kernel))->find($command)))->execute([]));
        } finally {
            $kernel->shutdown();
            $url->setValue(null, $urlOfTheTests);

            foreach (array_reverse($requests) as $request) {
                $requestStack->push($request);
            }

            ConfigQuery::resetCache();
        }

        return $bodies;
    }
}
