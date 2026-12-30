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

use FlexyBundle\Event\CheckoutEvents;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\UX\TwigComponent\Test\InteractsWithTwigComponents;
use Thelia\Core\HttpFoundation\Request;
use Thelia\Core\HttpFoundation\Session\Session;
use Thelia\Core\Translation\Translator;
use Thelia\Domain\Company\CompanyRoleCode;
use Thelia\Domain\Company\Exception\CompanyBillingAddressProtectedException;
use Thelia\Model\AddressQuery;
use Thelia\Model\CompanyQuery;
use Thelia\Model\CountryQuery;
use Thelia\Model\Map\AddressTableMap;

/**
 * The address book of a buyer: the addresses of the company are a group of their own, changed
 * only by their creator and by the buyers whose role manages them, and any buyer shares what they
 * created. A customer who belongs to no company has the address book they always had.
 */
final class CompanyAddressBookTest extends CompanyAccountTestCase
{
    use InteractsWithTwigComponents;

    public function testAColleagueSeesTheSharedAddressInTheCompanyGroupAndNeverThePersonalOnes(): void
    {
        $company = $this->company();
        $creator = $this->buyer($company);
        $colleague = $this->buyer($company);
        $warehouse = $this->sharedAddress($creator, $company, 'Warehouse');
        $home = $this->sharedAddress($creator, null, 'Cellar');
        $mine = $this->sharedAddress($colleague, null, 'Mine');
        $this->signInAs($colleague);

        $page = $this->get('/account/addresses');

        self::assertSame(200, $this->statusCode());
        $text = $page->filter('body')->text();
        self::assertStringContainsString('Warehouse', $text);
        self::assertStringContainsString('Mine', $text);
        self::assertStringNotContainsString('Cellar', $text);
        self::assertCount(1, $page->filter('[data-testid="company-addresses"]'));
        self::assertCount(1, $page->filter('[data-testid="address-shared"]'));
        self::assertCount(0, $page->filter('a[href="/account/address/'.$warehouse->getId().'"]'), 'The colleague cannot modify the shared address.');
        self::assertCount(1, $page->filter('a[href="/account/address/'.$mine->getId().'"]'));
        self::assertNotNull($home->getId());
    }

    public function testTheEditPageOfASharedAddressIsForItsCreatorAndTheAdministratorOnly(): void
    {
        $first = $this->company('Acme');
        $second = $this->company('Globex');
        $creator = $this->buyer($first);
        $colleague = $this->buyer($first);
        $admin = $this->buyer($first, CompanyRoleCode::ADMINISTRATOR);
        $stranger = $this->buyer($second, CompanyRoleCode::ADMINISTRATOR);
        $warehouse = $this->sharedAddress($creator, $first, 'Warehouse');
        $path = '/account/address/'.$warehouse->getId();

        foreach ([[$creator, 200], [$admin, 200], [$colleague, 404], [$stranger, 404]] as [$who, $expected]) {
            $this->signInAs($who);
            $this->get($path);

            self::assertSame($expected, $this->statusCode(), $who->getEmail().' on '.$path);
        }
    }

    public function testAColleagueCannotDeleteNorMakeDefaultTheSharedAddressButTheAdministratorDeletesIt(): void
    {
        $company = $this->company();
        $creator = $this->buyer($company);
        $colleague = $this->buyer($company);
        $admin = $this->buyer($company, CompanyRoleCode::ADMINISTRATOR);
        $warehouse = $this->sharedAddress($creator, $company, 'Warehouse');
        $this->sharedAddress($colleague, null, 'Mine');

        $this->signInAs($colleague);
        $token = $this->tokenOf($this->get('/account/addresses'));
        $this->client->request('POST', '/account/address/delete/'.$warehouse->getId(), ['_token' => $token]);
        self::assertResponseRedirects('/account/addresses?error=1');
        $this->client->request('POST', '/account/address/default/'.$warehouse->getId(), ['_token' => $token]);
        self::assertResponseRedirects('/account/addresses?error=1');
        self::assertNotNull(AddressQuery::create()->findPk($warehouse->getId()));

        $this->signInAs($admin);
        $token = $this->tokenOf($this->get('/account/addresses'));
        $this->client->request('POST', '/account/address/delete/'.$warehouse->getId(), ['_token' => $token]);
        self::assertResponseRedirects('/account/addresses?delete_success=1');
        self::assertNull(AddressQuery::create()->findPk($warehouse->getId()));
    }

    public function testTheAdministratorIsNotOfferedToDeleteTheDefaultAddressOfItsCreator(): void
    {
        $company = $this->company();
        $creator = $this->buyer($company);
        $warehouse = $this->sharedAddress($creator, $company, 'Warehouse');
        $warehouse->setIsDefault(1)->save($this->getPropelConnection());
        $this->signInAs($this->buyer($company, CompanyRoleCode::ADMINISTRATOR));

        $page = $this->get('/account/addresses');

        self::assertCount(0, $page->filter('[data-confirm="/account/address/delete/'.$warehouse->getId().'"]'));
        $this->client->request('POST', '/account/address/delete/'.$warehouse->getId(), ['_token' => $this->tokenOf($page)]);
        self::assertResponseRedirects('/account/addresses?error=1');
        self::assertNotNull(AddressQuery::create()->findPk($warehouse->getId()));
    }

    public function testTheBillingAddressOfTheCompanyIsNotOfferedToDeletionAndStaysWhenAsked(): void
    {
        $company = $this->company();
        $creator = $this->buyer($company);
        $billing = $this->sharedAddress($creator, $company, 'Headquarters');
        $warehouse = $this->sharedAddress($creator, $company, 'Warehouse');
        CompanyQuery::create()->filterById($company->getId())->update(['BillingAddressId' => $billing->getId()]);
        $this->signInAs($creator);

        $page = $this->get('/account/addresses');

        self::assertCount(1, $page->filter('[data-confirm="/account/address/delete/'.$warehouse->getId().'"]'));
        self::assertCount(0, $page->filter('[data-confirm="/account/address/delete/'.$billing->getId().'"]'), 'The company is invoiced there.');
        self::assertCount(1, $page->filter('a[href="/account/address/'.$billing->getId().'"]'), 'Its creator still modifies it.');

        $this->client->request('POST', '/account/address/delete/'.$billing->getId(), ['_token' => $this->tokenOf($page)]);
        self::assertResponseRedirects('/account/addresses?error=1');
        self::assertNotNull(AddressQuery::create()->findPk($billing->getId()));
    }

    public function testTheBillingAddressIsMovedFromTheAccountAndKeepsTheIdentityOfTheCompany(): void
    {
        $company = $this->company();
        $creator = $this->buyer($company);
        $billing = $this->sharedAddress($creator, $company, 'Headquarters');
        $billing->setCompany('Acme')->setSiret('73282932000074')->setVatNumber('FR44732829320')->save();
        $company->setSiret('73282932000074')->setVatNumber('FR44732829320')->setBillingAddressId($billing->getId())->save();
        $this->signInAs($creator);

        $page = $this->get('/account/address/'.$billing->getId());
        $name = $page->filter('input[name="flexybundle_address_edit_form[company]"]');
        self::assertSame('Acme', $name->attr('value'));
        self::assertNotNull($name->attr('disabled'), 'The company is renamed on its own page.');
        $this->submitAddress($page, 'Headquarters', true);

        $stored = AddressQuery::create()->findPk($billing->getId());
        self::assertSame('1 rue du Quai', $stored?->getAddress1());
        self::assertSame(['Acme', '73282932000074', 'FR44732829320'], [$stored->getCompany(), $stored->getSiret(), $stored->getVatNumber()]);
    }

    public function testTheIdentityOfTheCompanyIsStillShownWhenTheFormComesBackRefused(): void
    {
        $company = $this->company();
        $creator = $this->buyer($company);
        $billing = $this->sharedAddress($creator, $company, 'Headquarters');
        $billing->setCompany('Acme')->save();
        $company->setBillingAddressId($billing->getId())->save();
        $this->signInAs($creator);

        $form = $this->get('/account/address/'.$billing->getId())->filter('form[action*="/account/address/"]')->form();
        $form['flexybundle_address_edit_form[city]'] = '';
        $this->client->submit($form);
        $page = $this->client->followRedirect();

        self::assertSame('', (string) $page->filter('input[name="flexybundle_address_edit_form[city]"]')->attr('value'), 'The form comes back as it was sent.');
        self::assertSame('Acme', $page->filter('input[name="flexybundle_address_edit_form[company]"]')->attr('value'));
    }

    public function testTheRefusedFormOfACustomerWithoutCompanyComesBack(): void
    {
        $customer = $this->customer();
        $address = $this->factory->address($customer);
        $address->setIsDefault(1)->save();
        $this->signInAs($customer);

        foreach (['/account/address/'.$address->getId(), '/account/address/new'] as $path) {
            $form = $this->get($path)->filter('form[action*="/account/address/"]')->form();
            $form['flexybundle_address_edit_form[city]'] = '';
            $this->client->submit($form);
            $page = $this->client->followRedirect();

            self::assertSame(200, $this->statusCode(), $path);
            self::assertCount(1, $page->filter('input[name="flexybundle_address_edit_form[city]"]'), $path);
            self::assertCount(0, $page->filter('input[name="flexybundle_address_edit_form[share_with_company]"]'), $path);
        }
    }

    public function testTheBillingFormOfTheCheckoutSaysWhyTheCompanyIsNotRenamed(): void
    {
        $company = $this->company();
        $creator = $this->buyer($company);
        $billing = $this->sharedAddress($creator, $company, 'Headquarters');
        $billing->setCompany('Acme')->setSiret('73282932000074')->setVatNumber('FR44732829320')->setCountryId((int) CountryQuery::create()->findOneByIsoalpha2('FR')?->getId())->save();
        $company->setSiret('73282932000074')->setVatNumber('FR44732829320')->setBillingAddressId($billing->getId())->save();
        $this->signInAs($creator);

        $request = Request::create('/checkout/payment');
        $request->headers->set('Sec-Fetch-Site', 'same-origin');
        $request->setSession($this->getService(Session::class));
        $this->getService(RequestStack::class)->push($request);

        $form = $this->mountTwigComponent('Forms:Address:Base', ['addressId' => $billing->getId(), 'withCompany' => true]);
        $form->formValues['company'] = 'Other SARL';
        $form->save();

        $messages = [];

        foreach ($form->getFormView()['company']->vars['errors'] as $error) {
            $messages[] = $error->getMessage();
        }

        self::assertSame([Translator::getInstance()->trans(CompanyBillingAddressProtectedException::onIdentityChange()->getMessage())], $messages);
        AddressTableMap::clearInstancePool();
        self::assertSame('Acme', AddressQuery::create()->findPk($billing->getId())?->getCompany());
    }

    public function testTheCheckoutDoesNotDeleteTheBillingAddressOfTheCompany(): void
    {
        $company = $this->company();
        $creator = $this->buyer($company);
        $billing = $this->sharedAddress($creator, $company, 'Headquarters');
        $warehouse = $this->sharedAddress($creator, $company, 'Warehouse');
        $company->setBillingAddressId($billing->getId())->save();
        $cart = $this->factory->cart($creator);
        $this->factory->cartItem($cart, $this->factory->product($this->factory->category(), $this->factory->taxRule(['isDefault' => false]), $this->factory->currency(), ['baseQuantity' => 10]));
        $this->signInWithCart($creator, $cart);

        $page = $this->get('/checkout/delivery');
        self::assertSame(200, $this->statusCode());

        $deletion = 'button[data-live-event-param="'.CheckoutEvents::DELETE_DELIVERY_ADDRESS.'"][data-live-address-id-param="%d"]';
        $offered = $page->filter(\sprintf($deletion, $billing->getId()));
        $button = $page->filter(\sprintf($deletion, $warehouse->getId()));
        self::assertCount(1, $button);

        $component = $button->ancestors()->filter('[data-live-url-value]')->first();
        $this->client->request('POST', $component->attr('data-live-url-value').'/deleteAddress', ['data' => json_encode([
            'props' => json_decode((string) $component->attr('data-live-props-value'), true, 512, \JSON_THROW_ON_ERROR),
            'updated' => new \stdClass(),
            'args' => ['addressId' => $billing->getId()],
        ], \JSON_THROW_ON_ERROR)], [], ['HTTP_ACCEPT' => 'application/vnd.live-component+html', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);

        self::assertSame(200, $this->statusCode(), 'The refusal does not break the step.');
        self::assertNotNull(AddressQuery::create()->findPk($billing->getId()));
        self::assertCount(0, $offered, 'The company is invoiced there.');
    }

    public function testAnAddressOfAnotherCompanyIsNeverInTheBook(): void
    {
        $first = $this->company('Acme');
        $second = $this->company('Globex');
        $buyer = $this->buyer($first);
        $creatorOfSecond = $this->buyer($second);
        $this->sharedAddress($creatorOfSecond, $second, 'Depot of Globex');
        $this->signInAs($buyer);

        $page = $this->get('/account/addresses');

        self::assertStringNotContainsString('Depot of Globex', $page->filter('body')->text());
        self::assertCount(0, $page->filter('[data-testid="company-addresses"]'));
    }

    public function testAnySimpleBuyerSharesTheAddressTheyCreateAndTakesItBack(): void
    {
        $company = $this->company();
        $buyer = $this->buyer($company);
        $colleague = $this->buyer($company);
        $this->signInAs($buyer);

        $page = $this->get('/account/address/new');
        self::assertCount(1, $page->filter('input[name$="[share_with_company]"]'), 'A buyer is offered the box.');
        $this->submitAddress($page, 'Dock', true);

        $dock = AddressQuery::create()->filterByLabel('Dock')->findOne();
        self::assertNotNull($dock);
        self::assertSame((int) $company->getId(), $dock->getCompanyId());
        self::assertSame((int) $buyer->getId(), $dock->getCustomerId());

        $this->signInAs($colleague);
        self::assertStringContainsString('Dock', $this->get('/account/addresses')->filter('body')->text());

        $this->signInAs($buyer);
        $edit = $this->get('/account/address/'.$dock->getId());
        self::assertTrue($edit->filter('input[name$="[share_with_company]"]')->getNode(0)?->hasAttribute('checked'), 'The box is ticked for an address that is shared.');
        $this->submitAddress($edit, 'Dock', false);

        self::assertNull(AddressQuery::create()->findPk($dock->getId())?->getCompanyId());
    }

    public function testACustomerWithoutCompanyHasNoShareBoxAndNoGroups(): void
    {
        $customer = $this->customer();
        $this->sharedAddress($customer, null, 'Cellar');
        $this->signInAs($customer);

        $book = $this->get('/account/addresses');
        $form = $this->get('/account/address/new');

        self::assertCount(0, $book->filter('[data-testid="company-addresses"], [data-testid="personal-addresses"]'));
        self::assertCount(0, $form->filter('input[name$="[share_with_company]"]'));
    }

    private function submitAddress(Crawler $page, string $label, bool $share): void
    {
        $form = $page->filter('form[action*="/account/address/"]')->form();
        $country = CountryQuery::create()->filterByVisible(1)->findOne();
        $values = [
            'label' => $label,
            'firstname' => 'Pat',
            'lastname' => 'Buyer',
            'address1' => '1 rue du Quai',
            'zipcode' => '75001',
            'city' => 'Paris',
            'country' => (string) $country?->getId(),
        ];

        foreach ($values as $field => $value) {
            $name = 'flexybundle_address_edit_form['.$field.']';

            if ($form->has($name)) {
                $form[$name] = $value;
            }
        }

        $shareField = 'flexybundle_address_edit_form[share_with_company]';

        if ($share) {
            $form[$shareField]->tick();
        } elseif ($form->has($shareField)) {
            $form[$shareField]->untick();
        }

        $this->client->submit($form);
    }
}
