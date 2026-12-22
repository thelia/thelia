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
use Thelia\Core\Event\IsAdminEnvEvent;
use Thelia\Core\HttpFoundation\Request;
use Thelia\Core\Template\TheliaTemplateHelper;
use Thelia\Domain\Module\Composer\ComposerHelper;

/**
 * The language and the listeners of a request follow IsAdminEnvEvent, its template follows
 * TheliaTemplateHelper::isAdmin(): both have to tell a back-office page the same way.
 */
final class BackOfficeRequestDetectionTest extends TestCase
{
    /**
     * @return iterable<string, array{0: string, 1: bool, 2: bool}>
     */
    public static function requests(): iterable
    {
        yield 'the home of the back office' => ['/admin', true, true];
        yield 'a page of the back office' => ['/admin/catalog', true, true];
        yield 'an encoded page of the back office' => ['/%61dmin/catalog', true, true];
        yield 'a front page whose name starts with admin' => ['/administrative-fees.html', false, false];
        yield 'a front page with admin further along' => ['/news/admin/tips.html', false, false];
        // No session on the api, so no IsAdminEnvEvent: only the template matters there.
        yield 'the admin api' => ['/api/admin/products', false, true];
        yield 'the front api' => ['/api/front/products', false, false];
    }

    #[DataProvider('requests')]
    public function testTheEventAndTheTemplateTellTheBackOffice(string $uri, bool $isAdminEnv, bool $hasAdminTemplate): void
    {
        $request = Request::create($uri);
        $helper = new TheliaTemplateHelper(sys_get_temp_dir(), $this->createStub(ComposerHelper::class), 'test');

        self::assertSame($isAdminEnv, (new IsAdminEnvEvent($request))->isAdminEnv());
        self::assertSame($hasAdminTemplate, $helper->isAdmin($request));
    }

    public function testNoRequestIsNotTheBackOffice(): void
    {
        $helper = new TheliaTemplateHelper(sys_get_temp_dir(), $this->createStub(ComposerHelper::class), 'test');

        self::assertFalse($helper->isAdmin(null));
    }
}
