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

namespace Thelia\Tests\Api\Front;

use Thelia\Core\Event\Administrator\AdministratorUpdatePasswordEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Core\Security\RefreshToken\RefreshTokenService;
use Thelia\Model\AdminQuery;
use Thelia\Model\Customer;
use Thelia\Model\CustomerQuery;
use Thelia\Test\ApiTestCase;
use Thelia\Tests\Support\RowsKeptInMemory;

/**
 * End-to-end coverage of the JWT refresh flow on both firewalls.
 *
 *  - login responses must carry a refresh_token alongside the access token,
 *  - calling the matching /token/refresh endpoint must return a fresh pair,
 *  - the refresh token must be single-use,
 *  - refresh tokens are scoped to their firewall (admin vs customer),
 *  - a new password ends the refresh tokens obtained under the old one.
 */
final class RefreshTokenApiTest extends ApiTestCase
{
    public function testCustomerLoginReturnsRefreshToken(): void
    {
        $factory = $this->createFixtureFactory();
        $customer = $factory->customer($factory->customerTitle(), ['password' => 'password']);

        $response = $this->jsonRequest('POST', '/api/front/login', [
            'username' => $customer->getEmail(),
            'password' => 'password',
        ], format: 'json');

        self::assertSame(200, $response->getStatusCode());
        $payload = json_decode($response->getContent(), true);
        self::assertArrayHasKey('token', $payload);
        self::assertArrayHasKey('refresh_token', $payload);
        self::assertNotEmpty($payload['refresh_token']);
        self::assertSame(2_592_000, $payload['refresh_token_ttl']);
    }

    public function testCustomerCanRefreshAccessToken(): void
    {
        $factory = $this->createFixtureFactory();
        $customer = $factory->customer($factory->customerTitle(), ['password' => 'password']);

        $loginResponse = $this->jsonRequest('POST', '/api/front/login', [
            'username' => $customer->getEmail(),
            'password' => 'password',
        ], format: 'json');
        $loginPayload = json_decode($loginResponse->getContent(), true);

        $response = $this->jsonRequest('POST', '/api/front/token/refresh', [
            'refresh_token' => $loginPayload['refresh_token'],
        ], format: 'json');

        self::assertSame(200, $response->getStatusCode());
        $refreshPayload = json_decode($response->getContent(), true);
        self::assertArrayHasKey('token', $refreshPayload);
        self::assertArrayHasKey('refresh_token', $refreshPayload);
        self::assertNotSame($loginPayload['refresh_token'], $refreshPayload['refresh_token']);
    }

    public function testRefreshTokenIsSingleUse(): void
    {
        $factory = $this->createFixtureFactory();
        $customer = $factory->customer($factory->customerTitle(), ['password' => 'password']);

        $loginResponse = $this->jsonRequest('POST', '/api/front/login', [
            'username' => $customer->getEmail(),
            'password' => 'password',
        ], format: 'json');
        $refreshToken = json_decode($loginResponse->getContent(), true)['refresh_token'];

        $first = $this->jsonRequest('POST', '/api/front/token/refresh', [
            'refresh_token' => $refreshToken,
        ], format: 'json');
        self::assertSame(200, $first->getStatusCode());

        $replay = $this->jsonRequest('POST', '/api/front/token/refresh', [
            'refresh_token' => $refreshToken,
        ], format: 'json');
        self::assertSame(401, $replay->getStatusCode());
    }

    public function testRefreshFailsWithUnknownToken(): void
    {
        $response = $this->jsonRequest('POST', '/api/front/token/refresh', [
            'refresh_token' => 'this-token-does-not-exist',
        ], format: 'json');

        self::assertSame(401, $response->getStatusCode());
    }

    public function testRefreshFailsWithoutToken(): void
    {
        $response = $this->jsonRequest('POST', '/api/front/token/refresh', [], format: 'json');

        self::assertSame(400, $response->getStatusCode());
    }

    public function testCustomerRefreshTokenRejectedOnAdminEndpoint(): void
    {
        $factory = $this->createFixtureFactory();
        $customer = $factory->customer($factory->customerTitle(), ['password' => 'password']);

        $loginResponse = $this->jsonRequest('POST', '/api/front/login', [
            'username' => $customer->getEmail(),
            'password' => 'password',
        ], format: 'json');
        $refreshToken = json_decode($loginResponse->getContent(), true)['refresh_token'];

        $response = $this->jsonRequest('POST', '/api/admin/token/refresh', [
            'refresh_token' => $refreshToken,
        ], format: 'json');

        self::assertSame(401, $response->getStatusCode());
    }

    public function testAdminLoginReturnsRefreshToken(): void
    {
        $response = $this->jsonRequest('POST', '/api/admin/login', [
            'username' => 'thelia',
            'password' => 'thelia',
        ], format: 'json');

        if ($response->getStatusCode() !== 200) {
            self::markTestSkipped('No demo admin account available for refresh-token coverage.');
        }

        $payload = json_decode($response->getContent(), true);
        self::assertArrayHasKey('token', $payload);
        self::assertArrayHasKey('refresh_token', $payload);
        self::assertNotEmpty($payload['refresh_token']);
    }

    public function testANewPasswordEndsTheRefreshTokensOfTheCustomer(): void
    {
        $customer = $this->customer();
        $first = $this->refreshTokenOf('front', (string) $customer->getEmail(), 'password');
        $second = $this->refreshTokenOf('front', (string) $customer->getEmail(), 'password');

        self::assertSame(200, $this->refresh('front', $first)['status'], 'Control: accepted while the password is the same.');

        $this->reload($customer)->setPassword('Another-password-1')->save();

        self::assertSame(401, $this->refresh('front', $second)['status']);
    }

    public function testARefreshedTokenEndsWithThePasswordToo(): void
    {
        $customer = $this->customer();
        $renewed = $this->refresh('front', $this->refreshTokenOf('front', (string) $customer->getEmail(), 'password'))['refresh_token'];
        $this->reload($customer)->setPassword('Another-password-1')->save();

        self::assertSame(401, $this->refresh('front', $renewed)['status']);
    }

    public function testTheTokenObtainedWithTheNewPasswordIsAccepted(): void
    {
        $customer = $this->customer();
        $this->refreshTokenOf('front', (string) $customer->getEmail(), 'password');
        $this->reload($customer)->setPassword('Another-password-1')->save();

        $token = $this->refreshTokenOf('front', (string) $customer->getEmail(), 'Another-password-1');

        for ($use = 1; $use <= 3; ++$use) {
            $answer = $this->refresh('front', $token);
            self::assertSame(200, $answer['status'], 'Use '.$use);
            $token = $answer['refresh_token'];
        }
    }

    public function testAProfileChangeWithoutPasswordKeepsTheRefreshToken(): void
    {
        $customer = $this->customer();
        $token = $this->refreshTokenOf('front', (string) $customer->getEmail(), 'password');
        $this->reload($customer)->setFirstname('Renamed')->setPassword('')->save();

        self::assertSame(200, $this->refresh('front', $token)['status']);
    }

    public function testATokenDoesNotFollowTheAddressToAnotherAccount(): void
    {
        $customer = $this->customer();
        $email = (string) $customer->getEmail();
        $token = $this->refreshTokenOf('front', $email, 'password');

        $this->reload($customer)->setEmail('moved-'.$email)->save();
        $factory = $this->createFixtureFactory();
        $factory->customer($factory->customerTitle(), ['email' => $email]);

        self::assertSame(401, $this->refresh('front', $token)['status']);
    }

    public function testATokenIssuedBeforeTheUpdateIsRefused(): void
    {
        $customer = $this->customer();
        $token = $this->getService(RefreshTokenService::class)->issue((string) $customer->getEmail(), RefreshTokenService::SCOPE_CUSTOMER);

        self::assertSame(401, $this->refresh('front', $token)['status']);
    }

    public function testANewPasswordEndsTheRefreshTokensOfTheAdministrator(): void
    {
        $admin = $this->createFixtureFactory()->admin(['password' => 'first-password']);
        $login = (string) $admin->getLogin();
        $first = $this->refreshTokenOf('admin', $login, 'first-password');
        $second = $this->refreshTokenOf('admin', $login, 'first-password');

        self::assertSame(200, $this->refresh('admin', $first)['status'], 'Control: accepted while the password is the same.');

        // What the admin:updatePassword command and the reset link dispatch.
        RowsKeptInMemory::forget();
        $event = new AdministratorUpdatePasswordEvent(AdminQuery::create()->findPk($admin->getId()));
        $event->setPassword('second-password');
        $this->getService('event_dispatcher')->dispatch($event, TheliaEvents::ADMINISTRATOR_UPDATEPASSWORD);

        self::assertSame(401, $this->refresh('admin', $second)['status']);
        self::assertSame(200, $this->refresh('admin', $this->refreshTokenOf('admin', $login, 'second-password'))['status']);
    }

    private function customer(): Customer
    {
        $factory = $this->createFixtureFactory();

        return $factory->customer($factory->customerTitle(), ['password' => 'password']);
    }

    private function reload(Customer $customer): Customer
    {
        RowsKeptInMemory::forget();

        return CustomerQuery::create()->findPk($customer->getId());
    }

    private function refreshTokenOf(string $side, string $username, string $password): string
    {
        RowsKeptInMemory::forget();
        $response = $this->jsonRequest('POST', '/api/'.$side.'/login', ['username' => $username, 'password' => $password], format: 'json');
        self::assertSame(200, $response->getStatusCode());

        return json_decode((string) $response->getContent(), true)['refresh_token'];
    }

    /**
     * @return array{status: int, refresh_token: string|null}
     */
    private function refresh(string $side, string $token): array
    {
        RowsKeptInMemory::forget();
        $response = $this->jsonRequest('POST', '/api/'.$side.'/token/refresh', ['refresh_token' => $token], format: 'json');

        return [
            'status' => $response->getStatusCode(),
            'refresh_token' => json_decode((string) $response->getContent(), true)['refresh_token'] ?? null,
        ];
    }
}
