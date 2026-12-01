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

namespace Thelia\Tests\Unit\Domain\OrderApproval;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\UriSigner;
use Symfony\Component\Routing\Generator\UrlGenerator;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use Thelia\Domain\OrderApproval\Service\OrderApprovalLinks;
use Thelia\Model\OrderApprovalRequest;

/**
 * The signed link that rebuilds the cart of an accepted request: it names the request it was made
 * for while its signature holds and its date has not passed, and nothing otherwise.
 */
final class OrderApprovalLinksTest extends TestCase
{
    private MockClock $clock;

    private UriSigner $signer;

    protected function setUp(): void
    {
        $this->clock = new MockClock();
        $this->signer = new UriSigner('a-secret-of-the-shop', clock: $this->clock);
    }

    public function testAValidLinkNamesItsRequest(): void
    {
        $url = $this->links()->resumeUrl($this->request(42));

        self::assertStringStartsWith('http://shop.test/checkout/approval/resume?', $url);
        self::assertSame(42, $this->links()->requestIdOfResumeUrl($url));
    }

    public function testAnExpiredLinkNamesNothing(): void
    {
        $url = $this->links()->resumeUrl($this->request(42));

        $this->clock->modify(\sprintf('+%d hours', OrderApprovalLinks::RESUME_LINK_LIFETIME_HOURS + 1));

        self::assertNull($this->links()->requestIdOfResumeUrl($url));
    }

    public function testAnAlteredLinkNamesNothing(): void
    {
        $url = $this->links()->resumeUrl($this->request(42));

        self::assertNull($this->links()->requestIdOfResumeUrl(str_replace('request=42', 'request=43', $url)));
        self::assertNull($this->links()->requestIdOfResumeUrl((string) preg_replace('/_hash=[^&]+/', '_hash=forged', $url)));
        self::assertNull($this->links()->requestIdOfResumeUrl('http://shop.test/checkout/approval/resume?request=42'));
    }

    public function testAThemeWithoutTheRoutesGetsTheDocumentedPaths(): void
    {
        $links = $this->links(new RouteCollection());

        $resumeUrl = $links->resumeUrl($this->request(7));

        self::assertStringStartsWith('/checkout/approval/resume?', $resumeUrl);
        self::assertSame(7, $links->requestIdOfResumeUrl($resumeUrl));
        self::assertStringEndsWith('/account/approvals/7', $links->viewUrl($this->request(7)));
    }

    private function links(?RouteCollection $routes = null): OrderApprovalLinks
    {
        if (null === $routes) {
            $routes = new RouteCollection();
            $routes->add(OrderApprovalLinks::RESUME_ROUTE, new Route('/checkout/approval/resume'));
            $routes->add(OrderApprovalLinks::VIEW_ROUTE, new Route('/account/approvals/{approvalRequestId}'));
        }

        return new OrderApprovalLinks($this->signer, new UrlGenerator($routes, new RequestContext(host: 'shop.test')), $this->clock, '');
    }

    private function request(int $id): OrderApprovalRequest
    {
        return (new OrderApprovalRequest())->setId($id);
    }
}
