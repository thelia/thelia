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

namespace Thelia\Domain\OrderApproval\Service;

use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\UriSigner;
use Symfony\Component\Routing\Exception\ExceptionInterface as RoutingException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Thelia\Model\ConfigQuery;
use Thelia\Model\OrderApprovalRequest;
use Thelia\Model\SaleUnit;

/**
 * The two links the e-mails of a request carry, to the front office of the shop.
 *
 * The link that rebuilds the cart of an accepted request is signed and dated: it names the
 * request in its query (`request`) and nothing else, and only the signature makes it worth
 * anything. The theme declares the route `checkout.approval.resume` (no path parameter) and
 * hands the whole URL it was called with to {@see OrderApprovalResumer::resume()}. The link to
 * the screen of a request is a plain one, to `account.approval.show` with the parameter
 * `approvalRequestId`: the screen is behind the sign-in, and the e-mail never carries a link that
 * decides by a click.
 *
 * The cart of a sale unit that has its own domain is resumed on that domain, the only one that sells
 * at its prices and from its stock.
 *
 * A theme that does not declare the routes yet gets the paths below, under the address of the
 * shop.
 */
final readonly class OrderApprovalLinks
{
    public const string RESUME_ROUTE = 'checkout.approval.resume';
    public const string VIEW_ROUTE = 'account.approval.show';
    public const string REQUEST_PARAMETER = 'request';
    public const string VIEW_ROUTE_PARAMETER = 'approvalRequestId';

    /** How long the link that rebuilds the cart stays valid, from the moment it is written. */
    public const int RESUME_LINK_LIFETIME_HOURS = 72;

    private const string RESUME_FALLBACK_PATH = '/checkout/approval/resume';
    private const string VIEW_FALLBACK_PATH = '/account/approvals/%d';

    /**
     * @param string|null $siteUrl the address of the shop; read from the configuration (url_site) when not given
     */
    public function __construct(
        private UriSigner $uriSigner,
        private UrlGeneratorInterface $urlGenerator,
        private ClockInterface $clock,
        private ?string $siteUrl = null,
    ) {
    }

    public function resumeUrl(OrderApprovalRequest $request): string
    {
        $url = $this->absolute(self::RESUME_ROUTE, [], self::RESUME_FALLBACK_PATH, $request->getSaleUnit());
        $url .= (str_contains($url, '?') ? '&' : '?').self::REQUEST_PARAMETER.'='.(int) $request->getId();

        return $this->uriSigner->sign($url, $this->clock->now()->modify(\sprintf('+%d hours', self::RESUME_LINK_LIFETIME_HOURS)));
    }

    public function viewUrl(OrderApprovalRequest $request): string
    {
        return $this->absolute(
            self::VIEW_ROUTE,
            [self::VIEW_ROUTE_PARAMETER => (int) $request->getId()],
            \sprintf(self::VIEW_FALLBACK_PATH, (int) $request->getId()),
        );
    }

    /**
     * The request a resume link names, when its signature holds and it has not expired; null for
     * any other link, whatever is wrong with it.
     */
    public function requestIdOfResumeUrl(string $signedUrl): ?int
    {
        if (!$this->uriSigner->check($signedUrl)) {
            return null;
        }

        parse_str((string) parse_url($signedUrl, \PHP_URL_QUERY), $query);
        $requestId = $query[self::REQUEST_PARAMETER] ?? null;

        return \is_string($requestId) && ctype_digit($requestId) && (int) $requestId > 0 ? (int) $requestId : null;
    }

    /**
     * @param array<string, int|string> $parameters
     */
    private function absolute(string $route, array $parameters, string $fallbackPath, ?SaleUnit $saleUnit = null): string
    {
        $siteUrl = $this->onTheDomainOf($saleUnit, rtrim($this->siteUrl ?? (string) ConfigQuery::read('url_site'), '/'));

        try {
            if ('' === $siteUrl) {
                return $this->urlGenerator->generate($route, $parameters, UrlGeneratorInterface::ABSOLUTE_URL);
            }

            $path = $this->urlGenerator->generate($route, $parameters, UrlGeneratorInterface::ABSOLUTE_PATH);
            // Served from a subdirectory, the router prefixes the path with it, and url_site ends with it.
            $baseUrl = $this->urlGenerator->getContext()->getBaseUrl();

            if ('' !== $baseUrl && str_starts_with($path, $baseUrl.'/')) {
                $path = substr($path, \strlen($baseUrl));
            }

            return $siteUrl.$path;
        } catch (RoutingException) {
            return $siteUrl.$fallbackPath;
        }
    }

    /**
     * The address of the shop with the domain of the sale unit in place of its own: the unit keeps a
     * bare host, the scheme, the port and the directory are those of the shop.
     */
    private function onTheDomainOf(?SaleUnit $saleUnit, string $siteUrl): string
    {
        $host = null !== $saleUnit && $saleUnit->getActive() ? (string) $saleUnit->getUrl() : '';

        if ('' === $host) {
            return $siteUrl;
        }

        $context = $this->urlGenerator->getContext();

        if ('' === $siteUrl) {
            return $context->getScheme().'://'.$host.$context->getBaseUrl();
        }

        $parts = parse_url($siteUrl) ?: [];

        return ($parts['scheme'] ?? $context->getScheme()).'://'.$host.(isset($parts['port']) ? ':'.$parts['port'] : '').($parts['path'] ?? '');
    }
}
