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

namespace Thelia\Core\SharedCache;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Thelia\Core\HttpFoundation\RequestPath;
use Thelia\Domain\Localization\VisitorCountry\VisitorCountryMode;
use Thelia\Domain\Pricing\CatalogActivityProbe;
use Thelia\Model\ConfigQuery;

final readonly class SharedCachePolicy
{
    public const array SHAREABLE_VIEWS = ['index', 'category', 'product', 'content', 'folder', 'brand'];

    /**
     * The routes shared like the views, with the keys their answer is tagged with. The
     * sitemap of the theme reads the catalogue without going through `resources()`, so it
     * carries the list keys a change of a product, a category, a content, a folder or a
     * brand purges.
     */
    public const array SHAREABLE_ROUTES = [
        'front_sitemap_index' => self::SITEMAP_KEYS,
        'front_sitemap_section' => self::SITEMAP_KEYS,
    ];

    private const array SITEMAP_KEYS = ['products', 'product_images', 'categories', 'contents', 'folders', 'brands'];

    public const array SENSITIVE_PREFIXES = [
        'admin',
        'api',
        'open_api',
        '_components',
        '_profiler',
        '_wdt',
        'account',
        'checkout',
        'customer',
        'order',
        'password',
        'login',
        'logout',
        'register',
        'address',
        'cart-reminder',
        'back-to-cart',
    ];

    public const string TTL_CONFIG_KEY = 'shared_cache_ttl';

    public const int DEFAULT_TTL = 300;

    public const int MAX_TTL = 86400;

    /** @var list<string> */
    private array $shareableViews;

    /**
     * @param string[]                                  $neverSharedPrefixes the first segments of the addresses that are never
     *                                                                       shared, the parameter `thelia.shared_cache.never_shared_prefixes`,
     *                                                                       read without their slashes and case
     * @param iterable<SharedCacheContributorInterface> $contributors        the modules that add views of their own to {@see self::SHAREABLE_VIEWS}
     * @param SessionCsrfTokens                         $sessionCsrfTokens   whether the page holds a CSRF token kept in the session
     */
    public function __construct(
        private CatalogActivityProbe $catalogActivityProbe,
        private SharedCacheKeyCollector $keyCollector,
        #[Autowire(param: 'thelia.shared_cache.never_shared_prefixes')]
        private array $neverSharedPrefixes = self::SENSITIVE_PREFIXES,
        #[AutowireIterator(SharedCacheContributorInterface::TAG)]
        iterable $contributors = [],
        private SessionCsrfTokens $sessionCsrfTokens = new SessionCsrfTokens(),
    ) {
        $views = self::SHAREABLE_VIEWS;

        foreach ($contributors as $contributor) {
            $views = [...$views, ...$contributor->shareableViews()];
        }

        $this->shareableViews = array_values(array_unique($views));
    }

    public function isTaggable(Request $request, Response $response): bool
    {
        if (!$request->isMethod('GET') && !$request->isMethod('HEAD')) {
            return false;
        }

        if (Response::HTTP_OK !== $response->getStatusCode()) {
            return false;
        }

        if (!\in_array((string) $request->attributes->get('_view', ''), $this->shareableViews, true)
            && !isset(self::SHAREABLE_ROUTES[(string) $request->attributes->get('_route', '')])) {
            return false;
        }

        return !$this->isSensitivePath(RequestPath::decoded($request));
    }

    /**
     * @return list<string>
     */
    public function routeKeys(Request $request): array
    {
        return self::SHAREABLE_ROUTES[(string) $request->attributes->get('_route', '')] ?? [];
    }

    public function isShareable(Request $request, Response $response): bool
    {
        if (!$this->isTaggable($request, $response)) {
            return false;
        }

        if ($request->cookies->count() > 0 || $request->headers->has('Authorization') || $request->isXmlHttpRequest()) {
            return false;
        }

        if ($response->headers->hasCacheControlDirective('no-store') || !$this->keyCollector->isComplete()) {
            return false;
        }

        // A form whose token is kept in the session is the visitor's own: shared, its token would
        // be refused to every other visitor. A form shown on a shared page takes a stateless token
        // id (`framework.csrf_protection.stateless_token_ids`).
        if ($this->sessionCsrfTokens->wereHandedOut()) {
            return false;
        }

        // A page priced or offered in the country of the visitor is personal, whatever the
        // source of the country: the detection is shared with no one while it is active.
        if (VisitorCountryMode::Off !== VisitorCountryMode::fromShopConfiguration()) {
            return false;
        }

        return !$this->anonymousPricesMayVary();
    }

    public static function ttl(): int
    {
        $ttl = (int) ConfigQuery::read(self::TTL_CONFIG_KEY, (string) self::DEFAULT_TTL);

        return $ttl < 1 || $ttl > self::MAX_TTL ? self::DEFAULT_TTL : $ttl;
    }

    /**
     * A request with no cookie and no token is a visitor with no account, who belongs to
     * the default customer group whatever the page: the page that was built for them is
     * the page of every other such visitor, and a customer group that has prices or a
     * discount of its own changes nothing to it. A page is kept apart where the rules and
     * the operations reserved for named customers or groups are running, as before the
     * groups existed, and wherever what a visitor is shown is decided by something that
     * is not the plain catalog: a price list or a catalog restriction assigned to the default
     * group (the visitors' own), and a price display mode other than visible, on the shop or
     * on a product (a page built for a visitor holds no price a customer would see).
     */
    private function anonymousPricesMayVary(): bool
    {
        $activity = $this->catalogActivityProbe->read();

        return $activity->hasActiveNamedRule || $activity->hasActiveReservedSale || $activity->visitorsMayBeShownApart();
    }

    private function isSensitivePath(string $path): bool
    {
        $segment = strtolower(explode('/', ltrim($path, '/'), 2)[0]);

        foreach ($this->neverSharedPrefixes as $prefix) {
            $prefix = strtolower(trim($prefix, '/'));

            if ('' === $prefix) {
                continue;
            }

            if ($segment === $prefix || str_starts_with($segment, $prefix.'-') || str_starts_with($segment, $prefix.'_')) {
                return true;
            }
        }

        return false;
    }
}
