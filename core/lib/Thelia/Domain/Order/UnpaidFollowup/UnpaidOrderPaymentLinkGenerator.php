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

namespace Thelia\Domain\Order\UnpaidFollowup;

use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\UriSigner;
use Symfony\Component\Routing\Exception\RouteNotFoundException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Order;
use Thelia\Tools\ShopUrl;

/**
 * Builds the link a reminder brings the customer back to the payment of their order with.
 *
 * The link names the order and expires: it is signed with the application secret, so it
 * cannot be pointed at another order, and the theme that answers it (route
 * {@see self::ROUTE}) checks the signature before it does anything. A theme that has no
 * such route gets no link, and the reminder then sends the customer to their account.
 *
 * The address is the one of the shop (`url_site`): the link is built from a command, where
 * there is no request to take one from.
 */
final readonly class UnpaidOrderPaymentLinkGenerator
{
    public const string ROUTE = 'checkout_resume_payment';
    public const int LIFETIME_DAYS = 30;

    public function __construct(
        private UriSigner $uriSigner,
        private UrlGeneratorInterface $urlGenerator,
        private ClockInterface $clock,
    ) {
    }

    /**
     * False when the shop has no `url_site` and is not served on an address either (no request, and
     * a `DEFAULT_URI` that names the machine itself): a link would lead its reader to their own computer.
     */
    public function isShopAddressKnown(): bool
    {
        if ('' !== trim((string) ConfigQuery::read('url_site'))) {
            return true;
        }

        $context = $this->urlGenerator->getContext();

        return null !== ShopUrl::nonLocal($context->getScheme().'://'.$context->getHost());
    }

    public function generate(Order $order): ?string
    {
        $parameters = ['orderId' => (int) $order->getId()];
        $siteUrl = rtrim((string) ConfigQuery::read('url_site'), '/');

        try {
            $url = '' === $siteUrl
                ? $this->urlGenerator->generate(self::ROUTE, $parameters, UrlGeneratorInterface::ABSOLUTE_URL)
                : $siteUrl.$this->pathFromTheShopRoot($parameters);
        } catch (RouteNotFoundException) {
            return null;
        }

        return $this->uriSigner->sign($url, $this->clock->now()->modify(\sprintf('+%d days', self::LIFETIME_DAYS)));
    }

    /**
     * @param array<string, int> $parameters
     */
    private function pathFromTheShopRoot(array $parameters): string
    {
        $path = $this->urlGenerator->generate(self::ROUTE, $parameters, UrlGeneratorInterface::ABSOLUTE_PATH);

        // During a request served from a subdirectory, the router prefixes the path with it,
        // and `url_site` already ends with it: the link would name it twice.
        $baseUrl = $this->urlGenerator->getContext()->getBaseUrl();

        if ('' !== $baseUrl && str_starts_with($path, $baseUrl.'/')) {
            return substr($path, \strlen($baseUrl));
        }

        return $path;
    }
}
