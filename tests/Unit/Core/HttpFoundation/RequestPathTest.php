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

namespace Thelia\Tests\Unit\Core\HttpFoundation;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Thelia\Core\HttpFoundation\RequestPath;

/**
 * The router matches a path it has percent-decoded once. Anything in the core that
 * compares a path against a prefix has to look at that same spelling, or a request
 * routed to /api/admin can be told apart from "/api/admin" by writing one letter as %61.
 */
final class RequestPathTest extends TestCase
{
    /**
     * @return iterable<string, array{0: string, 1: string}>
     */
    public static function spellings(): iterable
    {
        yield 'a plain path is returned as is' => ['/api/admin/customers/2', '/api/admin/customers/2'];
        yield 'an encoded letter in a segment' => ['/api/%61dmin/customers/2', '/api/admin/customers/2'];
        yield 'an encoded letter in the middle of a segment' => ['/api/adm%69n/customers/2', '/api/admin/customers/2'];
        yield 'an encoded separator' => ['/api%2Fadmin/customers/2', '/api/admin/customers/2'];
        yield 'an encoded first segment' => ['/%61pi/front/customer_titles', '/api/front/customer_titles'];
        yield 'decoded exactly once, as the router does' => ['/api/%2561dmin', '/api/%61dmin'];
    }

    #[DataProvider('spellings')]
    public function testThePathIsReadTheWayTheRouterReadsIt(string $requested, string $expected): void
    {
        self::assertSame($expected, RequestPath::decoded(Request::create($requested)));
    }

    /**
     * @return iterable<string, array{0: string, 1: bool}>
     */
    public static function backOfficePaths(): iterable
    {
        yield 'the home of the back office' => ['/admin', true];
        yield 'its home with a slash' => ['/admin/', true];
        yield 'its home with a query' => ['/admin?lang=fr', true];
        yield 'a page' => ['/admin/catalog/products', true];
        yield 'an encoded letter' => ['/%61dmin/catalog', true];
        yield 'an encoded separator' => ['/admin%2Fcatalog', true];
        yield 'the home of the shop' => ['/', false];
        yield 'a page whose name starts with admin' => ['/administrative-fees.html', false];
        yield 'a page further down whose name starts with admin' => ['/services/administrative-fees.html', false];
        yield 'a folder named admin past the first segment' => ['/news/admin/tips.html', false];
        yield 'admin in the query only' => ['/contact?back=/admin/home', false];
        yield 'the admin api, which is not a page' => ['/api/admin/products', false];
    }

    #[DataProvider('backOfficePaths')]
    public function testOnlyThePagesUnderAdminAreTheBackOffice(string $requested, bool $expected): void
    {
        self::assertSame($expected, RequestPath::isBackOffice(Request::create($requested)));
    }

    public function testTheBackOfficeOfAShopInstalledInASubFolderIsRecognised(): void
    {
        self::assertTrue(RequestPath::isBackOffice($this->requestInSubFolder('/admin-shop/admin/home')));
        self::assertTrue(RequestPath::isBackOffice($this->requestInSubFolder('/admin-shop/index.php/admin/home')));
        self::assertFalse(RequestPath::isBackOffice($this->requestInSubFolder('/admin-shop/contact')));
    }

    private function requestInSubFolder(string $uri): Request
    {
        return Request::create($uri, server: [
            'SCRIPT_FILENAME' => '/var/www/html/admin-shop/index.php',
            'SCRIPT_NAME' => '/admin-shop/index.php',
            'PHP_SELF' => '/admin-shop/index.php',
        ]);
    }
}
