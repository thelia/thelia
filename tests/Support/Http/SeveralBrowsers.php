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

namespace Thelia\Tests\Support\Http;

use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Crawler;
use Thelia\Test\RowsKeptInMemory;

/**
 * Several browsers on the same shop, for a {@see \Thelia\Test\WebIntegrationTestCase}: each
 * has its own cookies, and each request reads the database as a process of its own would.
 */
trait SeveralBrowsers
{
    private function newBrowser(): KernelBrowser
    {
        $browser = static::$kernel->getContainer()->get('test.client');
        self::assertInstanceOf(KernelBrowser::class, $browser);
        $browser->disableReboot();

        return $browser;
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private function ask(KernelBrowser $browser, string $method, string $uri, array $parameters = []): Crawler
    {
        RowsKeptInMemory::forget();

        return $browser->request($method, $uri, $parameters);
    }

    /**
     * Opens the page and sends the form that carries this name, with its own hidden fields.
     *
     * @param array<string, string> $fields
     */
    private function sendForm(KernelBrowser $browser, string $page, string $name, array $fields): void
    {
        $form = $this->ask($browser, 'GET', $page)->filter('form')
            ->reduce(static fn (Crawler $form): bool => $form->filter('[name^="'.$name.'["]')->count() > 0);
        self::assertGreaterThan(0, $form->count(), \sprintf('"%s" must show the form "%s".', $page, $name));

        $values = $form->first()->form();

        foreach ($fields as $field => $value) {
            $values[$name.'['.$field.']'] = $value;
        }

        RowsKeptInMemory::forget();
        $browser->submit($values);
    }

    /**
     * A browser that holds this one cookie of the other browser, and nothing else.
     */
    private function browserWithOnly(KernelBrowser $other, string $cookieName): KernelBrowser
    {
        $cookie = $other->getCookieJar()->get($cookieName);
        self::assertNotNull($cookie, \sprintf('The browser must hold the cookie "%s".', $cookieName));

        $browser = $this->newBrowser();
        $browser->getCookieJar()->set($cookie);

        return $browser;
    }
}
