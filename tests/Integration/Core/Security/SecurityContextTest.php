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

namespace Thelia\Tests\Integration\Core\Security;

use Thelia\Core\HttpFoundation\Session\Session;
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\CredentialMark;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Core\Security\SecurityContext;
use Thelia\Model\Admin;
use Thelia\Model\AdminQuery;
use Thelia\Model\ProfileResource;
use Thelia\Model\ResourceQuery;
use Thelia\Test\IntegrationTestCase;

final class SecurityContextTest extends IntegrationTestCase
{
    private SecurityContext $securityContext;

    protected function setUp(): void
    {
        parent::setUp();
        $this->securityContext = $this->getService(SecurityContext::class);
    }

    public function testNoUserLoggedInByDefault(): void
    {
        self::assertFalse($this->securityContext->hasAdminUser());
        self::assertFalse($this->securityContext->hasCustomerUser());
        self::assertFalse($this->securityContext->hasLoggedInUser());
    }

    public function testSetAndClearAdminUser(): void
    {
        $admin = $this->createFixtureFactory()->admin();
        $this->securityContext->setAdminUser($admin);

        self::assertTrue($this->securityContext->hasAdminUser());
        self::assertTrue($this->securityContext->hasLoggedInUser());
        self::assertInstanceOf(Admin::class, $this->securityContext->getAdminUser());

        $this->securityContext->clearAdminUser();
        self::assertFalse($this->securityContext->hasAdminUser());
    }

    public function testSetAndClearCustomerUser(): void
    {
        $factory = $this->createFixtureFactory();
        $customer = $factory->customer($factory->customerTitle());
        $this->securityContext->setCustomerUser($customer);

        self::assertTrue($this->securityContext->hasCustomerUser());
        self::assertTrue($this->securityContext->hasLoggedInUser());

        $this->securityContext->clearCustomerUser();
        self::assertFalse($this->securityContext->hasCustomerUser());
    }

    public function testHasRequiredRoleMatchesAdminRole(): void
    {
        $admin = $this->createFixtureFactory()->admin();

        self::assertTrue(
            $this->securityContext->hasRequiredRole($admin, ['ADMIN']),
        );
        self::assertFalse(
            $this->securityContext->hasRequiredRole($admin, ['SUPERADMIN_ONLY']),
        );
    }

    public function testCheckRoleFindsAdminOrCustomer(): void
    {
        $admin = $this->createFixtureFactory()->admin();
        $this->securityContext->setAdminUser($admin);

        $found = $this->securityContext->checkRole(['ADMIN']);
        self::assertNotNull($found);
        self::assertSame($admin->getLogin(), $found->getUsername());

        $this->securityContext->clearAdminUser();
        $notFound = $this->securityContext->checkRole(['ADMIN']);
        self::assertNull($notFound);
    }

    public function testDeletedAdminNoLongerHasAValidSession(): void
    {
        $admin = $this->createFixtureFactory()->admin();
        $this->securityContext->setAdminUser($admin);

        self::assertTrue($this->securityContext->hasAdminUser());

        $admin->delete();

        // Simulate the next request: the session admin is unserialized afresh,
        // exactly as the session storage does between two requests.
        $this->reloadSessionAdminUser();

        self::assertNull($this->securityContext->getAdminUser());
        self::assertFalse($this->securityContext->hasAdminUser());
    }

    public function testSessionAdminProfileIsRefreshedFromTheDatabase(): void
    {
        $factory = $this->createFixtureFactory();
        $profile = $factory->profile();
        $admin = $factory->admin();
        $this->securityContext->setAdminUser($admin);

        // Demote the admin (superadministrator -> restricted profile) while
        // the session still holds the old serialized object.
        $staleSerializedAdmin = serialize($admin);
        $admin->setProfileId($profile->getId());
        $admin->save();

        $this->getSession()->setAdminUser(unserialize($staleSerializedAdmin));

        $freshAdmin = $this->securityContext->getAdminUser();

        self::assertInstanceOf(Admin::class, $freshAdmin);
        self::assertSame($profile->getId(), $freshAdmin->getProfileId());
    }

    /**
     * The password checked at the sign-in may be a former one by the time the session is
     * written, and the same user is set again on every request of the back office: neither
     * may give the session the mark of a password nobody typed in it.
     */
    public function testTheSessionKeepsTheMarkOfThePasswordTypedAtTheSignIn(): void
    {
        $admin = $this->createFixtureFactory()->admin(['password' => 'typed at the sign-in']);
        $typed = CredentialMark::of($admin);
        AdminQuery::create()->filterById($admin->getId())->update(['Password' => 'changed meanwhile']);

        $this->securityContext->setAdminUser($admin);
        self::assertSame('', $admin->getPassword(), 'The session keeps no password.');
        self::assertSame([$admin->getId() => $typed], $this->getSession()->get(Session::ADMIN_CREDENTIAL));

        $this->getSession()->setAdminUser(AdminQuery::create()->findPk($admin->getId()));
        self::assertSame([$admin->getId() => $typed], $this->getSession()->get(Session::ADMIN_CREDENTIAL));

        $this->securityContext->clearAdminUser();
        self::assertFalse($this->getSession()->has(Session::ADMIN_CREDENTIAL));
    }

    private function getSession(): Session
    {
        $session = self::getContainer()->get('request_stack')->getMainRequest()->getSession();
        self::assertInstanceOf(Session::class, $session);

        return $session;
    }

    private function reloadSessionAdminUser(): void
    {
        $session = $this->getSession();
        $staleAdmin = unserialize(serialize($session->getAdminUser()));
        self::assertInstanceOf(Admin::class, $staleAdmin);

        $session->setAdminUser($staleAdmin);
    }

    public function testGetPermissionsSkipsOrphanPermissionRows(): void
    {
        $factory = $this->createFixtureFactory();
        $profile = $factory->profile();
        $admin = $factory->admin();
        $admin->setProfileId($profile->getId());
        $admin->save();

        $resource = ResourceQuery::create()->findOneByCode(AdminResources::HOME);
        $profileResource = new ProfileResource();
        $profileResource
            ->setProfileId($profile->getId())
            ->setResourceId($resource->getId())
            ->setAccess(8)
            ->save();

        // Databases migrated from Thelia 2 can hold permission rows whose
        // module or resource no longer exists (no FK cascade back then).
        $connection = $this->getPropelConnection();
        $connection->exec('SET FOREIGN_KEY_CHECKS=0');
        $connection->exec(\sprintf(
            'INSERT INTO profile_module (profile_id, module_id, access) VALUES (%d, 999999, 0)',
            $profile->getId(),
        ));
        $connection->exec(\sprintf(
            'INSERT INTO profile_resource (profile_id, resource_id, access) VALUES (%d, 999999, 0)',
            $profile->getId(),
        ));
        $connection->exec('SET FOREIGN_KEY_CHECKS=1');

        $permissions = $admin->getPermissions();

        self::assertIsArray($permissions);
        self::assertArrayHasKey(AdminResources::HOME, $permissions);
        self::assertTrue($permissions[AdminResources::HOME]->can(AccessManager::VIEW));
        self::assertArrayNotHasKey('module', $permissions);
        self::assertArrayNotHasKey('', $permissions);
    }
}
