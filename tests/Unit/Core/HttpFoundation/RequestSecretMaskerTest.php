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
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Thelia\Core\HttpFoundation\Request;
use Thelia\Core\HttpFoundation\RequestSecretMasker;

final class RequestSecretMaskerTest extends TestCase
{
    private const string FORM = 'application/x-www-form-urlencoded';

    #[DataProvider('bodies')]
    public function testTheSecretsOfABodyAreMaskedAndTheRestIsKept(string $contentType, string $body, string $expected): void
    {
        $masked = RequestSecretMasker::mask($this->written('/admin/save', $contentType, $body));

        self::assertSame($expected, explode("\r\n\r\n", $masked, 2)[1]);
        self::assertSame($masked, RequestSecretMasker::mask($masked), 'Masked twice, it stays the same.');
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function bodies(): iterable
    {
        yield 'a password of a form' => [
            self::FORM,
            'thelia_administrator_create%5Blogin%5D=jane&thelia_administrator_create%5Bpassword%5D=S3cret%26&thelia_administrator_create%5B_token%5D=abc',
            'thelia_administrator_create%5Blogin%5D=jane&thelia_administrator_create%5Bpassword%5D=***&thelia_administrator_create%5B_token%5D=***',
        ];
        yield 'a password asked twice' => [self::FORM, 'f[password][first]=a&f[password][second]=a&f[city]=Lyon', 'f[password][first]=***&f[password][second]=***&f[city]=Lyon'];
        yield 'keys of a provider' => [self::FORM, 'provider=mistral&api_key=k&apiKey=k&privateKey=k&client-secret=k&keyword=shoes', 'provider=mistral&api_key=***&apiKey=***&privateKey=***&client-secret=***&keyword=shoes'];
        yield 'an empty password' => [self::FORM, 'password=&login=jane', 'password=&login=jane'];
        yield 'a setting named after a secret' => [self::FORM, 'c[name]=stripe_api_key&c[value]=sk&d[name]=store_name&d[value]=Shop', 'c[name]=stripe_api_key&c[value]=***&d[name]=store_name&d[value]=Shop'];
        yield 'an object in a field' => [self::FORM, 'data='.urlencode('{"props":{"password":"a","city":"Lyon"}}'), 'data='.urlencode('{"props":{"password":"***","city":"Lyon"}}')];
        yield 'JSON' => ['application/json', '{"login":"jane","password":"a","nested":[{"refresh_token":"b","city":"Lyon"}]}', '{"login":"jane","password":"***","nested":[{"refresh_token":"***","city":"Lyon"}]}'];
        yield 'a secret setting in JSON' => ['application/merge-patch+json', '{"name":"account","value":"a","secret":true}', '{"name":"account","value":"***","secret":true}'];
        yield 'JSON cut short' => ['application/json', '{"password":"a', '[body not kept]'];
        yield 'several parts' => ['multipart/form-data; boundary=x', "--x\r\nContent-Disposition: form-data; name=\"password\"\r\n\r\na\r\n--x--", '[body not kept]'];
        yield 'text' => ['text/plain', 'nothing to hide', 'nothing to hide'];
    }

    #[TestWith(['/api/admin/configs/12', 'application/merge-patch+json', '{"value":"sk_live"}', '{"value":"***"}'], 'a setting changed through the API')]
    #[TestWith(['/admin/configuration/variables/update-values', self::FORM, 'variable%5B12%5D=sk_live&variable%5B13%5D=&page=2', 'variable%5B12%5D=***&variable%5B13%5D=&page=2'], 'the settings of the list')]
    #[TestWith(['/api/admin/products/12', 'application/merge-patch+json', '{"value":"red"}', '{"value":"red"}'], 'a value that is no setting')]
    public function testTheValueOfASettingKnownByItsIdOnlyIsMasked(string $address, string $contentType, string $body, string $expected): void
    {
        self::assertSame($expected, explode("\r\n\r\n", RequestSecretMasker::mask($this->written($address, $contentType, $body)), 2)[1]);
    }

    public function testTheSecretsOfTheAddressAndOfTheHeadersAreMasked(): void
    {
        $request = Request::create('https://shop.test/admin/password-create/abc.def?token=t0ken&page=2', 'GET', server: [
            'HTTP_REFERER' => 'https://shop.test/admin/password-create/abc.def?api_key=k3y&page=3',
            'HTTP_X_API_KEY' => 'k3y',
        ]);

        $masked = RequestSecretMasker::mask($request->toString());

        self::assertStringStartsWith('GET /admin/password-create/***?token=***&page=2 HTTP/1.1', str_replace('page=2&token=***', 'token=***&page=2', $masked));
        self::assertStringContainsString('page=3', $masked);

        foreach (['abc.def', 't0ken', 'k3y'] as $secret) {
            self::assertStringNotContainsString($secret, $masked);
        }
    }

    public function testARequestWithoutASecretIsKeptAsItIs(): void
    {
        $written = $this->written('/admin/products?page=2&order=title', self::FORM, 'product%5Btitle%5D=A+shirt&visible=1');

        self::assertSame($written, RequestSecretMasker::mask($written));
    }

    private function written(string $uri, string $contentType, string $body): string
    {
        return Request::create($uri, 'POST', server: ['CONTENT_TYPE' => $contentType], content: $body)->toString();
    }
}
