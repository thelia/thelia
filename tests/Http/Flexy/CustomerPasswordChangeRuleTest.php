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

namespace Thelia\Tests\Http\Flexy;

use Thelia\Model\Customer;
use Thelia\Model\CustomerQuery;
use Thelia\Model\Map\CustomerTableMap;
use Thelia\Test\FixtureFactory;
use Thelia\Test\WebIntegrationTestCase;

/**
 * The account page holds a password change to the same rule as every other place a
 * customer chooses a password.
 */
final class CustomerPasswordChangeRuleTest extends WebIntegrationTestCase
{
    private const CURRENT_PASSWORD = 'The-current-password-1';

    private const FORM = 'thelia_customer_password_update';

    public function testAFourCharacterPasswordIsRefused(): void
    {
        $customer = $this->signedInCustomer();

        $this->changePasswordTo('abcd');

        self::assertTrue($this->reload($customer)->checkPassword(self::CURRENT_PASSWORD), 'The password is unchanged.');
    }

    public function testAPasswordMeetingEveryCriterionIsAccepted(): void
    {
        $customer = $this->signedInCustomer();

        $this->changePasswordTo('Sécurisé-2026');

        self::assertTrue($this->reload($customer)->checkPassword('Sécurisé-2026'));
    }

    private function signedInCustomer(): Customer
    {
        $factory = new FixtureFactory($this->getPropelConnection());
        $customer = $factory->customer($factory->customerTitle(), ['password' => self::CURRENT_PASSWORD]);

        $form = $this->client->request('GET', '/customer/login')->filter('form[name="thelia_customer_login"]')->form();
        $form['thelia_customer_login[email]'] = (string) $customer->getEmail();
        $form['thelia_customer_login[password]'] = self::CURRENT_PASSWORD;
        $form['thelia_customer_login[account]'] = '1';
        $this->client->submit($form);

        return $customer;
    }

    private function changePasswordTo(string $password): void
    {
        $form = $this->client->request('GET', '/account')->filter('form[name="'.self::FORM.'"]')->form();
        $form[self::FORM.'[password_old]'] = self::CURRENT_PASSWORD;
        $form[self::FORM.'[password]'] = $password;
        $form[self::FORM.'[password_confirm]'] = $password;
        // Signing in erased the hash on the pooled model, which the form reads the current password from.
        CustomerTableMap::clearInstancePool();
        $this->client->submit($form);
    }

    private function reload(Customer $customer): Customer
    {
        CustomerTableMap::clearInstancePool();

        return CustomerQuery::create()->findPk($customer->getId());
    }
}
