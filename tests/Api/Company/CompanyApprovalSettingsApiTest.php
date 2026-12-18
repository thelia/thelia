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

namespace Thelia\Tests\Api\Company;

use Thelia\Domain\Company\CompanyRoleCode;
use Thelia\Domain\Company\DTO\CompanyData;
use Thelia\Domain\Company\Service\CompanyMembershipReader;
use Thelia\Domain\OrderApproval\Rule\AlwaysApproveRule;
use Thelia\Domain\OrderApproval\Rule\CompanyThresholdRule;
use Thelia\Domain\OrderApproval\Rule\OrderApprovalContext;
use Thelia\Model\Cart;
use Thelia\Model\CompanyCustomerQuery;
use Thelia\Model\CompanyQuery;
use Thelia\Model\Customer;

/**
 * The two settings the order approval rules read, the threshold of a company and the
 * "always approve" flag of a buyer, as the administration writes them and as a buyer cannot.
 */
final class CompanyApprovalSettingsApiTest extends CompanyApiTestCase
{
    public function testAPatchStoresTheThresholdAndTheRuleThenAsksForApprovalAboveIt(): void
    {
        $token = $this->authenticateAsAdmin();
        $company = $this->company();
        $buyer = $this->buyerOf($company);
        $url = '/api/admin/companies/'.$company->getId();
        self::assertNull($this->triggerOf(CompanyThresholdRule::CODE, $buyer, '1000.010000'), 'No threshold yet; the membership is now read and kept.');

        $response = $this->jsonRequest('PATCH', $url, ['approvalThreshold' => '1000'], $token, 'merge-patch+json');

        self::assertJsonResponseSuccessful($response);
        self::assertSame(0, bccomp('1000', (string) $this->body($response)['approvalThreshold'], 6));
        self::assertSame(0, bccomp('1000', (string) CompanyQuery::create()->findPk($company->getId())?->getApprovalThreshold(), 6));
        self::assertNotNull($this->triggerOf(CompanyThresholdRule::CODE, $buyer, '1000.010000'), 'An order above the threshold waits for an approver.');
        self::assertNull($this->triggerOf(CompanyThresholdRule::CODE, $buyer, '1000.000000'), 'Reaching the threshold is not going over it.');
    }

    public function testAThresholdOfZeroApprovesEveryOrderAndAnEmptyOneRemovesTheThreshold(): void
    {
        $token = $this->authenticateAsAdmin();
        $company = $this->company();
        $buyer = $this->buyerOf($company);
        $url = '/api/admin/companies/'.$company->getId();
        self::assertNull($this->triggerOf(CompanyThresholdRule::CODE, $buyer, '0.010000'));

        $this->jsonRequest('PATCH', $url, ['approvalThreshold' => '0'], $token, 'merge-patch+json');

        self::assertNotNull(CompanyQuery::create()->findPk($company->getId())?->getApprovalThreshold(), 'Zero is a threshold, not the absence of one.');
        self::assertSame(0, bccomp('0', (string) CompanyQuery::create()->findPk($company->getId())?->getApprovalThreshold(), 6));
        self::assertNotNull($this->triggerOf(CompanyThresholdRule::CODE, $buyer, '0.010000'));

        $cleared = $this->jsonRequest('PATCH', $url, ['approvalThreshold' => null], $token, 'merge-patch+json');

        self::assertJsonResponseSuccessful($cleared);
        self::assertNull(CompanyQuery::create()->findPk($company->getId())?->getApprovalThreshold());
        self::assertNull($this->triggerOf(CompanyThresholdRule::CODE, $buyer, '999999.000000'), 'No threshold, no rule.');
    }

    public function testANegativeOrMalformedThresholdIsRefusedAndTheStoredOneStays(): void
    {
        $token = $this->authenticateAsAdmin();
        $company = $this->company();
        $url = '/api/admin/companies/'.$company->getId();
        $this->jsonRequest('PATCH', $url, ['approvalThreshold' => '250'], $token, 'merge-patch+json');

        foreach (['-1', 'abc', '1.1234567'] as $refused) {
            $response = $this->jsonRequest('PATCH', $url, ['approvalThreshold' => $refused], $token, 'merge-patch+json');

            self::assertSame(422, $response->getStatusCode(), $refused.' '.$response->getContent());
        }

        self::assertSame(0, bccomp('250', (string) CompanyQuery::create()->findPk($company->getId())?->getApprovalThreshold(), 6));
    }

    public function testAPatchOfOtherDetailsKeepsTheThreshold(): void
    {
        $token = $this->authenticateAsAdmin();
        $company = $this->company();
        $url = '/api/admin/companies/'.$company->getId();
        $this->jsonRequest('PATCH', $url, ['approvalThreshold' => '250'], $token, 'merge-patch+json');

        $this->jsonRequest('PATCH', $url, ['name' => 'Renamed'], $token, 'merge-patch+json');

        self::assertSame(0, bccomp('250', (string) CompanyQuery::create()->findPk($company->getId())?->getApprovalThreshold(), 6));
    }

    public function testAPatchStoresTheAlwaysApproveFlagAndTheRuleReactsToIt(): void
    {
        $token = $this->authenticateAsAdmin();
        $company = $this->company();
        $this->buyerOf($company, CompanyRoleCode::ADMINISTRATOR);
        $buyer = $this->buyerOf($company);
        $link = CompanyCustomerQuery::create()->findOneByCustomerId($buyer->getId());
        $url = '/api/admin/company_customers/'.$link->getId();

        self::assertNull($this->triggerOf(AlwaysApproveRule::CODE, $buyer, '1.000000'));

        $response = $this->jsonRequest('PATCH', $url, ['approvalAlways' => true], $token, 'merge-patch+json');

        self::assertJsonResponseSuccessful($response);
        self::assertTrue($this->body($response)['approvalAlways']);
        self::assertSame(1, (int) CompanyCustomerQuery::create()->findPk($link->getId())?->getApprovalAlways());
        self::assertNotNull($this->triggerOf(AlwaysApproveRule::CODE, $buyer, '1.000000'));

        $this->jsonRequest('PATCH', $url, ['orderLimit' => '100'], $token, 'merge-patch+json');
        self::assertSame(1, (int) CompanyCustomerQuery::create()->findPk($link->getId())?->getApprovalAlways(), 'What a patch leaves out keeps its value.');

        $this->jsonRequest('PATCH', $url, ['approvalAlways' => false], $token, 'merge-patch+json');
        self::assertSame(0, (int) CompanyCustomerQuery::create()->findPk($link->getId())?->getApprovalAlways());
        self::assertNull($this->triggerOf(AlwaysApproveRule::CODE, $buyer, '1.000000'));
    }

    public function testABuyerWhoManagesTheCompanyNeitherReadsNorWritesTheApprovalSettings(): void
    {
        $company = $this->company();
        $company->setApprovalThreshold('500')->save($this->getPropelConnection());
        $administrator = $this->buyerOf($company, CompanyRoleCode::ADMINISTRATOR);
        $colleague = $this->buyerOf($company);
        $link = CompanyCustomerQuery::create()->findOneByCustomerId($colleague->getId());
        $token = $this->token($administrator);

        $companyRead = $this->jsonRequest('GET', '/api/front/account/company', token: $token);
        self::assertArrayNotHasKey('approvalThreshold', $this->body($companyRead));

        $renamed = $this->jsonRequest('PATCH', '/api/front/account/company', ['name' => 'Renamed', 'approvalThreshold' => '0'], $token, 'merge-patch+json');
        self::assertJsonResponseSuccessful($renamed);
        self::assertSame('Renamed', CompanyQuery::create()->findPk($company->getId())?->getName());
        self::assertSame(0, bccomp('500', (string) CompanyQuery::create()->findPk($company->getId())?->getApprovalThreshold(), 6), 'Editing the company keeps the threshold the buyer cannot send.');

        $colleagueRead = $this->jsonRequest('GET', '/api/front/account/company/customers/'.$link->getId(), token: $token);
        self::assertArrayNotHasKey('approvalAlways', $this->body($colleagueRead));

        $this->jsonRequest('PATCH', '/api/front/account/company/customers/'.$link->getId(), ['approvalAlways' => true, 'orderLimit' => '100'], $token, 'merge-patch+json');
        $stored = CompanyCustomerQuery::create()->findPk($link->getId());
        self::assertSame(0, (int) $stored?->getApprovalAlways(), 'A buyer cannot make the orders of a colleague wait for approval.');
        self::assertSame(0, bccomp('100', (string) $stored?->getOrderLimit(), 6), 'The limits are still theirs to change.');
    }

    public function testAMembershipAlreadyReadInTheRequestSeesANewThresholdWithoutBeingEmptiedByHand(): void
    {
        $company = $this->company();
        $buyer = $this->buyerOf($company);
        self::assertNull($this->triggerOf(CompanyThresholdRule::CODE, $buyer, '600.000000'));

        $this->facade->update($company, new CompanyData(name: 'Acme', approvalThreshold: '500'));

        self::assertNotNull($this->triggerOf(CompanyThresholdRule::CODE, $buyer, '600.000000'), 'The company write drops the memberships it changed.');
    }

    public function testAMembershipAlreadyReadInTheRequestSeesANewAlwaysApproveFlagWithoutBeingEmptiedByHand(): void
    {
        $company = $this->company();
        $buyer = $this->buyerOf($company);
        self::assertNull($this->triggerOf(AlwaysApproveRule::CODE, $buyer, '1.000000'));

        $this->facade->changeApprovalAlways($buyer, true);

        self::assertNotNull($this->triggerOf(AlwaysApproveRule::CODE, $buyer, '1.000000'), 'The buyer write drops the membership it changed.');
    }

    private function triggerOf(string $code, Customer $buyer, string $total): ?object
    {
        // The reader is not emptied by hand: what a write forgets is what the next read must see.
        $membership = $this->getService(CompanyMembershipReader::class)->membershipOf($buyer);
        self::assertNotNull($membership);
        $context = new OrderApprovalContext(new Cart(), $membership, $total, static fn (): string => '0.000000');
        $rule = CompanyThresholdRule::CODE === $code ? new CompanyThresholdRule() : new AlwaysApproveRule();

        return $rule->evaluate($context);
    }
}
