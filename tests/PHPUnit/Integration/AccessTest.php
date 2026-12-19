<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Tests\Integration;

use Exception;
use Piwik\Access;
use Piwik\AuthResult;
use Piwik\Common;
use Piwik\Cache;
use Piwik\Db;
use Piwik\NoAccessException;
use Piwik\Container\StaticContainer;
use Piwik\Piwik;
use Piwik\Plugins\UsersManager\API as UsersManagerAPI;
use Piwik\Request\AuthenticationToken;
use Piwik\Session\SessionAuth;
use Piwik\Site;
use Piwik\Tests\Framework\Fixture;
use Piwik\Tests\Framework\TestCase\IntegrationTestCase;
use Piwik\Version;

class TestCustomCap extends Access\Capability
{
    public const ID = 'testcustomcap';
    public function getId(): string
    {
        return self::ID;
    }
    public function getName(): string
    {
        return 'customcap';
    }
    public function getCategory(): string
    {
        return 'test';
    }
    public function getDescription(): string
    {
        return 'lorem ipsum';
    }
    public function getIncludedInRoles(): array
    {
        return array(Access\Role\Admin::ID);
    }
}

/**
 * @group Core
 * @group AccessTest
 */
class AccessTest extends IntegrationTestCase
{
    public function testGetListAccess()
    {
        $roleProvider = new Access\RolesProvider();
        $accessList = $roleProvider->getAllRoleIds();
        $shouldBe = array('view', 'write', 'admin');
        $this->assertEquals($shouldBe, $accessList);
    }

    private function getAccess()
    {
        return new Access(new Access\RolesProvider(), new Access\CapabilitiesProvider());
    }

    public function testLoadSitesIfNeededAutomaticallyAssignsCapabilityWhenIncludedInRole()
    {
        Piwik::addAction('Access.Capability.addCapabilities', function (&$cap) {
            $cap[] = new TestCustomCap();
        });
        \Piwik\Cache::flushAll();

        $idSite = Fixture::createWebsite('2010-01-03 00:00:00');
        UsersManagerAPI::getInstance()->addUser('testuser', 'testpass', 'testuser@email.com');
        UsersManagerAPI::getInstance()->setUserAccess('testuser', 'admin', $idSite);

        $this->switchUser('testuser');

        $access = Access::getInstance();
        $access->setSuperUserAccess(false);
        $this->assertEquals('admin', $access->getRoleForSite($idSite));
        $access->checkUserHasCapability($idSite, TestCustomCap::ID);
    }

    public function testLoadSitesIfNeededDoesNotAutomaticallyAssignCapabilityWhenNotIncludedInRole()
    {
        self::expectException(NoAccessException::class);

        Piwik::addAction('Access.Capability.addCapabilities', function (&$cap) {
            $cap[] = new TestCustomCap();
        });

        $idSite = Fixture::createWebsite('2010-01-03 00:00:00');
        UsersManagerAPI::getInstance()->addUser('testuser', 'testpass', 'testuser@email.com');
        UsersManagerAPI::getInstance()->setUserAccess('testuser', 'write', $idSite);

        $this->switchUser('testuser');

        $access = Access::getInstance();
        $access->setSuperUserAccess(false);
        $this->assertEquals('write', $access->getRoleForSite($idSite));

        $access->checkUserHasCapability($idSite, TestCustomCap::ID);
    }

    public function testGetTokenAuthWithEmptyAccess()
    {
        $access = $this->getAccess();
        $this->assertNull($access->getTokenAuth());
    }

    public function testGetLoginWithEmptyAccess()
    {
        $access = $this->getAccess();
        $this->assertNull($access->getLogin());
    }

    public function testHasSuperUserAccessWithEmptyAccess()
    {
        $access = $this->getAccess();
        $this->assertFalse($access->hasSuperUserAccess());
    }

    public function testHasSuperUserAccessWithSuperUserAccess()
    {
        $access = $this->getAccess();
        $access->setSuperUserAccess(true);
        $this->assertTrue($access->hasSuperUserAccess());
    }

    public function testGetLoginUserIsNotAnonymousWhenSuperUserAccess()
    {
        $access = $this->getAccess();
        $access->setSuperUserAccess(true);
        $this->assertNotEmpty($access->getLogin());
        $this->assertNotSame('anonymous', $access->getLogin());
    }

    public function testHasSuperUserAccessWithNoSuperUserAccess()
    {
        $access = $this->getAccess();
        $access->setSuperUserAccess(false);
        $this->assertFalse($access->hasSuperUserAccess());
    }

    public function testGetSitesIdWithAtLeastViewAccessWithEmptyAccess()
    {
        $access = $this->getAccess();
        $this->assertEmpty($access->getSitesIdWithAtLeastViewAccess());
    }

    public function testGetSitesIdWithAdminAccessWithEmptyAccess()
    {
        $access = $this->getAccess();
        $this->assertEmpty($access->getSitesIdWithAdminAccess());
    }

    public function testGetSitesIdWithWriteAccessWithEmptyAccess()
    {
        $access = $this->getAccess();
        $this->assertEmpty($access->getSitesIdWithWriteAccess());
    }

    public function testGetSitesIdWithViewAccessWithEmptyAccess()
    {
        $access = $this->getAccess();
        $this->assertEmpty($access->getSitesIdWithViewAccess());
    }

    public function testCheckUserHasSuperUserAccessWithEmptyAccess()
    {
        $this->expectException(\Piwik\NoAccessException::class);
        $access = $this->getAccess();
        $access->checkUserHasSuperUserAccess();
    }

    public function testCheckUserHasSuperUserAccessWithSuperUserAccess()
    {
        self::expectNotToPerformAssertions();

        $access = $this->getAccess();
        $access->setSuperUserAccess(true);
        $access->checkUserHasSuperUserAccess();
    }

    public function testCheckUserHasSomeAdminAccessWithEmptyAccess()
    {
        $this->expectException(\Piwik\NoAccessException::class);
        $access = $this->getAccess();
        $access->checkUserHasSomeAdminAccess();
    }

    public function testCheckUserHasSomeAdminAccessWithSuperUserAccess()
    {
        self::expectNotToPerformAssertions();

        $access = $this->getAccess();
        $access->setSuperUserAccess(true);
        $access->checkUserHasSomeAdminAccess();
    }

    public function testIsUserHasSomeAdminAccessWithSuperUserAccess()
    {
        self::expectNotToPerformAssertions();

        $access = $this->getAccess();
        $access->setSuperUserAccess(true);
    }

    public function testIsUserHasSomeAdminAccessWithOnlyViewAccess()
    {
        $access = $this->getAccess();
        $this->assertFalse($access->isUserHasSomeAdminAccess());
    }

    public function testCheckUserHasSomeAdminAccessWithSomeAccessFailsIfUserHasPermissionsToSitesButIsNotAuthenticated()
    {
        $this->expectException(\Piwik\NoAccessException::class);
        $mock = $this->createAccessMockWithAccessToSitesButUnauthenticated(array(2, 9));
        $mock->checkUserHasSomeAdminAccess();
    }

    public function testCheckUserHasAdminAccessFailsIfUserHasPermissionsToSitesButIsNotAuthenticated()
    {
        $this->expectException(\Piwik\NoAccessException::class);
        $mock = $this->createAccessMockWithAccessToSitesButUnauthenticated(array(2, 9));
        $mock->checkUserHasAdminAccess('2');
    }

    public function testCheckUserHasSomeViewAccessFailsIfUserHasPermissionsToSitesButIsNotAuthenticated()
    {
        $this->expectException(\Piwik\NoAccessException::class);
        $mock = $this->createAccessMockWithAccessToSitesButUnauthenticated(array(2, 9));
        $mock->checkUserHasSomeViewAccess();
    }

    public function testCheckUserHasViewAccessFailsIfUserHasPermissionsToSitesButIsNotAuthenticated()
    {
        $this->expectException(\Piwik\NoAccessException::class);
        $mock = $this->createAccessMockWithAccessToSitesButUnauthenticated(array(2, 9));
        $mock->checkUserHasViewAccess('2');
    }

    public function testCheckUserHasSomeAdminAccessWithSomeAccess()
    {
        $mock = $this->createAccessMockWithAuthenticatedUser(array('getRawSitesWithSomeViewAccess'));

        $mock->expects($this->once())
             ->method('getRawSitesWithSomeViewAccess')
             ->will($this->returnValue($this->buildAdminAccessForSiteIds(array(2, 9))));

        $mock->checkUserHasSomeAdminAccess();
    }

    public function testCheckUserHasSomeViewAccessWithEmptyAccess()
    {
        $this->expectException(\Piwik\NoAccessException::class);
        $access = $this->getAccess();
        $access->checkUserHasSomeViewAccess();
    }

    public function testCheckUserHasSomeViewAccessWithSuperUserAccess()
    {
        self::expectNotToPerformAssertions();

        $access = $this->getAccess();
        $access->setSuperUserAccess(true);
        $access->checkUserHasSomeViewAccess();
    }

    public function testCheckUserHasSomeViewAccessWithSomeAccess()
    {
        $mock = $this->createAccessMockWithAuthenticatedUser(array('getRawSitesWithSomeViewAccess'));

        $mock->expects($this->once())
            ->method('getRawSitesWithSomeViewAccess')
            ->will($this->returnValue($this->buildViewAccessForSiteIds(array(1, 2, 3, 4))));

        $mock->checkUserHasSomeViewAccess();
    }

    public function testCheckUserHasSomeWriteAccessWithSomeAccess()
    {
        $mock = $this->createAccessMockWithAuthenticatedUser(array('getRawSitesWithSomeViewAccess'));

        $mock->expects($this->once())
            ->method('getRawSitesWithSomeViewAccess')
            ->will($this->returnValue($this->buildWriteAccessForSiteIds(array(1, 2, 3, 4))));

        $mock->checkUserHasSomeWriteAccess();
    }

    public function testCheckUserHasSomeWriteAccessWithSomeAccessDoesNotHaveAccess()
    {
        $this->expectException(\Piwik\NoAccessException::class);
        $mock = $this->createAccessMockWithAuthenticatedUser(array('getRawSitesWithSomeViewAccess'));

        $mock->expects($this->once())
            ->method('getRawSitesWithSomeViewAccess')
            ->will($this->returnValue($this->buildWriteAccessForSiteIds(array())));

        $mock->checkUserHasSomeWriteAccess();
    }

    public function testCheckUserHasViewAccessWithEmptyAccessNoSiteIdsGiven()
    {
        $this->expectException(\Piwik\Http\BadRequestException::class);
        $access = $this->getAccess();
        $access->checkUserHasViewAccess(array());
    }

    public function testCheckUserHasViewAccessWithSuperUserAccess()
    {
        self::expectNotToPerformAssertions();

        $access = Access::getInstance();
        $access->setSuperUserAccess(true);
        $access->checkUserHasViewAccess(array());
    }

    public function testCheckUserHasViewAccessWithSomeAccessSuccessIdSitesAsString()
    {
        /** @var Access $mock */
        $mock = $this->createAccessMockWithAuthenticatedUser(array('getRawSitesWithSomeViewAccess'));

        $mock->expects($this->once())
            ->method('getRawSitesWithSomeViewAccess')
            ->will($this->returnValue($this->buildViewAccessForSiteIds(array(1, 2, 3, 4))));

        $mock->checkUserHasViewAccess('1,3');
    }

    public function testCheckUserHasViewAccessWithSomeAccessSuccessAllSites()
    {
        /** @var Access $mock */
        $mock = $this->createAccessMockWithAuthenticatedUser(array('getRawSitesWithSomeViewAccess'));

        $mock->expects($this->any())
            ->method('getRawSitesWithSomeViewAccess')
            ->will($this->returnValue($this->buildViewAccessForSiteIds(array(1, 2, 3, 4))));

        $mock->checkUserHasViewAccess('all');
    }

    public function testCheckUserHasViewAccessWithSomeAccessFailure()
    {
        $this->expectException(\Piwik\NoAccessException::class);
        $mock = $this->getMockBuilder('Piwik\Access')->onlyMethods(array('getSitesIdWithAtLeastViewAccess'))->getMock();

        $mock->expects($this->once())
            ->method('getSitesIdWithAtLeastViewAccess')
            ->will($this->returnValue(array(1, 2, 3, 4)));

        $mock->checkUserHasViewAccess(array(1, 5));
    }

    public function testCheckUserHasWriteAccessWithEmptyAccessNoSiteIdsGiven()
    {
        $this->expectException(\Piwik\Http\BadRequestException::class);
        $access = $this->getAccess();
        $access->checkUserHasWriteAccess(array());
    }

    public function testCheckUserHasWriteAccessWithSuperUserAccess()
    {
        self::expectNotToPerformAssertions();

        $access = Access::getInstance();
        $access->setSuperUserAccess(true);
        $access->checkUserHasWriteAccess(array());
    }

    public function testCheckUserHasWriteAccessWithSomeAccessFailure()
    {
        $this->expectException(\Piwik\NoAccessException::class);
        $mock = $this->getMockBuilder('Piwik\Access')->onlyMethods(array('getSitesIdWithAtLeastWriteAccess'))->getMock();

        $mock->expects($this->once())
            ->method('getSitesIdWithAtLeastWriteAccess')
            ->will($this->returnValue(array(1, 2, 3, 4)));

        $mock->checkUserHasWriteAccess(array(1, 5));
    }

    public function testCheckUserHasAdminAccessWithSuperUserAccess()
    {
        self::expectNotToPerformAssertions();

        $access = $this->getAccess();
        $access->setSuperUserAccess(true);
        $access->checkUserHasAdminAccess(array());
    }

    public function testCheckUserHasAdminAccessWithEmptyAccessNoSiteIdsGiven()
    {
        $this->expectException(\Piwik\Http\BadRequestException::class);
        $access = $this->getAccess();
        $access->checkUserHasViewAccess(array());
    }

    public function testCheckUserHasAdminAccessWithSomeAccessSuccessIdSitesAsString()
    {
        $mock = $this->createPartialMock(
            'Piwik\Access',
            array('getSitesIdWithAdminAccess')
        );

        $mock->expects($this->once())
            ->method('getSitesIdWithAdminAccess')
            ->will($this->returnValue(array(1, 2, 3, 4)));

        $mock->checkUserHasAdminAccess('1,3');
    }

    public function testCheckUserHasAdminAccessWithSomeAccessSuccessAllSites()
    {
        self::expectNotToPerformAssertions();

        $mock = $this->createPartialMock(
            'Piwik\Access',
            array('getSitesIdWithAdminAccess', 'getSitesIdWithAtLeastViewAccess')
        );

        $mock->expects($this->any())
            ->method('getSitesIdWithAdminAccess')
            ->will($this->returnValue(array(1, 2, 3, 4)));

        $mock->expects($this->any())
            ->method('getSitesIdWithAtLeastViewAccess')
            ->will($this->returnValue(array(1, 2, 3, 4)));

        $mock->checkUserHasAdminAccess('all');
    }

    public function testCheckUserHasAdminAccessWithSomeAccessFailure()
    {
        $this->expectException(\Piwik\NoAccessException::class);
        $mock = $this->createPartialMock(
            'Piwik\Access',
            array('getSitesIdWithAdminAccess')
        );

        $mock->expects($this->once())
            ->method('getSitesIdWithAdminAccess')
            ->will($this->returnValue(array(1, 2, 3, 4)));

        $mock->checkUserHasAdminAccess(array(1, 5));
    }

    public function testReloadAccessWithEmptyAuth()
    {
        $access = $this->getAccess();
        $this->assertFalse($access->reloadAccess(null));
    }

    public function testReloadAccessWithEmptyAuthSuperUser()
    {
        $access = $this->getAccess();
        $access->setSuperUserAccess(true);
        $this->assertTrue($access->reloadAccess(null));
    }

    public function testReloadAccessShouldResetTokenAuthAndLoginIfAuthIsNotValid()
    {
        $mock = $this->createAuthMockWithAuthResult(AuthResult::SUCCESS);
        $access = $this->getAccess();

        $this->assertTrue($access->reloadAccess($mock));
        $this->assertSame('login', $access->getLogin());
        $this->assertSame('token', $access->getTokenAuth());

        $mock = $this->createAuthMockWithAuthResult(AuthResult::FAILURE);

        $this->assertFalse($access->reloadAccess($mock));
        $this->assertNull($access->getLogin());
        $this->assertNull($access->getTokenAuth());
    }

    public function testReloadAccessWithMockedAuthValid()
    {
        $mock = $this->createPiwikAuthMockInstance();
        $mock->expects($this->once())
            ->method('authenticate')
            ->will($this->returnValue(new AuthResult(AuthResult::SUCCESS, 'login', 'token')));

        $mock->expects($this->any())->method('getName')->will($this->returnValue("test name"));

        $access = $this->getAccess();
        $this->assertTrue($access->reloadAccess($mock));
        $this->assertFalse($access->hasSuperUserAccess());
    }

    public function testReloadAccessLoadSitesIfNeededDoesActuallyResetAllSiteIdsAndRequestThemAgain()
    {
        /** @var Access $mock */
        $mock = $this->createAccessMockWithAuthenticatedUser(array('getRawSitesWithSomeViewAccess'));

        $mock->expects($this->at(0))
            ->method('getRawSitesWithSomeViewAccess')
            ->will($this->returnValue($this->buildAdminAccessForSiteIds(array(1,2,3,4))));

        $mock->expects($this->at(1))
            ->method('getRawSitesWithSomeViewAccess')
            ->will($this->returnValue($this->buildAdminAccessForSiteIds(array(1))));

        // should succeed as permission to 1,2,3,4
        $mock->checkUserHasAdminAccess('1,3');

        // should clear permissions
        $mock->reloadAccess();

        try {
            // should fail as now only permission to site 1
            $mock->checkUserHasAdminAccess('1,3');
            $this->fail('An expected exception has not been triggered. Permissions were not reset');
        } catch (NoAccessException $e) {
        }

        $mock->checkUserHasAdminAccess('1'); // it should have access to site "1"

        $mock->setSuperUserAccess(true);

        $mock->reloadAccess();

        // should now have permission as it is a superuser
        $mock->checkUserHasAdminAccess('1,3');
    }

    public function testDoAsSuperUserChangesSuperUserAccessCorrectly()
    {
        Access::getInstance()->setSuperUserAccess(false);

        $this->assertFalse(Access::getInstance()->hasSuperUserAccess());

        Access::doAsSuperUser(function () {
            AccessTest::assertTrue(Access::getInstance()->hasSuperUserAccess());
        });

        $this->assertFalse(Access::getInstance()->hasSuperUserAccess());
    }

    public function testDoAsSuperUserRemovesSuperUserAccessIfExceptionThrown()
    {
        Access::getInstance()->setSuperUserAccess(false);

        $this->assertFalse(Access::getInstance()->hasSuperUserAccess());

        try {
            Access::doAsSuperUser(function () {
                throw new Exception();
            });

            $this->fail("Exception was not propagated by doAsSuperUser.");
        } catch (Exception $ex) {
            // pass
        }

        $this->assertFalse(Access::getInstance()->hasSuperUserAccess());
    }

    public function testDoAsSuperUserReturnsCallbackResult()
    {
        $result = Access::doAsSuperUser(function () {
            return 24;
        });
        $this->assertEquals(24, $result);
    }

    public function testSiteDataCachedInsideDoAsSuperUserIsOnlyReturnedForSitesTheUserCanView()
    {
        [$idSite, $otherIdSite] = $this->setUpViewUserForOneOfTwoSites();

        Access::doAsSuperUser(function () use ($idSite, $otherIdSite) {
            Site::getNameFor($idSite);
            Site::getNameFor($otherIdSite);
        });

        $this->assertSame(Fixture::DEFAULT_SITE_NAME, Site::getNameFor($idSite));

        $this->expectException(NoAccessException::class);
        Site::getNameFor($otherIdSite);
    }

    public function testSiteCachedInsideDoAsSuperUserIsNotCreatedForAUserWithoutViewAccess()
    {
        [, $otherIdSite] = $this->setUpViewUserForOneOfTwoSites();

        Access::doAsSuperUser(function () use ($otherIdSite) {
            Site::getSite($otherIdSite);
        });

        $this->expectException(NoAccessException::class);
        new Site($otherIdSite);
    }

    public function testCachedSitesOnlyIncludeSitesTheUserCanView()
    {
        [$idSite, $otherIdSite] = $this->setUpViewUserForOneOfTwoSites();

        Access::doAsSuperUser(function () use ($idSite, $otherIdSite) {
            Site::getSite($idSite);
            Site::getSite($otherIdSite);
        });

        $this->assertSame([$idSite], array_keys(Site::getSites()));
    }

    public function testDoAsSuperUserDiscardsTransientCacheEntriesSavedByTheCallback()
    {
        $this->setUpViewUserForOneOfTwoSites();
        $cache = Cache::getTransientCache();
        $cache->save('savedBefore', 'caller value');

        Access::doAsSuperUser(function () {
            $cache = Cache::getTransientCache();
            $this->assertSame('caller value', $cache->fetch('savedBefore'));
            $cache->save('savedInside', 'callback value');
            $this->assertSame('callback value', $cache->fetch('savedInside'));
        });

        $this->assertSame($cache, Cache::getTransientCache());
        $this->assertFalse($cache->contains('savedInside'));
        $this->assertSame('caller value', $cache->fetch('savedBefore'));
    }

    public function testDoAsSuperUserDiscardsTransientCacheEntriesSavedByTheCallbackIfExceptionThrown()
    {
        $this->setUpViewUserForOneOfTwoSites();
        $cache = Cache::getTransientCache();

        try {
            Access::doAsSuperUser(function () {
                Cache::getTransientCache()->save('savedInside', 'callback value');
                throw new Exception();
            });

            $this->fail("Exception was not propagated by doAsSuperUser.");
        } catch (Exception $ex) {
            // pass
        }

        $this->assertSame($cache, Cache::getTransientCache());
        $this->assertFalse($cache->contains('savedInside'));
    }

    public function testDoAsSuperUserRemovesCallerTransientCacheEntriesTheCallbackChanged()
    {
        $this->setUpViewUserForOneOfTwoSites();
        $cache = Cache::getTransientCache();
        $cache->save('overwritten', 'caller value');
        $cache->save('deleted', 'caller value');
        $cache->save('untouched', 'caller value');

        Access::doAsSuperUser(function () {
            $cache = Cache::getTransientCache();
            $cache->save('overwritten', 'callback value');
            $cache->delete('deleted');
            $this->assertFalse($cache->contains('deleted'));
        });

        $this->assertFalse($cache->contains('overwritten'));
        $this->assertFalse($cache->contains('deleted'));
        $this->assertSame('caller value', $cache->fetch('untouched'));
    }

    public function testDoAsSuperUserFlushesCallerTransientCacheIfTheCallbackFlushedIt()
    {
        $this->setUpViewUserForOneOfTwoSites();
        $cache = Cache::getTransientCache();
        $cache->save('savedBefore', 'caller value');

        Access::doAsSuperUser(function () {
            Cache::getTransientCache()->flushAll();
            $this->assertFalse(Cache::getTransientCache()->contains('savedBefore'));
        });

        $this->assertFalse($cache->contains('savedBefore'));
    }

    public function testNestedDoAsSuperUserDiscardsEntriesSavedByTheInnerCallback()
    {
        $this->setUpViewUserForOneOfTwoSites();
        $cache = Cache::getTransientCache();

        Access::doAsSuperUser(function () {
            Access::doAsSuperUser(function () {
                Cache::getTransientCache()->save('savedInside', 'inner value');
            });

            $this->assertSame('inner value', Cache::getTransientCache()->fetch('savedInside'));
            $this->assertTrue(Access::getInstance()->hasSuperUserAccess());
        });

        $this->assertSame($cache, Cache::getTransientCache());
        $this->assertFalse($cache->contains('savedInside'));
        $this->assertFalse(Access::getInstance()->hasSuperUserAccess());
    }

    public function testGetCacheScopeKeyChangesInsideDoAsSuperUser()
    {
        $this->setUpViewUserForOneOfTwoSites();
        $scope = Access::getInstance()->getCacheScopeKey();

        $scopeInside = Access::doAsSuperUser(function () {
            return Access::getInstance()->getCacheScopeKey();
        });

        $this->assertNotSame($scope, $scopeInside);
        $this->assertSame($scope, Access::getInstance()->getCacheScopeKey());
    }

    public function testReloadAccessDoesNotRemoveSuperUserAccessIfUsedInDoAsSuperUser()
    {
        Access::getInstance()->setSuperUserAccess(false);

        Access::doAsSuperUser(function () {
            $access = Access::getInstance();

            AccessTest::assertTrue($access->hasSuperUserAccess());
            $access->reloadAccess();
            AccessTest::assertTrue($access->hasSuperUserAccess());
        });
    }

    /**
     * @dataProvider getSessionTokenInUrlApiMethodsTestData
     */
    public function testReloadAccessUsesSessionAuthForSessionTokenInUrlOnlyForReadOnlyApiMethods(string $apiMethod, bool $expectSessionAuthUsed)
    {
        $_GET['module'] = 'API';
        $_GET['method'] = $apiMethod;

        try {
            $tokenAuthentication = $this->getMockBuilder(AuthenticationToken::class)
                ->onlyMethods(['isSessionToken', 'wasTokenAuthProvidedSecurely', 'getAuthToken'])
                ->getMock();
            $tokenAuthentication->method('isSessionToken')->willReturn(true);
            $tokenAuthentication->method('wasTokenAuthProvidedSecurely')->willReturn(false);
            $tokenAuthentication->method('getAuthToken')->willReturn('sessionToken');
            StaticContainer::getContainer()->set(AuthenticationToken::class, $tokenAuthentication);

            $sessionAuth = $this->getMockBuilder(SessionAuth::class)
                ->disableOriginalConstructor()
                ->onlyMethods(['authenticate'])
                ->getMock();
            $sessionAuth->expects($expectSessionAuthUsed ? $this->once() : $this->never())
                ->method('authenticate')
                ->willReturn(new AuthResult(AuthResult::FAILURE, 'testuser', 'sessionToken'));
            StaticContainer::getContainer()->set(SessionAuth::class, $sessionAuth);

            $auth = $this->createPiwikAuthMockInstance();
            $auth->expects($this->once())
                ->method('authenticate')
                ->willReturn(new AuthResult(AuthResult::FAILURE, 'testuser', 'sessionToken'));

            Access::getInstance()->setSuperUserAccess(false);
            $this->assertFalse(Access::getInstance()->reloadAccess($auth));
        } finally {
            unset($_GET['module'], $_GET['method']);
        }
    }

    public function getSessionTokenInUrlApiMethodsTestData(): array
    {
        return [
            'read-only method' => ['VisitsSummary.get', true],
            'write method' => ['UsersManager.setUserAccess', false],
            'bulk request' => ['API.getBulkRequest', false],
            'bulk request, different case' => ['API.getbulkrequest', false],
            'bulk request, padded with whitespace' => [' API.getBulkRequest ', false],
        ];
    }

    public function testGetAccessForSiteWhenUserHasAdminAccess()
    {
        $idSite = Fixture::createWebsite('2010-01-02 00:00:00');
        UsersManagerAPI::getInstance()->addUser('testuser', 'testpass', 'testuser@email.com');
        UsersManagerAPI::getInstance()->setUserAccess('testuser', 'admin', $idSite);

        $this->switchUser('testuser');

        Access::getInstance()->setSuperUserAccess(false);
        $this->assertEquals('admin', Access::getInstance()->getRoleForSite($idSite));
    }

    public function testGetAccessForSiteWhenUserHasViewAccess()
    {
        $idSite = Fixture::createWebsite('2010-01-03 00:00:00');
        UsersManagerAPI::getInstance()->addUser('testuser', 'testpass', 'testuser@email.com');
        UsersManagerAPI::getInstance()->setUserAccess('testuser', 'view', $idSite);

        $this->switchUser('testuser');

        Access::getInstance()->setSuperUserAccess(false);
        $this->assertEquals('view', Access::getInstance()->getRoleForSite($idSite));
    }

    public function testGetAccessForSiteWhenUserHasWriteAccess()
    {
        $idSite = Fixture::createWebsite('2010-01-03 00:00:00');
        UsersManagerAPI::getInstance()->addUser('testuser', 'testpass', 'testuser@email.com');
        UsersManagerAPI::getInstance()->setUserAccess('testuser', 'write', $idSite);

        $this->switchUser('testuser');

        Access::getInstance()->setSuperUserAccess(false);
        $this->assertEquals('write', Access::getInstance()->getRoleForSite($idSite));
    }

    public function testGetAccessForSiteWhenUserHasNoAccess()
    {
        $idSite = Fixture::createWebsite('2010-01-03 00:00:00');
        UsersManagerAPI::getInstance()->addUser('testuser', 'testpass', 'testuser@email.com');

        $this->switchUser('testuser');

        Access::getInstance()->setSuperUserAccess(false);
        $this->assertEquals('noaccess', Access::getInstance()->getRoleForSite($idSite));
    }

    public function testGetAccessForSiteWhenUserIsSuperUser()
    {
        $idSite = Fixture::createWebsite('2010-01-03 00:00:00');

        Access::getInstance()->setSuperUserAccess(true);
        $this->assertEquals('admin', Access::getInstance()->getRoleForSite($idSite));
    }

    public function testAPIPermissionResponseCode()
    {
        $url = Fixture::getTestRootUrl() . '?' . http_build_query([
                'module'     => 'API',
                'method'     => 'API.getMatomoVersion',
                'token_auth' => 'DOES_NOT_EXIST',
            ]);
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_exec($ch);
        $responseInfo = curl_getinfo($ch);
        curl_close($ch);

        $this->assertEquals(401, $responseInfo["http_code"]);
    }

    public function testAPIWithAuthorizationHeader()
    {
        Fixture::createSuperUser();

        $url = Fixture::getTestRootUrl() . '?' . http_build_query([
                'module' => 'API',
                'method' => 'API.getMatomoVersion',
            ]);
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_HTTPHEADER, ['Authorization: Bearer ' . Fixture::getTokenAuth()]);
        $response = curl_exec($ch);
        $responseInfo = curl_getinfo($ch);
        curl_close($ch);

        $this->assertEquals(200, $responseInfo["http_code"]);
        self::assertStringContainsString('<result>' . Version::VERSION . '</result>', $response);
    }

    /**
     * @return int[] the site the user can view, and a site the user has no access to
     */
    private function setUpViewUserForOneOfTwoSites(): array
    {
        $idSite = Fixture::createWebsite('2010-01-02 00:00:00');
        $otherIdSite = Fixture::createWebsite('2010-01-02 00:00:00');
        UsersManagerAPI::getInstance()->addUser('testuser', 'testpass', 'testuser@email.com');
        UsersManagerAPI::getInstance()->setUserAccess('testuser', 'view', $idSite);

        $this->switchUser('testuser');
        Access::getInstance()->setSuperUserAccess(false);
        Site::clearCache();

        return [(int) $idSite, (int) $otherIdSite];
    }

    private function switchUser($user)
    {
        $mock = $this->createPiwikAuthMockInstance();
        $mock->expects($this->once())
            ->method('authenticate')
            ->will($this->returnValue(new AuthResult(AuthResult::SUCCESS, $user, 'token')));

        Access::getInstance()->setSuperUserAccess(false);
        Access::getInstance()->reloadAccess($mock);
        Access::getInstance()->setSuperUserAccess(true);
    }

    private function buildAdminAccessForSiteIds($siteIds)
    {
        $access = array();

        foreach ($siteIds as $siteId) {
            $access[] = array('access' => 'admin', 'idsite' => $siteId);
        }

        return $access;
    }

    private function buildWriteAccessForSiteIds($siteIds)
    {
        $access = array();

        foreach ($siteIds as $siteId) {
            $access[] = array('access' => 'write', 'idsite' => $siteId);
        }

        return $access;
    }

    private function buildViewAccessForSiteIds($siteIds)
    {
        $access = array();

        foreach ($siteIds as $siteId) {
            $access[] = array('access' => 'admin', 'idsite' => $siteId);
        }

        return $access;
    }

    private function createPiwikAuthMockInstance()
    {
        return $this->getMockBuilder('Piwik\\Auth')
                    ->onlyMethods(array('authenticate', 'getName', 'getTokenAuthSecret', 'getLogin', 'setTokenAuth', 'setLogin',
            'setPassword', 'setPasswordHash'))
                    ->getMock();
    }

    private function createAccessMockWithAccessToSitesButUnauthenticated($idSites)
    {
        $mock = $this->getMockBuilder('Piwik\Access')
                     ->onlyMethods(array('getRawSitesWithSomeViewAccess', 'loadSitesIfNeeded'))
                     ->getMock();

        // this method will be actually never called as it is unauthenticated. The tests are supposed to fail if it
        // suddenly does get called as we should not query for sites if it is not authenticated.
        $mock->expects($this->any())
            ->method('getRawSitesWithSomeViewAccess')
            ->will($this->returnValue($this->buildAdminAccessForSiteIds($idSites)));

        return $mock;
    }

    public function testGetRawSitesWithSomeViewAccessResolvesAccessOfAnExistingUser()
    {
        $idSite = Fixture::createWebsite('2014-01-01 00:00:00');
        UsersManagerAPI::getInstance()->addUser('stillThere', 'testpass', 'stillthere@example.org');
        UsersManagerAPI::getInstance()->setUserAccess('stillThere', 'view', $idSite);

        $this->assertEquals(
            array(array('access' => 'view', 'idsite' => $idSite)),
            $this->getAccess()->getRawSitesWithSomeViewAccess('stillThere')
        );
    }

    public function testGetRawSitesWithSomeViewAccessIgnoresALoginThatHasNoUser()
    {
        $idSite = Fixture::createWebsite('2014-01-01 00:00:00');
        $this->insertAccessRow('unknownLogin', $idSite, 'view');

        $this->assertSame(array(), $this->getAccess()->getRawSitesWithSomeViewAccess('unknownLogin'));
    }

    public function testGetRawSitesWithSomeViewAccessResolvesAnonymousWithoutAUserRow()
    {
        $idSite = Fixture::createWebsite('2014-01-01 00:00:00');
        Db::query('DELETE FROM ' . Common::prefixTable('user') . ' WHERE login = ?', array('anonymous'));
        $this->insertAccessRow('anonymous', $idSite, 'view');

        $this->assertEquals(
            array(array('access' => 'view', 'idsite' => $idSite)),
            $this->getAccess()->getRawSitesWithSomeViewAccess('anonymous')
        );
    }

    private function insertAccessRow(string $login, int $idSite, string $access): void
    {
        Db::query(
            'INSERT INTO ' . Common::prefixTable('access') . ' (login, idsite, access) VALUES (?, ?, ?)',
            array($login, $idSite, $access)
        );
    }

    private function createAccessMockWithAuthenticatedUser($methodsToMock = array())
    {
        $methods = [];

        foreach ($methodsToMock as $methodToMock) {
            $methods[] = $methodToMock;
        }

        $authMock = $this->createPiwikAuthMockInstance();
        $authMock->expects($this->atLeast(1))
            ->method('authenticate')
            ->will($this->returnValue(new AuthResult(AuthResult::SUCCESS, 'login', 'token')));

        $mock = $this->getMockBuilder('Piwik\Access')->onlyMethods($methods)->getMock();
        $mock->reloadAccess($authMock);

        return $mock;
    }

    private function createAuthMockWithAuthResult($resultCode)
    {
        $mock = $this->createPiwikAuthMockInstance();
        $mock->expects($this->once())
            ->method('authenticate')
            ->will($this->returnValue(new AuthResult($resultCode, 'login', 'token')));

        return $mock;
    }
}
