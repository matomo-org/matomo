<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\UsersManager\tests\Integration;

use Piwik\Access;
use Piwik\Access\Capability;
use Piwik\Access\Role\Admin;
use Piwik\Access\Role\View;
use Piwik\Access\Role\Write;
use Piwik\API\Request;
use Piwik\Auth\Password;
use Piwik\Common;
use Piwik\Config;
use Piwik\Config\GeneralConfig;
use Piwik\Container\StaticContainer;
use Piwik\Date;
use Piwik\DbHelper;
use Piwik\EventDispatcher;
use Piwik\Http\BadRequestException;
use Piwik\Mail;
use Piwik\NoAccessException;
use Piwik\Option;
use Piwik\Piwik;
use Piwik\Plugins\CoreAdminHome\Emails\UserCreatedEmail;
use Piwik\Plugins\UsersManager\Emails\UserInviteEmail;
use Piwik\Plugins\UsersManager\SystemSettings;
use Piwik\Plugins\SitesManager\API as SitesManagerAPI;
use Piwik\Settings\Storage\UserScopedSettingsAccessManager;
use Piwik\Plugins\UsersManager\API;
use Piwik\Plugins\UsersManager\Model;
use Piwik\Plugins\UsersManager\UserAccessFilter;
use Piwik\Plugins\UsersManager\UsersManager;
use Piwik\Plugins\UsersManager\UserUpdater;
use Piwik\Tests\Framework\Fixture;
use Piwik\Tests\Framework\Mock\FakeAccess;
use Piwik\Tests\Framework\TestCase\IntegrationTestCase;

class TestCap1 extends Capability
{
    public const ID = 'test_cap1';

    public function getId(): string
    {
        return self::ID;
    }

    public function getCategory(): string
    {
        return 'Test';
    }

    public function getName(): string
    {
        return 'Cap1';
    }

    public function getDescription(): string
    {
        return '';
    }

    public function getIncludedInRoles(): array
    {
        return [
            Admin::ID,
        ];
    }
}

class TestCap2 extends Capability
{
    public const ID = 'test_cap2';

    public function getId(): string
    {
        return self::ID;
    }

    public function getCategory(): string
    {
        return 'Test';
    }

    public function getName(): string
    {
        return 'Cap2';
    }

    public function getDescription(): string
    {
        return '';
    }

    public function getIncludedInRoles(): array
    {
        return [
            Write::ID,
            Admin::ID,
        ];
    }
}

class TestCap3 extends Capability
{
    public const ID = 'test_cap3';

    public function getId(): string
    {
        return self::ID;
    }

    public function getCategory(): string
    {
        return 'Test';
    }

    public function getName(): string
    {
        return 'Cap3';
    }

    public function getDescription(): string
    {
        return '';
    }

    public function getIncludedInRoles(): array
    {
        return [Admin::ID];
    }
}


/**
 * @group UsersManager
 * @group APITest
 * @group Plugins
 */
class APITest extends IntegrationTestCase
{
    /**
     * @var API
     */
    private $api;

    /**
     * @var Model
     */
    private $model;

    /**
     * @var callable[]
     */
    private $interleavesToAssert = [];

    private $login = 'userLogin';

    private $password = 'password';

    private $email = 'userlogin@password.de';

    public function setUp(): void
    {
        parent::setUp();

        $this->api   = API::getInstance();
        $this->model = new Model();

        FakeAccess::clearAccess();
        FakeAccess::$superUser = true;

        Fixture::createWebsite('2014-01-01 00:00:00');
        Fixture::createWebsite('2014-01-01 00:00:00');
        Fixture::createWebsite('2014-01-01 00:00:00');
        $this->api->addUser($this->login, $this->password, $this->email);
    }

    public function tearDown(): void
    {
        Config::getInstance()->General['enable_update_users_email'] = 1;
        Config::getInstance()->General['enable_users_admin'] = 1;

        try {
            foreach ($this->interleavesToAssert as $assertInterleaveFired) {
                $assertInterleaveFired();
            }
        } finally {
            $this->interleavesToAssert = [];

            parent::tearDown();
        }
    }

    public function testSetUserAccessShouldTriggerRemoveSiteAccessEventIfAccessToAWebsiteIsRemoved()
    {
        $eventTriggered = false;
        $self           = $this;
        Piwik::addAction('UsersManager.removeSiteAccess', function ($login, $idSites) use (&$eventTriggered, $self) {
            $eventTriggered = true;
            self::assertEquals($self->login, $login);
            self::assertEquals([1, 2], $idSites);
        });

        $this->api->setUserAccess($this->login, 'noaccess', [1, 2]);

        self::assertTrue($eventTriggered, 'UsersManager.removeSiteAccess event was not triggered');
    }

    public function testSetUserAccessShouldNotTriggerRemoveSiteAccessEventIfAccessIsAdded()
    {
        $eventTriggered = false;
        Piwik::addAction('UsersManager.removeSiteAccess', function () use (&$eventTriggered) {
            $eventTriggered = true;
        });

        $this->api->setUserAccess($this->login, 'admin', [1, 2]);

        self::assertFalse($eventTriggered, 'UsersManager.removeSiteAccess event was triggered but should not');
    }

    public function testGetAllUsersPreferencesIsEmptyWhenNoPreference()
    {
        $preferences = $this->api->getAllUsersPreferences(['preferenceName']);
        self::assertEmpty($preferences);
    }

    public function testGetAllUsersPreferencesIsEmptyWhenNoPreferenceAndMultipleRequested()
    {
        $preferences = $this->api->getAllUsersPreferences(['preferenceName', 'randomDoesNotExist']);
        self::assertEmpty($preferences);
    }

    public function testGetUserPreferenceShouldReturnADefaultPreferenceIfNoneIsSet()
    {
        $siteId = $this->api->getUserPreference(API::PREFERENCE_DEFAULT_REPORT, $this->login);
        self::assertEquals('1', $siteId);
    }

    public function testGetUserPreferenceShouldReturnASetreferenceIfNoneIsSet()
    {
        $this->api->setUserAccess($this->login, 'view', [3]);
        $this->api->setUserPreference($this->login, API::PREFERENCE_DEFAULT_REPORT, 3);

        $siteId = $this->api->getUserPreference(API::PREFERENCE_DEFAULT_REPORT, $this->login);
        self::assertEquals('3', $siteId);
    }

    public function testSetUserPreferenceStoresPreferenceUnderStoredLoginWhenUsingCollationEquivalentLogin()
    {
        // "userLogín" is a distinct byte string from the stored "userLogin", but the database matches
        // logins case- and accent-insensitively, so it resolves to the same user. The preference must
        // be stored under the stored login rather than the raw request value.
        $this->api->setUserAccess($this->login, 'view', [3]);
        $this->api->setUserPreference('userLogín', API::PREFERENCE_DEFAULT_REPORT, 3);

        $settingsStore = StaticContainer::get(UserScopedSettingsAccessManager::class);
        self::assertEquals(3, $settingsStore->get('UsersManager', $this->login, API::PREFERENCE_DEFAULT_REPORT, false));
    }

    public function testSetUserPreferenceWritesLegacyOptionForIsLdapUserCompatibility()
    {
        $this->api->setUserPreference($this->login, 'isLDAPUser', 1);

        $settingsStore = StaticContainer::get(UserScopedSettingsAccessManager::class);
        self::assertEquals(1, $settingsStore->get('UsersManager', $this->login, 'isLDAPUser', false));

        $legacyOptionName = $this->login . API::OPTION_NAME_PREFERENCE_SEPARATOR . 'isLDAPUser';
        self::assertEquals(1, Option::get($legacyOptionName));
    }

    public function testInitUserPreferenceWithDefaultShouldSaveTheDefaultPreferenceIfPreferenceIsNotSet()
    {
        $this->api->setUserAccess($this->login, 'view', [1]);
        $settingsStore = StaticContainer::get(UserScopedSettingsAccessManager::class);

        // make sure there is no value saved so it will use default preference
        $siteId = $settingsStore->get('UsersManager', $this->login, API::PREFERENCE_DEFAULT_REPORT, false);
        self::assertFalse($siteId);

        $this->api->initUserPreferenceWithDefault($this->login, API::PREFERENCE_DEFAULT_REPORT);

        // make sure it did save the preference
        $siteId = $settingsStore->get('UsersManager', $this->login, API::PREFERENCE_DEFAULT_REPORT, false);
        self::assertEquals('1', $siteId);
    }

    public function testInitUserPreferenceWithDefaultShouldNotSaveTheDefaultPreferenceIfPreferenceIsAlreadySet()
    {
        $settingsStore = StaticContainer::get(UserScopedSettingsAccessManager::class);

        // set value so there will already be a default
        $settingsStore->set('UsersManager', $this->login, API::PREFERENCE_DEFAULT_REPORT, '999');

        $siteId = $settingsStore->get('UsersManager', $this->login, API::PREFERENCE_DEFAULT_REPORT, false);
        self::assertEquals('999', $siteId);

        $this->api->initUserPreferenceWithDefault($this->login, API::PREFERENCE_DEFAULT_REPORT);

        // make sure it did not save the preference
        $siteId = $settingsStore->get('UsersManager', $this->login, API::PREFERENCE_DEFAULT_REPORT, false);
        self::assertEquals('999', $siteId);
    }

    public function testGetAllUsersPreferencesShouldGetMultiplePreferences()
    {
        $user2 = 'userLogin2';
        $user3 = 'userLogin3';
        $this->api->addUser($user2, 'password', 'userlogin2@password.de');
        $this->api->setUserPreference($user2, API::PREFERENCE_DEFAULT_REPORT, 'MultiSites');
        $this->api->setUserPreference($user2, 'RandomNOTREQUESTED', 'RandomNOTREQUESTED');

        $this->api->addUser($user3, 'password', 'userlogin3@password.de');
        $this->api->setUserAccess($user3, 'view', [2]);
        $this->api->setUserPreference($user3, API::PREFERENCE_DEFAULT_REPORT, '2');
        $this->api->setUserPreference($user3, API::PREFERENCE_DEFAULT_REPORT_DATE, 'last30');
        $this->api->setUserPreference($user3, 'RandomNOTREQUESTED', 'RandomNOTREQUESTED');

        $expected = [
            $user2 => [
                API::PREFERENCE_DEFAULT_REPORT => 'MultiSites',
            ],
            $user3 => [
                API::PREFERENCE_DEFAULT_REPORT      => '2',
                API::PREFERENCE_DEFAULT_REPORT_DATE => 'last30',
            ],
        ];
        $result   = $this->api->getAllUsersPreferences([
                                                           API::PREFERENCE_DEFAULT_REPORT,
                                                           API::PREFERENCE_DEFAULT_REPORT_DATE,
                                                           'randomDoesNotExist',
                                                       ]);

        self::assertSame($expected, $result);
    }

    public function testGetAllUsersPreferencesWhenLoginContainsUnderscore()
    {
        $user2 = 'user_Login2';
        $this->api->addUser($user2, 'password', 'userlogin2@password.de');
        $this->api->setUserPreference($user2, API::PREFERENCE_DEFAULT_REPORT, 'MultiSites');
        $this->api->setUserPreference($user2, API::PREFERENCE_DEFAULT_REPORT_DATE, 'yesterday');

        $expected = [
            $user2 => [
                API::PREFERENCE_DEFAULT_REPORT => 'MultiSites',
            ],
        ];
        $result   = $this->api->getAllUsersPreferences([API::PREFERENCE_DEFAULT_REPORT, 'randomDoesNotExist']);

        self::assertSame($expected, $result);
    }

    public function testSetUserPreferenceThrowsWhenPreferenceNameContainsUnderscore()
    {
        $this->expectException(\Exception::class);

        $user2 = 'userLogin2';
        $this->api->addUser($user2, 'password', 'userlogin2@password.de');
        $this->api->setUserPreference($user2, 'ohOH_myPreferenceName', 'valueForUser2');
    }

    /**
     * @param mixed $value
     * @dataProvider getValuesOfWrongTypeForCorePreferences
     */
    public function testSetUserPreferenceRejectsValueOfWrongTypeForCorePreference(string $preferenceName, $value)
    {
        try {
            $this->api->setUserPreference($this->login, $preferenceName, $value);
            self::fail('Expected exception not thrown');
        } catch (BadRequestException $e) {
            self::assertStringContainsString('Invalid value for preference ' . $preferenceName, $e->getMessage());
        }

        $settingsStore = StaticContainer::get(UserScopedSettingsAccessManager::class);
        self::assertFalse($settingsStore->get('UsersManager', $this->login, $preferenceName, false));
    }

    /**
     * @return iterable<string, array{string, mixed}>
     */
    public function getValuesOfWrongTypeForCorePreferences(): iterable
    {
        yield 'array for defaultReportDate' => [API::PREFERENCE_DEFAULT_REPORT_DATE, ['today']];
        yield 'nested array for defaultReportDate' => [API::PREFERENCE_DEFAULT_REPORT_DATE, ['a' => ['b' => 1]]];
        yield 'array for defaultReport' => [API::PREFERENCE_DEFAULT_REPORT, ['1']];
        yield 'null for themeMode' => [API::PREFERENCE_THEME_MODE, null];
        yield 'bool for themeMode' => [API::PREFERENCE_THEME_MODE, true];
        yield 'string other than 0 or 1 for a flag' => ['hideSegmentDefinitionChangeMessage', 'true'];
        yield 'array for a flag' => ['hideSegmentDefinitionChangeMessage', [1]];
    }

    /**
     * @param mixed $value
     * @dataProvider getValuesAcceptedForCorePreferences
     */
    public function testSetUserPreferenceAcceptsValuesCallersSendForCorePreference(string $preferenceName, $value)
    {
        $this->api->setUserAccess($this->login, 'view', [3]);
        $this->api->setUserPreference($this->login, $preferenceName, $value);

        self::assertEquals($value, $this->api->getUserPreference($preferenceName, $this->login));
    }

    /**
     * @return iterable<string, array{string, mixed}>
     */
    public function getValuesAcceptedForCorePreferences(): iterable
    {
        yield 'site id as int' => [API::PREFERENCE_DEFAULT_REPORT, 3];
        yield 'login screen' => [API::PREFERENCE_DEFAULT_REPORT, 'Login'];
        yield 'lastN date' => [API::PREFERENCE_DEFAULT_REPORT_DATE, 'last14'];
        yield 'period as date' => [API::PREFERENCE_DEFAULT_REPORT_DATE, 'week'];
        yield 'screen name' => [API::PREFERENCE_DEFAULT_REPORT, 'MultiSites'];
        yield 'range date' => [API::PREFERENCE_DEFAULT_REPORT_DATE, 'last7'];
        yield 'theme mode' => [API::PREFERENCE_THEME_MODE, 'dark'];
        yield 'flag as string' => ['hideSegmentDefinitionChangeMessage', '1'];
        yield 'flag as int' => ['isLDAPUser', 1];
        yield 'flag off' => ['hideSegmentDefinitionChangeMessage', '0'];
        yield 'sort of one table' => ['manageTableSort', 'CustomReports.manage=name.desc'];
        yield 'sort of several tables' => ['manageTableSort', 'CustomReports.manage=created_date.asc;Funnels.manage=idfunnel.desc'];
    }

    /**
     * @param mixed $value
     * @dataProvider getValuesRejectedByCorePreferences
     */
    public function testSetUserPreferenceRejectsValueTheCorePreferenceDoesNotAccept(string $preferenceName, $value, string $message)
    {
        $this->api->setUserAccess($this->login, 'view', [3]);

        try {
            $this->api->setUserPreference($this->login, $preferenceName, $value);
            self::fail('Expected exception not thrown');
        } catch (BadRequestException $e) {
            self::assertSame($message, $e->getMessage());
        }

        $settingsStore = StaticContainer::get(UserScopedSettingsAccessManager::class);
        self::assertFalse($settingsStore->get('UsersManager', $this->login, $preferenceName, false));
    }

    /**
     * @return iterable<string, array{string, mixed, string}>
     */
    public function getValuesRejectedByCorePreferences(): iterable
    {
        yield 'unknown theme mode' => [API::PREFERENCE_THEME_MODE, 'blue', 'Invalid theme mode'];
        yield 'unknown date' => [API::PREFERENCE_DEFAULT_REPORT_DATE, 'lastfoo', 'Invalid default date'];
        yield 'fixed date' => [API::PREFERENCE_DEFAULT_REPORT_DATE, '2024-01-01', 'Invalid default date'];
        yield 'range date with a line break' => [API::PREFERENCE_DEFAULT_REPORT_DATE, "last7\n", 'Invalid default date'];
        yield 'site without access' => [API::PREFERENCE_DEFAULT_REPORT, 2, 'Invalid default report'];
        yield 'site that does not exist' => [API::PREFERENCE_DEFAULT_REPORT, '99', 'Invalid default report'];
        yield 'unknown screen' => [API::PREFERENCE_DEFAULT_REPORT, 'SomeScreen', 'Invalid default report'];
        yield 'table sort without order' => ['manageTableSort', 'CustomReports.manage=name', 'Invalid value for preference manageTableSort'];
        yield 'table sort with unknown order' => ['manageTableSort', 'CustomReports.manage=name.up', 'Invalid value for preference manageTableSort'];
        yield 'table sort with a space in the key' => ['manageTableSort', 'Custom Reports=name.asc', 'Invalid value for preference manageTableSort'];
        yield 'table sort with an empty entry' => ['manageTableSort', 'CustomReports.manage=name.asc;', 'Invalid value for preference manageTableSort'];
        yield 'table sort with a line break' => ['manageTableSort', "CustomReports.manage=name.asc\n", 'Invalid value for preference manageTableSort'];
        yield 'table sort of too many tables' => [
            'manageTableSort',
            implode(';', array_map(fn (int $i) => 'table' . $i . '=name.asc', range(1, 51))),
            'Invalid value for preference manageTableSort',
        ];
    }

    public function testSetUserPreferenceAcceptsAnyExistingSiteForAnotherSuperUser()
    {
        (new UserUpdater())->setSuperUserAccessWithoutCurrentPassword($this->login, true);
        $this->api->setUserPreference($this->login, API::PREFERENCE_DEFAULT_REPORT, 2);

        self::assertEquals('2', $this->api->getUserPreference(API::PREFERENCE_DEFAULT_REPORT, $this->login));
    }

    public function testSetUserPreferenceAcceptsADefaultDateAddedThroughGetDefaultDatesEvent()
    {
        Piwik::addAction('UsersManager.getDefaultDates', function (&$dates) {
            $dates['lastMonth'] = 'Last month';
        });

        $this->api->setUserPreference($this->login, API::PREFERENCE_DEFAULT_REPORT_DATE, 'lastMonth');

        self::assertSame('lastMonth', $this->api->getUserPreference(API::PREFERENCE_DEFAULT_REPORT_DATE, $this->login));
    }

    public function testInitUserPreferenceWithDefaultDoesNotStoreADefaultThePreferenceRejects()
    {
        $general = &Config::getInstance()->General;
        $originalDefaultDay = $general['default_day'];
        $general['default_day'] = '2024-01-01';

        try {
            $this->api->initUserPreferenceWithDefault($this->login, API::PREFERENCE_DEFAULT_REPORT_DATE);
        } finally {
            $general['default_day'] = $originalDefaultDay;
        }

        $settingsStore = StaticContainer::get(UserScopedSettingsAccessManager::class);
        self::assertFalse($settingsStore->get('UsersManager', $this->login, API::PREFERENCE_DEFAULT_REPORT_DATE, false));
    }

    public function testSetUserPreferenceOverHttpApiRejectsArrayForCorePreference()
    {
        $this->expectExceptionMessage('Invalid value for preference defaultReportDate');

        Request::processRequest('UsersManager.setUserPreference', [
            'userLogin'       => $this->login,
            'preferenceName'  => API::PREFERENCE_DEFAULT_REPORT_DATE,
            'preferenceValue' => ['today'],
        ]);
    }

    public function testSetUserPreferenceOverHttpApiAcceptsFlagAsSentBySegmentEditor()
    {
        Request::processRequest('UsersManager.setUserPreference', [
            'userLogin'       => $this->login,
            'preferenceName'  => 'hideSegmentDefinitionChangeMessage',
            'preferenceValue' => '1',
        ]);

        self::assertSame('1', $this->api->getUserPreference('hideSegmentDefinitionChangeMessage', $this->login));
    }

    public function testSetUserPreferenceAcceptsArrayForPreferenceDeclaredInDiEntry()
    {
        $this->api->setUserPreference($this->login, 'preferenceName', ['a' => ['b' => 1]]);

        self::assertSame(['a' => ['b' => 1]], $this->api->getUserPreference('preferenceName', $this->login));
    }

    public function testGetUserPreferenceReturnsDefaultWhenStoredValueHasWrongType()
    {
        $settingsStore = StaticContainer::get(UserScopedSettingsAccessManager::class);
        $settingsStore->set('UsersManager', $this->login, API::PREFERENCE_DEFAULT_REPORT_DATE, ['today']);

        self::assertSame(
            GeneralConfig::getStringConfigValue('default_day', ''),
            $this->api->getUserPreference(API::PREFERENCE_DEFAULT_REPORT_DATE, $this->login)
        );
    }

    public function testGetAllUsersPreferencesOmitsStoredValuesOfWrongType()
    {
        $user2 = 'userLogin2';
        $user3 = 'userLogin3';
        $this->api->addUser($user2, 'password', 'userlogin2@password.de');
        $this->api->addUser($user3, 'password', 'userlogin3@password.de');

        $settingsStore = StaticContainer::get(UserScopedSettingsAccessManager::class);
        $settingsStore->set('UsersManager', $user2, API::PREFERENCE_DEFAULT_REPORT, 'MultiSites');
        $settingsStore->set('UsersManager', $user2, API::PREFERENCE_DEFAULT_REPORT_DATE, ['today']);
        $settingsStore->set('UsersManager', $user3, API::PREFERENCE_DEFAULT_REPORT_DATE, ['last7']);

        $result = $this->api->getAllUsersPreferences([API::PREFERENCE_DEFAULT_REPORT, API::PREFERENCE_DEFAULT_REPORT_DATE]);

        self::assertSame([$user2 => [API::PREFERENCE_DEFAULT_REPORT => 'MultiSites']], $result);
    }

    public function testAddUserFailsWhenEmailDomainNotAllowed()
    {
        $this->expectExceptionMessage('UsersManager_ErrorEmailDomainNotAllowed');

        $settings = StaticContainer::get(SystemSettings::class);
        $settings->allowedEmailDomains->setValue(['example.org', 'password.de', 'matomo.com']);

        $this->api->addUser('userLogin2', 'password', 'userlogin2@password.com');
    }

    public function testLogoutUserFailsWhenNoPassword()
    {
        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('UsersManager_ConfirmWithReAuthentication');

        $_GET['token_auth'] = 'anyToken';
        $_GET['force_api_session'] = 1;
        try {
            $this->api->logoutUser($this->login);
        } finally {
            unset($_GET['token_auth']);
            unset($_GET['force_api_session']);
        }
    }

    public function testLogoutUserFailsWhenWrongPassword()
    {
        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('UsersManager_CurrentPasswordNotCorrect');

        $_GET['token_auth'] = 'anyToken';
        $_GET['force_api_session'] = 1;
        try {
            $this->api->logoutUser($this->login, 'foopass');
        } finally {
            unset($_GET['token_auth']);
            unset($_GET['force_api_session']);
        }
    }

    public function testLogoutUserUserNotExistsShouldFail()
    {
        $this->expectExceptionMessage('UsersManager_ExceptionUserDoesNotExist');
        $this->api->logoutUser('foobar');
    }

    public function testLogoutUserNotSuperUserShouldFail()
    {
        FakeAccess::$superUser = false;
        $this->expectExceptionMessage('checkUserHasSuperUserAccess Fake exception');
        $this->api->logoutUser('foobar');
    }

    public function testLogoutUserAnonymousShouldFail()
    {
        $this->expectExceptionMessage('UsersManager_ExceptionEditAnonymous');
        $this->api->logoutUser('anonymous');
    }

    public function testLogoutUserEmptyLoginShouldFail()
    {
        $this->expectExceptionMessage('userlogin: General_ValidatorErrorEmptyValue');
        $this->api->logoutUser('');
    }

    public function testLogoutUserCollationEquivalentAnonymousLoginShouldFail()
    {
        DbHelper::createAnonymousUser();

        // "anonymoüs" is a distinct byte string from "anonymous" but resolves to the reserved
        // anonymous user under the database collation, so it must be treated as anonymous.
        $this->expectExceptionMessage('UsersManager_ExceptionEditAnonymous');
        $this->api->logoutUser('anonymoüs');
    }

    public function testLogoutUserDeleteSessionUserShouldNotThrowErrorIfNoSessionExists()
    {
        $this->api->addUser('userLogin2', 'password', 'userlogin2@password.com');
        $this->assertNull($this->api->logoutUser('userLogin2'));
    }

    public function testUpdateUser()
    {
        $capturedMails = [];
        Piwik::addAction('Mail.send', function (Mail $mail) use (&$capturedMails) {
            $capturedMails[] = $mail;
        });

        $identity             = FakeAccess::$identity;
        FakeAccess::$identity = $this->login; // ensure password will be checked against this user
        $this->api->updateUser($this->login, 'newPassword', 'email@example.com', false, $this->password);
        FakeAccess::$identity = $identity;

        $model = new Model();
        $user  = $model->getUser($this->login);

        self::assertSame('email@example.com', $user['email']);

        $passwordHelper = new Password();

        self::assertTrue($passwordHelper->verify(UsersManager::getPasswordHash('newPassword'), $user['password']));

        $subjects = array_map(function (Mail $mail) {
            return $mail->getSubject();
        }, $capturedMails);
        self::assertEquals([
                                'UsersManager_EmailChangeNotificationSubject', // sent twice to old email and new
                                'UsersManager_EmailChangeNotificationSubject',
                                'UsersManager_PasswordChangeNotificationSubject',
                            ], $subjects);
    }


    public function testUpdateUserFailsWhenEmailDomainNotAllowed()
    {
        $this->expectExceptionMessage('UsersManager_ErrorEmailDomainNotAllowed');

        $settings = StaticContainer::get(SystemSettings::class);
        $settings->allowedEmailDomains->setValue(['example.org', 'password.de', 'matomo.com']);

        $this->api->addUser('userLogin2', 'passwordtest12', 'userlogin2@password.de');

        $this->api->updateUser('userLogin2', false, 'email@example.com', false, 'passwordtest12');
    }

    public function testUpdateUserDoesNotSendEmailsIfTurnedOffInConfig()
    {
        Config::getInstance()->General['enable_update_users_email'] = 0;
        $capturedMails                                              = [];
        Piwik::addAction('Mail.send', function (Mail $mail) use (&$capturedMails) {
            $capturedMails[] = $mail;
        });

        $identity             = FakeAccess::$identity;
        FakeAccess::$identity = $this->login; // en
        $this->api->updateUser($this->login, 'newPassword2', 'email2@example.com', false, $this->password);
        FakeAccess::$identity = $identity;

        $subjects = array_map(function (Mail $mail) {
            return $mail->getSubject();
        }, $capturedMails);
        self::assertEquals([], $subjects);
    }


    public function testUpdateUserDoesNotSendEmailIfNoChangeAndDoesNotRequirePassword()
    {
        $capturedMails = [];
        Piwik::addAction('Mail.send', function (Mail $mail) use (&$capturedMails) {
            $capturedMails[] = $mail;
        });

        $identity             = FakeAccess::$identity;
        FakeAccess::$identity = $this->login; // en
        $this->api->updateUser($this->login, false, strtoupper($this->email));
        FakeAccess::$identity = $identity;

        self::assertEquals([], $capturedMails);
    }

    public function testUpdateUserDoesNotChangePasswordIfFalsey()
    {
        $model      = new Model();
        $userBefore = $model->getUser($this->login);

        $identity             = FakeAccess::$identity;
        FakeAccess::$identity = $this->login; // ensure password will be checked against this user
        $this->api->updateUser($this->login, false, 'email@example.com', false, $this->password);
        FakeAccess::$identity = $identity;

        $user = $model->getUser($this->login);

        self::assertSame($userBefore['password'], $user['password']);
        self::assertSame($userBefore['ts_password_modified'], $user['ts_password_modified']);
    }

    public function testUpdateUserFailsIfPasswordTooLong()
    {
        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('UsersManager_ExceptionInvalidPasswordTooLong');

        $this->api->updateUser(
            $this->login,
            str_pad('foo', UsersManager::PASSWORD_MAX_LENGTH + 1),
            'email@example.com',
            false,
            $this->password
        );
    }

    public function testUpdateUserFailsIfEmailExistsAsOtherUserUsername()
    {
        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('UsersManager_ExceptionEmailExistsAsLogin');

        $user2 = 'existed@example.com';
        $this->api->addUser($user2, 'password', 'userlogin2@password.de');

        $this->api->updateUser($this->login, $this->password, $user2, false, $this->password);
    }

    public function testUpdateCanUpdateUserEmailToOwnUsername()
    {
        $user2    = 'ownemail@example.com';
        $password = 'password';
        $this->api->addUser($user2, $password, 'ownemail_wrong@example.com');

        FakeAccess::$identity = $user2;
        $this->api->updateUser($user2, $password, $user2, false, $password);

        $user2Array = $this->api->getUser($user2);
        self::assertEquals($user2Array['email'], $user2);
    }

    public function testCannotCreateUserIfEmailExistsAsUsername()
    {
        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('UsersManager_ExceptionEmailExistsAsLogin');

        $user2 = 'existed@example.com';
        $this->api->addUser($user2, 'password', 'email@example.com');

        $this->api->addUser('user3', 'password', $user2);
    }

    public function testCannotCreateUserIfUsernameExistsAsEmail()
    {
        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('UsersManager_ExceptionLoginExistsAsEmail');

        $this->api->addUser($this->email, 'password', 'new_user@example.com');
    }

    public function testGetSitesAccessFromUserForSuperUser()
    {
        $user2 = 'userLogin2';
        $this->api->addUser($user2, 'password', 'userlogin2@password.de');

        // new user doesn't have access to anything
        $access = $this->api->getSitesAccessFromUser($user2);
        self::assertEmpty($access);

        $userUpdater = new UserUpdater();
        $userUpdater->setSuperUserAccessWithoutCurrentPassword($user2, true);

        // super user has admin access for every site
        $access   = $this->api->getSitesAccessFromUser($user2);
        $expected = [
            [
                'site'   => 1,
                'access' => 'admin',
            ],
            [
                'site'   => 2,
                'access' => 'admin',
            ],
            [
                'site'   => 3,
                'access' => 'admin',
            ],
        ];
        self::assertEquals($expected, $access);
    }

    public function testGetUsersPlusRoleShouldReturnNothingForAnonymousUser()
    {
        $this->addUserWithAccess('userLogin2', 'view', 1);
        $this->setCurrentUser('anonymous', 'view', 1);

        $users = $this->api->getUsersPlusRole(1);
        self::assertEquals([], $users);
        self::assertResultCountHeader(0);
    }

    public function testGetUsersPlusRoleShouldReturnSelfIfUserDoesNotHaveAdminAccessToSite()
    {
        $this->addUserWithAccess('userLogin2', 'view', 1);
        $this->setCurrentUser('userLogin2', 'view', 1);

        $users = $this->api->getUsersPlusRole(1);
        $this->cleanUsers($users);
        $expected = [
            [
                'login'            => 'userLogin2',
                'role'             => 'view',
                'capabilities'     => [],
                'email'            => 'userLogin2@password.de',
                'superuser_access' => '0',
            ],
        ];
        self::assertEquals($expected, $users);
        self::assertResultCountHeader(1);
    }

    public function testGetUsersPlusRoleShouldIgnoreOffsetIfLimitIsNotSupplied()
    {
        $this->addUserWithAccess('userLogin2', 'view', 1);
        $this->setCurrentUser('userLogin2', 'view', 1);

        $users = $this->api->getUsersPlusRole(1, $limit = null, $offset = 1);
        $this->cleanUsers($users);
        $expected = [
            [
                'login'            => 'userLogin2',
                'role'             => 'view',
                'capabilities'     => [],
                'email'            => 'userLogin2@password.de',
                'superuser_access' => '0',
            ],
        ];
        self::assertEquals($expected, $users);
        self::assertResultCountHeader(1);
    }

    public function testGetUsersPlusRoleShouldNotAllowSuperuserFilterIfUserIsNotSuperUser()
    {
        $this->addUserWithAccess('userLogin2', 'view', 1);
        $this->addUserWithAccess('userLogin3', 'superuser', 1);
        $this->setCurrentUser('userLogin2', 'view', 1);

        $users = $this->api->getUsersPlusRole(1, null, null, null, 'superuser');
        $this->cleanUsers($users);
        $expected = [
            [
                'login'            => 'userLogin2',
                'role'             => 'view',
                'capabilities'     => [],
                'email'            => 'userLogin2@password.de',
                'superuser_access' => '0',
            ],
        ];
        self::assertEquals($expected, $users);
        self::assertResultCountHeader(1);
    }

    public function testGetUsersPlusRoleShouldReturnAllUsersAndAccessIfUserHasAdminAccess()
    {
        $this->addUserWithAccess('userLogin2', 'admin', 1);
        $this->addUserWithAccess('userLogin3', 'view', 1);
        $this->addUserWithAccess('userLogin4', 'admin', 1);
        $this->addUserWithAccess('userLogin5', null, 1);
        $this->setCurrentUser('userLogin2', 'admin', 1);

        $users = $this->api->getUsersPlusRole(1);
        $this->cleanUsers($users);
        $expected = [
            [
                'login'            => 'userLogin2',
                'role'             => 'admin',
                'capabilities'     => [],
                'email'            => 'userLogin2@password.de',
                'superuser_access' => false,
            ],
            [
                'login'            => 'userLogin3',
                'role'             => 'view',
                'capabilities'     => [],
                'superuser_access' => false,
            ],
            [
                'login'            => 'userLogin4',
                'role'             => 'admin',
                'capabilities'     => [],
                'superuser_access' => false,
            ],
        ];
        self::assertEquals($expected, $users);
        self::assertResultCountHeader(3);
    }

    public function testGetUsersPlusRoleForAdminShouldLimitUsersToThoseWithAccessToSitesAsCurrentUsersAdminSites()
    {
        $this->addUserWithAccess('userLogin2', 'admin', [1, 2]);
        $this->addUserWithAccess('userLogin3', 'view', 1);
        $this->addUserWithAccess('userLogin4', 'admin', 1);
        $this->addUserWithAccess('userLogin5', null, [1, 2]);
        $this->api->setUserAccess('userLogin5', 'view', 2);
        $this->setCurrentUser('userLogin2', 'admin', [1, 2]);

        $users = $this->api->getUsersPlusRole(1);
        $this->cleanUsers($users);
        $expected = [
            [
                'login'            => 'userLogin2',
                'role'             => 'admin',
                'capabilities'     => [],
                'email'            => 'userLogin2@password.de',
                'superuser_access' => false,
            ],
            [
                'login'            => 'userLogin3',
                'role'             => 'view',
                'capabilities'     => [],
                'superuser_access' => false,
            ],
            [
                'login'            => 'userLogin4',
                'role'             => 'admin',
                'capabilities'     => [],
                'superuser_access' => false,
            ],
            [
                'login'            => 'userLogin5',
                'role'             => 'noaccess',
                'capabilities'     => [],
                'superuser_access' => false,
            ],
        ];
        self::assertEquals($expected, $users);
        self::assertResultCountHeader(4);
    }

    public function testGetUsersPlusRoleShouldReturnAllUsersAndAccessIfUserHasSuperuserAccess()
    {
        $this->addUserWithAccess('userLogin2', 'superuser', 1);
        $this->addUserWithAccess('userLogin3', 'view', 1);
        $this->addUserWithAccess('userLogin4', 'superuser', 1);
        $this->addUserWithAccess('userLogin5', null, 1);
        $this->setCurrentUser('userLogin2', 'superuser', 1);

        $users = $this->api->getUsersPlusRole(1);
        $this->cleanUsers($users);
        $expected = [
            [
                'login'            => 'userLogin',
                'email'            => 'userlogin@password.de',
                'superuser_access' => false,
                'role'             => 'noaccess',
                'capabilities'     => [],
                'uses_2fa'         => false,
            ],
            [
                'login'            => 'userLogin2',
                'email'            => 'userLogin2@password.de',
                'superuser_access' => true,
                'role'             => 'superuser',
                'capabilities'     => [],
                'uses_2fa'         => false,
            ],
            [
                'login'            => 'userLogin3',
                'email'            => 'userLogin3@password.de',
                'superuser_access' => false,
                'role'             => 'view',
                'capabilities'     => [],
                'uses_2fa'         => false,
            ],
            [
                'login'            => 'userLogin4',
                'email'            => 'userLogin4@password.de',
                'superuser_access' => true,
                'role'             => 'superuser',
                'capabilities'     => [],
                'uses_2fa'         => false,
            ],
            [
                'login'            => 'userLogin5',
                'email'            => 'userLogin5@password.de',
                'superuser_access' => false,
                'role'             => 'noaccess',
                'capabilities'     => [],
                'uses_2fa'         => false,
            ],
        ];
        self::assertEquals($expected, $users);
        self::assertResultCountHeader(5);
    }

    public function testGetUsersPlusRoleShouldFilterUsersByAccessCorrectly()
    {
        $this->addUserWithAccess('userLogin2', 'admin', 1);
        $this->addUserWithAccess('userLogin3', 'view', 1);
        $this->addUserWithAccess('userLogin4', 'superuser', 1);
        $this->addUserWithAccess('userLogin5', 'admin', 1);
        $this->addUserWithAccess('userLogin6', 'write', 1);
        $this->setCurrentUser('userLogin2', 'admin', 1);

        $users = $this->api->getUsersPlusRole(1, null, null, null, 'admin');
        $this->cleanUsers($users);
        $expected = [
            [
                'login'            => 'userLogin2',
                'role'             => 'admin',
                'capabilities'     => [],
                'email'            => 'userLogin2@password.de',
                'superuser_access' => false,
            ],
            [
                'login'            => 'userLogin5',
                'role'             => 'admin',
                'capabilities'     => [],
                'superuser_access' => false,
            ],
        ];
        self::assertEquals($expected, $users);
        self::assertResultCountHeader(2);

        // check new write role filtering works
        $users = $this->api->getUsersPlusRole(1, null, null, null, 'write');
        $this->cleanUsers($users);
        $expected = [
            ['login' => 'userLogin6', 'role' => 'write', 'capabilities' => [], 'superuser_access' => false],
        ];
        self::assertEquals($expected, $users);
        self::assertResultCountHeader(1);
    }

    public function testGetUsersPlusRoleShouldReturnUsersWithNoAccessCorrectly()
    {
        $this->addUserWithAccess('userLogin2', 'noaccess', 1);
        $this->addUserWithAccess('userLogin3', 'view', 1);
        $this->addUserWithAccess('userLogin4', 'superuser', 1);
        $this->addUserWithAccess('userLogin5', 'noaccess', 1);

        $users = $this->api->getUsersPlusRole(1, null, null, null, 'noaccess');
        $this->cleanUsers($users);
        $expected = [
            [
                'login'            => 'userLogin',
                'role'             => 'noaccess',
                'superuser_access' => false,
                'email'            => 'userlogin@password.de',
                'capabilities'     => [],
                'uses_2fa'         => false,
            ],
            [
                'login'            => 'userLogin2',
                'role'             => 'noaccess',
                'superuser_access' => false,
                'email'            => 'userLogin2@password.de',
                'capabilities'     => [],
                'uses_2fa'         => false,
            ],
            [
                'login'            => 'userLogin5',
                'role'             => 'noaccess',
                'superuser_access' => false,
                'email'            => 'userLogin5@password.de',
                'capabilities'     => [],
                'uses_2fa'         => false,
            ],
        ];
        self::assertEquals($expected, $users);
        self::assertResultCountHeader(3);
    }

    public function testGetUsersPlusRoleShouldSearchForSuperUsersCorrectly()
    {
        $this->addUserWithAccess('userLogin2', 'admin', 1);
        $userUpdater = new UserUpdater();
        $userUpdater->setSuperUserAccessWithoutCurrentPassword('userLogin2', true);
        $this->addUserWithAccess('userLogin3', 'view', 1);
        $this->addUserWithAccess('userLogin4', 'superuser', 1);
        $this->addUserWithAccess('userLogin5', null, 1);
        $this->setCurrentUser('userLogin2', 'superuser', 1);

        $users = $this->api->getUsersPlusRole(1, null, null, null, 'superuser');
        $this->cleanUsers($users);
        $expected = [
            [
                'login'            => 'userLogin2',
                'email'            => 'userLogin2@password.de',
                'superuser_access' => true,
                'role'             => 'superuser',
                'capabilities'     => [],
                'uses_2fa'         => false,
            ],
            [
                'login'            => 'userLogin4',
                'email'            => 'userLogin4@password.de',
                'superuser_access' => true,
                'role'             => 'superuser',
                'capabilities'     => [],
                'uses_2fa'         => false,
            ],
        ];
        self::assertEquals($expected, $users);
        self::assertResultCountHeader(2);
    }

    public function testGetUsersPlusRoleShouldSearchByTextCorrectly()
    {
        $this->addUserWithAccess('searchTextLogin', 'superuser', 1, 'someemail@email.com');
        $this->addUserWithAccess('userLogin2', 'view', 1, 'searchTextdef@email.com');
        $this->addUserWithAccess('userLogin3', 'superuser', 1, 'someemail2@email.com');
        $this->addUserWithAccess('userLogin4', null, 1);
        $this->setCurrentUser('searchTextLogin', 'superuser', 1);

        $users = $this->api->getUsersPlusRole(1, null, null, 'searchText');
        $this->cleanUsers($users);
        $expected = [
            [
                'login'            => 'searchTextLogin',
                'email'            => 'someemail@email.com',
                'superuser_access' => true,
                'role'             => 'superuser',
                'capabilities'     => [],
                'uses_2fa'         => false,
            ],
            [
                'login'            => 'userLogin2',
                'email'            => 'searchTextdef@email.com',
                'superuser_access' => false,
                'role'             => 'view',
                'capabilities'     => [],
                'uses_2fa'         => false,
            ],
        ];
        self::assertEquals($expected, $users);
        self::assertResultCountHeader(2);
    }

    public function testGetUsersPlusRoleShouldSearchByLoginIfUserHasAdminAccess()
    {
        $this->addUserWithAccess('userLogin2', 'admin', 1, 'manager@example.org');
        $this->addUserWithAccess('marketingLead', 'view', 1, 'lead@example.org');
        $this->addUserWithAccess('marketingAssistant', 'write', 1, 'assistant@example.org');
        $this->addUserWithAccess('salesLead', 'view', 1, 'marketing@example.org');
        $this->setCurrentUser('userLogin2', 'admin', 1);

        $users = $this->api->getUsersPlusRole(1, null, null, 'marketing');
        $this->cleanUsers($users);
        $expected = [
            [
                'login'            => 'marketingAssistant',
                'role'             => 'write',
                'capabilities'     => [],
                'superuser_access' => false,
            ],
            [
                'login'            => 'marketingLead',
                'role'             => 'view',
                'capabilities'     => [],
                'superuser_access' => false,
            ],
        ];
        self::assertEquals($expected, $users);
        self::assertResultCountHeader(2);

        $users = $this->api->getUsersPlusRole(1, 1, 1, 'marketing');
        self::assertEquals(['marketingLead'], array_column($users, 'login'));
        self::assertResultCountHeader(2);
    }

    public function testGetUsersPlusRoleShouldApplyLimitAndOffsetToSearchResultsIfUserHasSuperuserAccess()
    {
        $this->addUserWithAccess('userLogin2', 'superuser', 1);
        $this->addUserWithAccess('marketingLead', 'view', 1, 'lead@example.org');
        $this->addUserWithAccess('salesLead', 'view', 1, 'marketing@example.org');
        $this->addUserWithAccess('supportLead', 'view', 1, 'support@example.org');
        $this->setCurrentUser('userLogin2', 'superuser', 1);

        $users = $this->api->getUsersPlusRole(1, null, null, 'marketing');
        self::assertEquals(['marketingLead', 'salesLead'], array_column($users, 'login'));
        self::assertResultCountHeader(2);

        $users = $this->api->getUsersPlusRole(1, 1, 1, 'marketing');
        self::assertEquals(['salesLead'], array_column($users, 'login'));
        self::assertResultCountHeader(2);
    }

    public function testGetUsersPlusRoleShouldApplyLimitAndOffsetCorrectly()
    {
        $this->addUserWithAccess('searchTextLogin', 'superuser', 1, 'someemail@email.com');
        $this->addUserWithAccess('userLogin2', 'view', 1, 'searchTextdef@email.com');
        $this->addUserWithAccess('userLogin3', 'superuser', 1, 'someemail2@email.com');
        $this->addUserWithAccess('userLogin4', null, 1);
        $this->setCurrentUser('searchTextLogin', 'superuser', 1);

        $users = $this->api->getUsersPlusRole(1, $limit = 2, $offset = 1);
        $this->cleanUsers($users);
        $expected = [
            [
                'login'            => 'userLogin',
                'email'            => 'userlogin@password.de',
                'superuser_access' => false,
                'role'             => 'noaccess',
                'capabilities'     => [],
                'uses_2fa'         => false,
            ],
            [
                'login'            => 'userLogin2',
                'email'            => 'searchTextdef@email.com',
                'superuser_access' => false,
                'role'             => 'view',
                'capabilities'     => [],
                'uses_2fa'         => false,
            ],
        ];
        self::assertEquals($expected, $users);
        self::assertResultCountHeader(5);
    }

    public function testGetUsersPlusRoleDoesNotThrowWhenInviteExpiredAtIsCorrupted()
    {
        $this->api->inviteUser('pendingLoginTest', 'pendingLoginTest@matomo.org', 1);
        self::assertTrue($this->model->isPendingUser('pendingLoginTest'));

        // simulate a row corrupted by a bug that stored an out-of-range expiry date directly,
        // bypassing the API validation (eg. from before this validation existed)
        $this->model->updateUserFields('pendingLoginTest', ['invite_expired_at' => '0000-00-00 00:00:00']);

        $users = $this->api->getUsersPlusRole(1, null, 0, 'pendingLoginTest');

        self::assertCount(1, $users);
        self::assertEquals('pendingLoginTest', $users[0]['login']);
        self::assertEquals('expired', $users[0]['invite_status']);
    }

    public function testGetSitesAccessForUserShouldReturnAccessForUser()
    {
        $this->api->setUserAccess('userLogin', 'admin', [1]);
        $this->api->setUserAccess('userLogin', 'view', [2]);
        $this->api->setUserAccess('userLogin', 'view', [3]);

        $access   = $this->api->getSitesAccessForUser('userLogin');
        $expected = [
            ['idsite' => '1', 'site_name' => 'Piwik test', 'role' => 'admin', 'capabilities' => []],
            ['idsite' => '2', 'site_name' => 'Piwik test', 'role' => 'view', 'capabilities' => []],
            ['idsite' => '3', 'site_name' => 'Piwik test', 'role' => 'view', 'capabilities' => []],
        ];
        self::assertEquals($expected, $access);
        self::assertResultCountHeader(3);
    }

    public function testGetUserCapabilitiesAfterFilter()
    {
        $this->addUserWithAccess('userLoginCapabilities', 'view', 1, 'searchTextdef@email.com');
        $this->api->addCapabilities('userLoginCapabilities', 'tagmanager_write', 1);

        $access = $this->api->getSitesAccessForUser('userLoginCapabilities', null, 1, null, 'view');

        self::assertEquals(['tagmanager_write'], $access[0]['capabilities']);
        self::assertResultCountHeader(1);
    }

    public function testGetSitesAccessForUserShouldIgnoreOffsetIfLimitNotSupplied()
    {
        $this->api->setUserAccess('userLogin', 'admin', [1]);
        $this->api->setUserAccess('userLogin', 'view', [2]);
        $this->api->setUserAccess('userLogin', 'view', [3]);

        $access   = $this->api->getSitesAccessForUser('userLogin', $limit = null, $offset = 1);
        $expected = [
            ['idsite' => '1', 'site_name' => 'Piwik test', 'role' => 'admin', 'capabilities' => []],
            ['idsite' => '2', 'site_name' => 'Piwik test', 'role' => 'view', 'capabilities' => []],
            ['idsite' => '3', 'site_name' => 'Piwik test', 'role' => 'view', 'capabilities' => []],
        ];
        self::assertEquals($expected, $access);
        self::assertResultCountHeader(3);
    }

    public function testGetSitesAccessForUserShouldApplyLimitAndOffsetCorrectly()
    {
        $this->api->setUserAccess('userLogin', 'admin', [1]);
        $this->api->setUserAccess('userLogin', 'view', [2]);
        $this->api->setUserAccess('userLogin', 'view', [3]);

        $access   = $this->api->getSitesAccessForUser('userLogin', $limit = 2, $offset = 1);
        $expected = [
            ['idsite' => '2', 'site_name' => 'Piwik test', 'role' => 'view', 'capabilities' => []],
            ['idsite' => '3', 'site_name' => 'Piwik test', 'role' => 'view', 'capabilities' => []],
        ];
        self::assertEquals($expected, $access);
        self::assertResultCountHeader(3);
    }

    public function testGetSitesAccessForUserShouldSearchSitesCorrectly()
    {
        Fixture::createWebsite('2010-01-02 00:00:00');

        $this->api->setUserAccess('userLogin', 'admin', [1]);
        $this->api->setUserAccess('userLogin', 'view', [2]);
        $this->api->setUserAccess('userLogin', 'view', [3]);
        $this->api->setUserAccess('userLogin', 'view', [4]);

        SitesManagerAPI::getInstance()->updateSite(1, 'searchTerm site');
        SitesManagerAPI::getInstance()->updateSite(2, null, ['http://searchTerm.com']);
        SitesManagerAPI::getInstance()->updateSite(
            3,
            null,
            null,
            null,
            null,
            null,
            null,
            null,
            null,
            null,
            null,
            'the searchTerm group'
        );

        $access   = $this->api->getSitesAccessForUser('userLogin', null, null, 'searchTerm');
        $expected = [
            ['idsite' => '2', 'site_name' => 'Piwik test', 'role' => 'view', 'capabilities' => []],
            ['idsite' => '3', 'site_name' => 'Piwik test', 'role' => 'view', 'capabilities' => []],
            ['idsite' => '1', 'site_name' => 'searchTerm site', 'role' => 'admin', 'capabilities' => []],
        ];
        self::assertEquals($expected, $access);
        self::assertResultCountHeader(3);
    }

    public function testGetSitesAccessForUserShouldFilterByAccessCorrectly()
    {
        $this->api->setUserAccess('userLogin', 'admin', [1]);
        $this->api->setUserAccess('userLogin', 'view', [2]);
        $this->api->setUserAccess('userLogin', 'view', [3]);

        $access   = $this->api->getSitesAccessForUser('userLogin', null, null, null, 'view');
        $expected = [
            ['idsite' => '2', 'site_name' => 'Piwik test', 'role' => 'view', 'capabilities' => []],
            ['idsite' => '3', 'site_name' => 'Piwik test', 'role' => 'view', 'capabilities' => []],
        ];
        self::assertEquals($expected, $access);
        self::assertResultCountHeader(2);
    }

    public function testGetSitesAccessForUserShouldLimitSitesIfUserIsAdmin()
    {
        $this->addUserWithAccess('userLogin2', 'view', [1, 2, 3], 'userlogin2@email.com');

        $this->api->setUserAccess('userLogin', 'admin', [1, 2]);
        $this->api->setUserAccess('userLogin', 'view', [3]);

        $this->setCurrentUser('userLogin', 'admin', [1, 2]);

        $access   = $this->api->getSitesAccessForUser('userLogin2', null, null, null, 'view');
        $expected = [
            ['idsite' => '1', 'site_name' => 'Piwik test', 'role' => 'view', 'capabilities' => []],
            ['idsite' => '2', 'site_name' => 'Piwik test', 'role' => 'view', 'capabilities' => []],
        ];
        self::assertEquals($expected, $access);
        self::assertResultCountHeader(2);
    }

    public function testGetSitesAccessForUserShouldLimitSitesIfUserIsAdminAndStillSelectNoAccessSitesCorrectly()
    {
        $this->addUserWithAccess('userLogin2', 'view', [1], 'userlogin2@email.com');

        $this->api->setUserAccess('userLogin', 'admin', [1, 2, 3]);

        $this->setCurrentUser('userLogin', 'admin', [1, 2, 3]);

        $access   = $this->api->getSitesAccessForUser('userLogin2', null, null, null, 'noaccess');
        $expected = [
            ['idsite' => '2', 'site_name' => 'Piwik test', 'role' => 'noaccess', 'capabilities' => []],
            ['idsite' => '3', 'site_name' => 'Piwik test', 'role' => 'noaccess', 'capabilities' => []],
        ];
        self::assertEquals($expected, $access);
        self::assertResultCountHeader(2);
    }

    public function testGetSitesAccessForUserShouldSelectSitesCorrectlyIfAtLeastViewRequested()
    {
        $this->addUserWithAccess('userLogin2', 'view', [1], 'userlogin2@email.com');
        $this->api->setUserAccess('userLogin2', 'admin', [2]);

        $access   = $this->api->getSitesAccessForUser('userLogin2', null, null, null, 'some');
        $expected = [
            ['idsite' => '1', 'site_name' => 'Piwik test', 'role' => 'view', 'capabilities' => []],
            ['idsite' => '2', 'site_name' => 'Piwik test', 'role' => 'admin', 'capabilities' => []],
        ];
        self::assertEquals($expected, $access);
        self::assertResultCountHeader(2);
    }

    public function testGetSitesAccessForUserShouldReportIfUserHasNoAccessToSites()
    {
        $access   = $this->api->getSitesAccessForUser('userLogin');
        $expected = [
            ['idsite' => '1', 'site_name' => 'Piwik test', 'role' => 'noaccess', 'capabilities' => []],
            ['idsite' => '2', 'site_name' => 'Piwik test', 'role' => 'noaccess', 'capabilities' => []],
            ['idsite' => '3', 'site_name' => 'Piwik test', 'role' => 'noaccess', 'capabilities' => []],
        ];
        self::assertEquals($expected, $access);

        // test when search returns empty result
        $this->api->setUserAccess('userLogin', 'view', 1);

        $access   = $this->api->getSitesAccessForUser('userLogin', null, null, 'asdklfjds');
        $expected = [];
        self::assertEquals($expected, $access);
        self::assertResultCountHeader(0);
    }

    public function testSetUserAccessMultipleRolesCannotBeSet()
    {
        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('UsersManager_ExceptionMultipleRoleSet');

        $this->api->setUserAccess($this->login, ['view', 'admin'], [1]);
    }

    public function testSetUserAccessNeedsAtLeastOneRole()
    {
        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('UsersManager_ExceptionNoRoleSet');

        $this->api->setUserAccess($this->login, [TestCap2::ID], [1]);
    }

    public function testSetUserAccessNeedsAtLeastOneRoleAsString()
    {
        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('UsersManager_ExceptionAccessValues');

        $this->api->setUserAccess($this->login, TestCap2::ID, [1]);
    }

    public function testSetUserAccessInvalidCapability()
    {
        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('UsersManager_ExceptionAccessValues');

        $this->api->setUserAccess($this->login, ['admin', 'foobar'], [1]);
    }

    public function testSetUserAccessNeedsAtLeastOneRoleNoneGiven()
    {
        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('UsersManager_ExceptionNoRoleSet');

        $this->api->setUserAccess($this->login, [], [1]);
    }

    public function testSetUserAccessCannotSetAdminToAnonymous()
    {
        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('UsersManager_ExceptionAnonymousAccessNotPossible');

        $this->api->setUserAccess('anonymous', 'admin', [1]);
    }

    public function testSetUserAccessCannotSetWriteToAnonymous()
    {
        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('UsersManager_ExceptionAnonymousAccessNotPossible');

        $this->api->setUserAccess('anonymous', 'write', [1]);
    }

    public function testSetUserAccessCannotSetAdminToAnonymousUsingCollationEquivalentLogin()
    {
        DbHelper::createAnonymousUser();

        // "anonymoüs" is a distinct byte string from "anonymous", but the database matches logins
        // case- and accent-insensitively, so it resolves to the reserved anonymous user. The
        // anonymous restriction must still apply.
        $collationEquivalentLogin = 'anonymoüs';

        try {
            $this->api->setUserAccess($collationEquivalentLogin, 'admin', [1]);
            self::fail('Expected UsersManager_ExceptionAnonymousAccessNotPossible to be thrown');
        } catch (\Exception $e) {
            self::assertStringContainsString('UsersManager_ExceptionAnonymousAccessNotPossible', $e->getMessage());
        }

        // no access row must have been created for either representation of the anonymous login
        $access = $this->model->getSitesAccessFromUser('anonymous');
        self::assertSame([], $access);
        $access = $this->model->getSitesAccessFromUser($collationEquivalentLogin);
        self::assertSame([], $access);
    }

    public function testSetUserAccessCannotSetViewToAnonymousWithoutPassword()
    {
        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('UsersManager_ConfirmWithReAuthentication');

        $_GET['token_auth'] = 'anyToken';
        $_GET['force_api_session'] = 1;
        try {
            $this->api->setUserAccess('anonymous', 'view', [1]);
        } finally {
            unset($_GET['token_auth']);
            unset($_GET['force_api_session']);
        }
    }

    public function testSetUserAccessCannotSetAdminWithoutPasswordInSessionScope()
    {
        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('UsersManager_ConfirmWithReAuthentication');

        $_GET['token_auth'] = 'anyToken';
        $_GET['force_api_session'] = 1;
        try {
            $this->api->setUserAccess($this->login, Admin::ID, [1]);
        } finally {
            unset($_GET['token_auth']);
            unset($_GET['force_api_session']);
        }
    }

    public function testSetUserAccessCannotSetAdminWithIncorrectPasswordInSessionScope()
    {
        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('UsersManager_CurrentPasswordNotCorrect');

        $_GET['token_auth'] = 'anyToken';
        $_GET['force_api_session'] = 1;
        try {
            $this->api->setUserAccess($this->login, Admin::ID, [1], 'wrongPassword');
        } finally {
            unset($_GET['token_auth']);
            unset($_GET['force_api_session']);
        }
    }

    public function testSetUserAccessCannotSetAdminAsArrayWithoutPasswordInSessionScope()
    {
        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('UsersManager_ConfirmWithReAuthentication');

        $_GET['token_auth'] = 'anyToken';
        $_GET['force_api_session'] = 1;
        try {
            $this->api->setUserAccess($this->login, [Admin::ID, TestCap2::ID], [1]);
        } finally {
            unset($_GET['token_auth']);
            unset($_GET['force_api_session']);
        }
    }

    public function testSetUserAccessSetsAdminAsArrayWithCorrectPasswordInSessionScope()
    {
        $password = $this->createCurrentUser();

        $_GET['token_auth'] = 'anyToken';
        $_GET['force_api_session'] = 1;
        try {
            $this->api->setUserAccess($this->login, [Admin::ID, TestCap2::ID], [1], $password);
        } finally {
            unset($_GET['token_auth']);
            unset($_GET['force_api_session']);
        }

        // TestCap2 is included in the admin role, so only the admin role is stored
        self::assertEquals([Admin::ID], $this->getAccessInSite($this->login, 1));
    }

    public function testSetUserAccessSetsAdminWithCorrectPasswordInSessionScope()
    {
        $password = $this->createCurrentUser();

        $_GET['token_auth'] = 'anyToken';
        $_GET['force_api_session'] = 1;
        try {
            $this->api->setUserAccess($this->login, Admin::ID, [1], $password);
        } finally {
            unset($_GET['token_auth']);
            unset($_GET['force_api_session']);
        }

        self::assertEquals([Admin::ID], $this->getAccessInSite($this->login, 1));
    }

    public function testSetUserAccessSetsAdminWithoutPasswordWhenNotInSessionScope()
    {
        $this->api->setUserAccess($this->login, Admin::ID, [1]);

        self::assertEquals([Admin::ID], $this->getAccessInSite($this->login, 1));
    }

    public function testSetUserAccessSetsViewWithoutPasswordInSessionScope()
    {
        // the re-authentication requirement must not over-trigger: granting a non-admin role to a regular
        // user in the session scope still works without a password confirmation
        $_GET['token_auth'] = 'anyToken';
        $_GET['force_api_session'] = 1;
        try {
            $this->api->setUserAccess($this->login, View::ID, [1]);
        } finally {
            unset($_GET['token_auth']);
            unset($_GET['force_api_session']);
        }

        self::assertEquals([View::ID], $this->getAccessInSite($this->login, 1));
    }

    public function testAddUserDoesNotRequirePasswordWhenPostSessionFlagIsZeroEvenIfGetFlagIsOne()
    {
        $_GET['force_api_session'] = 1;
        $_POST['token_auth'] = 'postToken';
        $_POST['force_api_session'] = 0;

        try {
            $this->api->addUser('collisionUser', 'password', 'collision@example.com');
            self::assertTrue($this->model->userExists('collisionUser'));
        } finally {
            unset($_GET['force_api_session']);
            unset($_POST['token_auth']);
            unset($_POST['force_api_session']);
        }
    }

    public function testAddUserRequiresPasswordWhenPostSessionFlagIsOneEvenIfGetFlagIsZero()
    {
        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('UsersManager_ConfirmWithReAuthentication');

        $_GET['force_api_session'] = 0;
        $_POST['token_auth'] = 'postToken';
        $_POST['force_api_session'] = 1;

        try {
            $this->api->addUser('collisionUser2', 'password', 'collision2@example.com');
        } finally {
            unset($_GET['force_api_session']);
            unset($_POST['token_auth']);
            unset($_POST['force_api_session']);
        }
    }

    public function testSetUserAccessUserDoesNotExist()
    {
        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('UsersManager_ExceptionUserDoesNotExist');

        $this->api->setUserAccess('foobar', Admin::ID, [1]);
    }

    public function testSetUserAccessSetRoleAndCapabilities()
    {
        $access = [TestCap2::ID, View::ID, TestCap3::ID];
        $this->api->setUserAccess($this->login, $access, [1]);

        $access = $this->model->getSitesAccessFromUser($this->login);

        $expected = [
            ['site' => '1', 'access' => 'view'],
            ['site' => '1', 'access' => TestCap2::ID],
            ['site' => '1', 'access' => TestCap3::ID],
        ];
        self::assertEquals($expected, $access);
    }

    public function testSetUserAccessSetRoleAsString()
    {
        $this->api->setUserAccess($this->login, View::ID, [1]);

        $access = $this->model->getSitesAccessFromUser($this->login);
        self::assertEquals([['site' => '1', 'access' => 'view']], $access);
    }

    public function testSetUserAccessSetRoleAsArray()
    {
        $this->api->setUserAccess($this->login, [View::ID], [1]);

        $access = $this->model->getSitesAccessFromUser($this->login);
        self::assertEquals([['site' => '1', 'access' => 'view']], $access);
    }

    public function testAddCapabilitiesFailsWhenNotCapabilityIsGivenAsString()
    {
        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('UsersManager_ExceptionAccessValues');

        $this->api->addCapabilities($this->login, View::ID, [1]);
    }

    public function testAddCapabilitiesFailsWhenNotCapabilityIsGivenAsArray()
    {
        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('UsersManager_ExceptionAccessValues');

        $this->api->addCapabilities($this->login, [TestCap2::ID, View::ID], [1]);
    }

    public function testAddCapabilitiesFailsWhenUserDoesNotExist()
    {
        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('UsersManager_ExceptionUserDoesNotExist');

        $this->api->addCapabilities('foobar', [TestCap2::ID], [1]);
    }

    public function testAddCapabilitiesFailsWhenUsersAdminIsDisabled()
    {
        Config::getInstance()->General['enable_users_admin'] = 0;

        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('has been disabled');

        $this->api->addCapabilities($this->login, [TestCap2::ID], [1]);
    }

    public function testAddCapabilitiesDoesNotAddSameCapabilityTwice()
    {
        $addAccess = [TestCap2::ID, View::ID, TestCap3::ID];
        $this->api->setUserAccess($this->login, $addAccess, [1]);

        $access = $this->model->getSitesAccessFromUser($this->login);

        $expected = [
            ['site' => '1', 'access' => 'view'],
            ['site' => '1', 'access' => TestCap2::ID],
            ['site' => '1', 'access' => TestCap3::ID],
        ];
        self::assertEquals($expected, $access);

        $this->api->addCapabilities($this->login, [TestCap2::ID, TestCap3::ID], [1]);

        $access = $this->model->getSitesAccessFromUser($this->login);
        self::assertEquals($expected, $access);

        $this->api->addCapabilities($this->login, [TestCap2::ID, TestCap1::ID, TestCap3::ID], [1]);

        $expected[] = ['site' => '1', 'access' => TestCap1::ID];
        $access     = $this->model->getSitesAccessFromUser($this->login);
        self::assertEquals($expected, $access);
    }

    public function testAddCapabilitiesDoesNotAddCapabilityToUserWithNoRole()
    {
        self::expectException(\Exception::class);
        self::expectExceptionMessage('UsersManager_ExceptionNoCapabilitiesWithoutRole');

        $access = $this->model->getSitesAccessFromUser($this->login);

        self::assertEquals([], $access);

        $this->api->addCapabilities($this->login, array(TestCap2::ID, TestCap3::ID), array(1));
    }

    public function testAddCapabilitiesDoesNotAddCapabilitiesWhichAreIncludedInRoleAlready()
    {
        $this->api->setUserAccess($this->login, Write::ID, [1]);

        $access = $this->model->getSitesAccessFromUser($this->login);

        $expected = [
            ['site' => '1', 'access' => 'write'],
        ];
        self::assertEquals($expected, $access);

        $this->api->addCapabilities($this->login, [TestCap2::ID, TestCap3::ID], [1]);

        $expected[] = ['site' => '1', 'access' => TestCap3::ID];
        $access     = $this->model->getSitesAccessFromUser($this->login);

        // did not add TestCap2
        self::assertEquals($expected, $access);
    }

    public function testAddCapabilitiesDoesAddCapabilitiesWhichAreNotIncludedInRoleYetAlready()
    {
        $this->api->setUserAccess($this->login, Admin::ID, [1]);

        $access = $this->model->getSitesAccessFromUser($this->login);

        $expected = [
            ['site' => '1', 'access' => 'admin'],
        ];
        self::assertEquals($expected, $access);

        $this->api->addCapabilities($this->login, [TestCap2::ID, TestCap1::ID, TestCap3::ID], [1]);

        $access = $this->model->getSitesAccessFromUser($this->login);
        self::assertEquals($expected, $access);
    }

    public function testRemoveCapabilitiesFailsWhenNotCapabilityIsGivenAsString()
    {
        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('UsersManager_ExceptionAccessValues');

        $this->api->removeCapabilities($this->login, View::ID, [1]);
    }

    public function testRemoveCapabilitiesFailsWhenNotCapabilityIsGivenAsArray()
    {
        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('UsersManager_ExceptionAccessValues');

        $this->api->removeCapabilities($this->login, [TestCap2::ID, View::ID], [1]);
    }

    public function testRemoveCapabilitiesFailsWhenUserDoesNotExist()
    {
        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('UsersManager_ExceptionUserDoesNotExist');

        $this->api->removeCapabilities('foobar', [TestCap2::ID], [1]);
    }

    public function testRemoveCapabilitiesFailsWhenUsersAdminIsDisabled()
    {
        Config::getInstance()->General['enable_users_admin'] = 0;

        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('has been disabled');

        $this->api->removeCapabilities($this->login, [TestCap2::ID], [1]);
    }

    public function testRemoveCapabilities()
    {
        $addAccess = [View::ID, TestCap2::ID, TestCap3::ID, TestCap1::ID];
        $this->api->setUserAccess($this->login, $addAccess, [1]);

        $access = $this->getAccessInSite($this->login, 1);
        self::assertEquals($addAccess, $access);

        $this->api->removeCapabilities($this->login, [TestCap3::ID, TestCap2::ID], 1);

        $access = $this->getAccessInSite($this->login, 1);
        self::assertEquals([View::ID, TestCap1::ID], $access);
    }

    public function testSetSuperUserAccessFailsIfCurrentPasswordIsIncorrect()
    {
        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('UsersManager_CurrentPasswordNotCorrect');

        $this->api->setSuperUserAccess($this->login, true, 'asldfkjds');
    }


    public function testInviteUserInitialIdSiteMissing()
    {
        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('UsersManager_AddUserNoInitialAccessError');
        Request::processRequest(
            'UsersManager.inviteUser',
            [
                'userLogin'    => "testInviteUser",
                'email'        => "testInviteUser@example.com",
                'expiryInDays' => 7,
            ]
        );
    }

    public function testInviteUserFailsWhenDomainNotAllowed()
    {
        $this->expectExceptionMessage('UsersManager_ErrorEmailDomainNotAllowed');

        $settings = StaticContainer::get(SystemSettings::class);
        $settings->allowedEmailDomains->setValue(['example.org', 'matomo.com', 'password.de']);

        Request::processRequest(
            'UsersManager.inviteUser',
            [
                'userLogin' => 'foobar',
                'email' => 'foobar@matomo.org',
                'initialIdSite' => 1,
                'expiryInDays' => 7,
            ]
        );
    }

    public function testInviteUserInitialIdSiteError()
    {
        $this->expectException(\Exception::class);
        $this->expectExceptionMessage("An unexpected website was found in the request: website id was set to '10'");
        Request::processRequest(
            'UsersManager.inviteUser',
            [
                'userLogin'     => "testInviteUser",
                'email'         => "testInviteUser@example.com",
                'initialIdSite' => 10,
                'expiryInDays'  => 7,
            ]
        );
    }


    public function testInviteUserAsSuperUser()
    {
        $eventWasFired = false;
        $capturedMails = [];

        Piwik::addAction('Mail.send', function (Mail $mail) use (&$capturedMails) {
            $capturedMails[] = $mail;
        });

        EventDispatcher::getInstance()->addObserver(
            'UsersManager.inviteUser.end',
            function ($userLogin, $email) use (&$eventWasFired) {
                self::assertEquals('pendingLoginTest', $userLogin);
                self::assertEquals('pendingLoginTest@matomo.org', $email);
                $eventWasFired = true;
            }
        );

        $this->addUserWithAccess('test123', 'superuser', 1);
        $this->setCurrentUser('test123', 'superuser', 1);

        $this->api->inviteUser('pendingLoginTest', 'pendingLoginTest@matomo.org', 1);
        $isPending = $this->model->isPendingUser('pendingLoginTest');
        self::assertTrue($isPending);
        self::assertTrue($eventWasFired);

        self::assertCount(2, $capturedMails);
        self::assertInstanceOf(UserCreatedEmail::class, $capturedMails[0]);
        self::assertInstanceOf(UserInviteEmail::class, $capturedMails[1]);
    }

    public function testChangingEmailOfInvitedUserShouldResendInvitation()
    {
        Fixture::createSuperUser();
        $this->api->inviteUser('pendingLoginTest', 'pendingLoginTest@matomo.org', 1);
        $isPending = $this->model->isPendingUser('pendingLoginTest');
        self::assertTrue($isPending);

        $eventWasFired = false;
        $capturedMails = [];

        Piwik::addAction('Mail.send', function (Mail $mail) use (&$capturedMails) {
            $capturedMails[] = $mail;
        });

        EventDispatcher::getInstance()->addObserver(
            'UsersManager.inviteUser.end',
            function ($userLogin, $email) use (&$eventWasFired) {
                $eventWasFired = true;
            }
        );

        $this->api->updateUser('pendingLoginTest', false, 'pendingLoginTest2@matomo.org', false, Fixture::ADMIN_USER_PASSWORD);
        self::assertFalse($eventWasFired); // event should not be fired on email change
        self::assertCount(1, $capturedMails);
        self::assertInstanceOf(UserInviteEmail::class, $capturedMails[0]);
    }

    public function testInviteUserAsAdmin()
    {
        $this->addUserWithAccess('adminUser', 'admin', 1);
        $this->setCurrentUser('adminUser', 'admin', 1);

        $this->api->inviteUser('pendingLoginTest', 'pendingLoginTest@matomo.org', 1);
        $user = $this->model->isPendingUser('pendingLoginTest');
        self::assertTrue($user);
    }

    public function testGenerateInviteLinkRejectsAlreadyActiveUser()
    {
        // an account that has already accepted its invitation is not pending, so no invite link may be issued for it
        $this->api->addUser('activeUser', 'password', 'activeUser@matomo.org');

        self::expectException(\Exception::class);
        self::expectExceptionMessage('UsersManager_ExceptionUserDoesNotExist');

        $this->api->generateInviteLink('activeUser');
    }

    public function testResendInviteRejectsAlreadyActiveUser()
    {
        $this->api->addUser('activeUser', 'password', 'activeUser@matomo.org');

        self::expectException(\Exception::class);
        self::expectExceptionMessage('UsersManager_ExceptionUserDoesNotExist');

        $this->api->resendInvite('activeUser');
    }

    public function testGenerateInviteLinkFailsWhenTheInvitationIsAcceptedMidRequest()
    {
        $this->api->inviteUser('pendingLoginTest', 'pendingLoginTest@matomo.org', 1);

        $api = $this->buildApiInterleavedWith(function () {
            $this->acceptInvitationOutsideThisRequest('pendingLoginTest');
        });

        self::expectException(\Exception::class);
        self::expectExceptionMessage('UsersManager_ExceptionUserDoesNotExist');

        try {
            $api->generateInviteLink('pendingLoginTest');
        } finally {
            // no invitation may be written back onto an account that is already active
            $user = $this->model->getUser('pendingLoginTest');
            self::assertNull($user['invite_link_token']);
            self::assertNull($user['invite_expired_at']);
        }
    }

    public function testGenerateInviteLinkFailsWhenTheAccountIsRecreatedMidRequest()
    {
        $this->api->inviteUser('pendingLoginTest', 'pendingLoginTest@matomo.org', 1);

        $api = $this->buildApiInterleavedWith(function () {
            // the login is deleted and invited again, so the row is no longer the one that was read
            $this->model->deleteUser('pendingLoginTest');
            $this->api->inviteUser('pendingLoginTest', 'someone.else@matomo.org', 1);
        });

        self::expectException(\Exception::class);
        self::expectExceptionMessage('UsersManager_ExceptionUserDoesNotExist');

        try {
            $api->generateInviteLink('pendingLoginTest');
        } finally {
            // the caller must not end up holding a working link to an account it never read
            self::assertNull($this->model->getUser('pendingLoginTest')['invite_link_token']);
        }
    }

    public function testInviteUserRefusesWhenTheLoginIsTakenBySomeoneElseMidRequest()
    {
        $api = $this->buildApiInterleavedWith(function () {
            // a different person is given the login before this invitation reaches the database
            $this->api->inviteUser('pendingLoginTest', 'someone.else@matomo.org', 1);
        });

        $mailedTo = $this->captureMailRecipients();

        self::expectException(\Exception::class);
        self::expectExceptionMessage('UsersManager_ExceptionLoginExists');

        try {
            $api->inviteUser('pendingLoginTest', 'pendingLoginTest@matomo.org', 1);
        } finally {
            // the account holding the login keeps the invitation it was given, and the refused call
            // mailed nobody
            $user = $this->model->getUser('pendingLoginTest');
            self::assertSame('someone.else@matomo.org', $user['email']);
            self::assertNotSame($this->model->hashTokenAuth('reissuedToken'), $user['invite_token']);
            self::assertNotContains('pendingLoginTest@matomo.org', $mailedTo->getArrayCopy());
        }
    }

    public function testResendInviteFailsWhenTheInvitationIsAcceptedMidRequest()
    {
        $this->api->inviteUser('pendingLoginTest', 'pendingLoginTest@matomo.org', 1);

        $api = $this->buildApiInterleavedWith(function () {
            $this->acceptInvitationOutsideThisRequest('pendingLoginTest');
        });

        $mailedTo = $this->captureMailRecipients();

        self::expectException(\Exception::class);
        self::expectExceptionMessage('UsersManager_ExceptionUserDoesNotExist');

        try {
            $api->resendInvite('pendingLoginTest');
        } finally {
            // the account is active now, so no invitation may have been written back onto it or mailed
            $user = $this->model->getUser('pendingLoginTest');
            self::assertNull($user['invite_token']);
            self::assertNull($user['invite_expired_at']);
            self::assertCount(0, $mailedTo);
        }
    }

    public function testResendInviteFailsWhenTheAddressChangesMidRequest()
    {
        $this->api->inviteUser('pendingLoginTest', 'pendingLoginTest@matomo.org', 1);
        $originalToken = $this->model->getUser('pendingLoginTest')['invite_token'];

        $api = $this->buildApiInterleavedWith(function () {
            $this->model->updateUser('pendingLoginTest', false, 'moved@matomo.org');
        });

        $mailedTo = $this->captureMailRecipients();

        self::expectException(\Exception::class);
        self::expectExceptionMessage('UsersManager_ExceptionUserDoesNotExist');

        try {
            $api->resendInvite('pendingLoginTest');
        } finally {
            // an invitation must never be mailed to an address the account no longer has
            self::assertCount(0, $mailedTo);
            self::assertSame($originalToken, $this->model->getUser('pendingLoginTest')['invite_token']);
        }
    }

    public function testUpdateUserInvalidatesThePreviousInvitationWhenTheAddressChanges()
    {
        $this->api->inviteUser('pendingLoginTest', 'pendingLoginTest@matomo.org', 1);
        $this->model->updateUserFields('pendingLoginTest', [
            'invite_token' => $this->model->hashTokenAuth('mailedToTheOldAddress'),
        ]);

        API::$UPDATE_USER_REQUIRE_PASSWORD_CONFIRMATION = false;
        $this->api->updateUser('pendingLoginTest', false, 'moved@matomo.org');

        // the address cannot move without the invitation that was sent to it being replaced
        self::assertSame('moved@matomo.org', $this->model->getUser('pendingLoginTest')['email']);
        self::assertEmpty($this->model->getUserByInviteToken('mailedToTheOldAddress'));
    }

    public function testUpdateUserFailsWhenAPendingInvitationIsAcceptedMidRequest()
    {
        $this->api->inviteUser('pendingLoginTest', 'pendingLoginTest@matomo.org', 1);

        $api = $this->buildApiInterleavedWith(function () {
            $this->acceptInvitationOutsideThisRequest('pendingLoginTest');
        });

        API::$UPDATE_USER_REQUIRE_PASSWORD_CONFIRMATION = false;

        self::expectException(\Exception::class);
        self::expectExceptionMessage('UsersManager_ExceptionUserDoesNotExist');

        try {
            $api->updateUser('pendingLoginTest', false, 'moved@matomo.org');
        } finally {
            // the account is active now, so its address must not have changed
            self::assertSame('pendingLoginTest@matomo.org', $this->model->getUser('pendingLoginTest')['email']);
        }
    }

    public function testResendInviteFailsWhenTheInvitationIsAcceptedBeforeTheWrite()
    {
        $this->api->inviteUser('pendingLoginTest', 'pendingLoginTest@matomo.org', 1);

        $api = $this->buildApiAcceptedAfterTheAccountIsRead('pendingLoginTest');

        $mailedTo = $this->captureMailRecipients();

        self::expectException(\Exception::class);
        self::expectExceptionMessage('UsersManager_ExceptionUserDoesNotExist');

        try {
            $api->resendInvite('pendingLoginTest');
        } finally {
            // the account is active now, so no invitation may have been written back onto it or mailed
            $user = $this->model->getUser('pendingLoginTest');
            self::assertNull($user['invite_token']);
            self::assertNull($user['invite_expired_at']);
            self::assertCount(0, $mailedTo);
        }
    }

    public function testUpdateUserFailsWhenTheInvitationIsAcceptedBeforeTheWrite()
    {
        $this->api->inviteUser('pendingLoginTest', 'pendingLoginTest@matomo.org', 1);

        // updateUser() reads the account a second time after canonicalising the login; that is the read
        // whose values it writes with
        $api = $this->buildApiAcceptedAfterTheAccountIsRead('pendingLoginTest', 2);

        API::$UPDATE_USER_REQUIRE_PASSWORD_CONFIRMATION = false;

        self::expectException(\Exception::class);
        self::expectExceptionMessage('UsersManager_ExceptionUserDoesNotExist');

        try {
            $api->updateUser('pendingLoginTest', false, 'moved@matomo.org');
        } finally {
            // the account is active now, so its address must not have changed
            self::assertSame('pendingLoginTest@matomo.org', $this->model->getUser('pendingLoginTest')['email']);
        }
    }

    public function testUpdateUserLeavesAPendingInvitationAloneWhenThereIsNothingToWrite()
    {
        $this->api->inviteUser('pendingLoginTest', 'pendingLoginTest@matomo.org', 1);

        $before = $this->model->getUser('pendingLoginTest');

        API::$UPDATE_USER_REQUIRE_PASSWORD_CONFIRMATION = false;

        // nothing to change, so nothing is written; a conditional update that touches no column reports no
        // affected row, and treating that as a refusal would fail a call that is simply a no-op
        $this->api->updateUser('pendingLoginTest');

        self::assertSame($before, $this->model->getUser('pendingLoginTest'));
    }

    public function testUpdateUserDoesNotPutBackTheAddressOfAnInvitationReissuedMidRequest()
    {
        $this->api->inviteUser('pendingLoginTest', 'pendingLoginTest@matomo.org', 1);

        $realModel = new Model();
        $reads = 0;
        $reissued = false;

        $model = $this->getMockBuilder(Model::class)->onlyMethods(['getUser'])->getMock();

        $model->method('getUser')->willReturnCallback(
            function ($login) use ($realModel, &$reads, &$reissued) {
                $row = $realModel->getUser($login);

                // updateUser() reads the account a second time after canonicalising the login; that is the
                // read it writes with, so another request moves the invitation to a different address and
                // rotates the token just after it
                if ($login === 'pendingLoginTest' && ++$reads === 2) {
                    $reissued = $realModel->reissueInviteTokenForPendingUser(
                        'pendingLoginTest',
                        'reissuedToken',
                        $row['invite_token'],
                        'pendingLoginTest@matomo.org',
                        'moved@matomo.org',
                        7
                    );
                }

                return $row;
            }
        );

        $api = new API($model, new UserAccessFilter($model, StaticContainer::get(Access::class)), new Password());
        API::$UPDATE_USER_REQUIRE_PASSWORD_CONFIRMATION = false;

        $refused = false;

        try {
            $api->updateUser('pendingLoginTest', 'Password111!');
        } catch (\Exception $e) {
            $refused = true;
            self::assertStringContainsString('UsersManager_ExceptionUserDoesNotExist', $e->getMessage());
        }

        self::assertTrue($reissued, 'the invitation was never reissued, so the test asserted nothing');
        self::assertTrue($refused, 'expected updateUser to refuse the write');

        // the live invitation was sent to the new address, so the account must not be holding the old one
        $user = $this->model->getUser('pendingLoginTest');
        self::assertSame('moved@matomo.org', $user['email']);
        self::assertSame($this->model->hashTokenAuth('reissuedToken'), $user['invite_token']);
    }

    public function testUpdateUserDoesNotOverwriteThePasswordOfAnInvitationAcceptedMidRequest()
    {
        $this->api->inviteUser('pendingLoginTest', 'pendingLoginTest@matomo.org', 1);

        $realModel = new Model();
        $model = $this->getMockBuilder(Model::class)
            ->onlyMethods(['reissueInviteTokenForPendingUser'])
            ->getMock();

        $model->method('reissueInviteTokenForPendingUser')->willReturnCallback(
            function (...$args) use ($realModel) {
                $reissued = $realModel->reissueInviteTokenForPendingUser(...$args);

                // the invitation is redeemed the moment it has been reissued
                $this->acceptInvitationOutsideThisRequest('pendingLoginTest');

                return $reissued;
            }
        );

        $api = new API($model, new UserAccessFilter($model, StaticContainer::get(Access::class)), new Password());

        API::$UPDATE_USER_REQUIRE_PASSWORD_CONFIRMATION = false;

        try {
            $api->updateUser('pendingLoginTest', 'Password111!', 'moved@matomo.org');
        } catch (\Exception $e) {
            // whether the call refuses is not the point; what it left behind is
        }

        // the account is active now, so no password chosen for a pending user may land on it
        $user = $this->model->getUser('pendingLoginTest');
        self::assertSame('acceptedPassword', $user['password']);
        self::assertNull($user['invite_token']);
    }

    /**
     * Builds an API whose invite token generation runs $duringWrite first, so that it changes the row
     * between the pending check and the write that follows it.
     */
    private function buildApiInterleavedWith(callable $duringWrite): API
    {
        $interleavedModel = $this->getMockBuilder(Model::class)
            ->onlyMethods(['generateRandomInviteToken'])
            ->getMock();

        $interleavedModel->method('generateRandomInviteToken')
            ->willReturnCallback(function () use ($duringWrite) {
                $duringWrite();

                return 'reissuedToken';
            });

        return new API($interleavedModel, new UserAccessFilter($interleavedModel, StaticContainer::get(Access::class)), new Password());
    }

    /**
     * Builds an API that redeems $userLogin's invitation the moment the account has been read, so the caller
     * goes on to write holding a row that is no longer pending.
     *
     * $afterRead says which read the redemption follows, because some paths look the account up more than
     * once before writing: updateUser() canonicalises the login first, so its own read is the second.
     */
    private function buildApiAcceptedAfterTheAccountIsRead(string $userLogin, int $afterRead = 1): API
    {
        $realModel = new Model();
        $reads = 0;
        $redeemed = false;

        $model = $this->getMockBuilder(Model::class)->onlyMethods(['getUser'])->getMock();

        $model->method('getUser')->willReturnCallback(
            function ($login) use ($realModel, $userLogin, $afterRead, &$reads, &$redeemed) {
                $row = $realModel->getUser($login);

                if ($login === $userLogin && ++$reads === $afterRead) {
                    $this->acceptInvitationOutsideThisRequest($userLogin);
                    $redeemed = true;
                }

                return $row;
            }
        );

        // If the caller stops reading the account as often as it used to, the redemption lands somewhere
        // it was never meant to and the test would pass without exercising anything. Say so instead.
        $this->interleavesToAssert[] = function () use (&$redeemed, $userLogin, $afterRead) {
            self::assertTrue(
                $redeemed,
                sprintf('the invitation of %s was never redeemed on read %d, so the test asserted nothing', $userLogin, $afterRead)
            );
        };

        return new API($model, new UserAccessFilter($model, StaticContainer::get(Access::class)), new Password());
    }

    /**
     * Redeems $userLogin's invitation the way the acceptance page does, outside the call under test.
     */
    private function acceptInvitationOutsideThisRequest(string $userLogin): void
    {
        $this->model->updateUserFields($userLogin, [
            'invite_token' => $this->model->hashTokenAuth('acceptedInviteToken'),
        ]);

        self::assertTrue($this->model->consumeInviteToken($userLogin, 'acceptedInviteToken', 'acceptedPassword'));
    }

    private function captureMailRecipients(): \ArrayObject
    {
        $recipients = new \ArrayObject();

        Piwik::addAction('Mail.send', function (Mail $mail) use ($recipients) {
            foreach (array_keys($mail->getRecipients()) as $address) {
                $recipients[] = $address;
            }
        });

        return $recipients;
    }

    public function testInviteUserAsAdminForAnotherSiteDoesntWork()
    {
        self::expectException(\Exception::class);

        $this->addUserWithAccess('adminUser', 'admin', 1);
        $this->setCurrentUser('adminUser', 'admin', 1);

        $this->api->inviteUser('pendingLoginTest', 'pendingLoginTest@matomo.org', 2);
    }

    public function testInviteUserAsWriteUserNotAllowed()
    {
        self::expectException(NoAccessException::class);

        $this->addUserWithAccess('anyUser', 'write', 1);
        $this->setCurrentUser('anyUser', 'write', 1);

        $this->api->inviteUser('pendingLoginTest', 'pendingLoginTest@matomo.org', 1);
    }

    public function testInviteUserAsUserNotAllowed()
    {
        self::expectException(NoAccessException::class);

        $this->addUserWithAccess('anyUser', 'view', 1);
        $this->setCurrentUser('anyUser', 'view', 1);

        $this->api->inviteUser('pendingLoginTest', 'pendingLoginTest@matomo.org', 1);
    }

    public function testInviteUserExpiredInGivenDays()
    {
        Date::$now   = time(); // freeze time, so it doesn't change between inviting user and comparing the time
        $expiredDays = 10;
        $this->api->inviteUser('pendingLoginTest', 'pendingLoginTest@matomo.org', 1, $expiredDays);
        $user    = $this->model->getUser('pendingLoginTest');
        $expired = Date::factory($user['invite_expired_at'])->getTimestamp();
        $now     = Date::now()->getTimestamp();
        $diff    = $expired - $now;
        self::assertEquals($expiredDays, $diff / 3600 / 24);
    }

    public function testInviteUserFailsWhenExpiryInDaysIsTooHigh()
    {
        self::expectException(\Exception::class);
        self::expectExceptionMessage('UsersManager_ExpiryInDays');

        $this->api->inviteUser('pendingLoginTest', 'pendingLoginTest@matomo.org', 1, 99999);
    }

    public function testInviteUserFailsWhenExpiryInDaysIsNegative()
    {
        self::expectException(\Exception::class);
        self::expectExceptionMessage('UsersManager_ExpiryInDays');

        $this->api->inviteUser('pendingLoginTest', 'pendingLoginTest@matomo.org', 1, -5);
    }

    public function testInviteUserDoesNotCreateUserWhenExpiryInDaysIsTooHigh()
    {
        try {
            $this->api->inviteUser('pendingLoginTest', 'pendingLoginTest@matomo.org', 1, 99999);
            self::fail('Expected exception was not thrown');
        } catch (\Exception $e) {
            // expected, asserted in testInviteUserFailsWhenExpiryInDaysIsTooHigh()
        }

        self::assertFalse($this->model->isPendingUser('pendingLoginTest'));
    }

    public function testResendInviteAsSuperUser()
    {
        $this->api->inviteUser('pendingLoginTest', 'pendingLoginTest@matomo.org', 1);
        $user = $this->model->isPendingUser('pendingLoginTest');
        self::assertTrue($user);

        $eventWasFired = false;

        EventDispatcher::getInstance()->addObserver(
            'UsersManager.inviteUser.resendInvite',
            function ($userLogin) use (&$eventWasFired) {
                self::assertEquals('pendingLoginTest', $userLogin);
                $eventWasFired = true;
            }
        );

        $this->api->resendInvite('pendingLoginTest', true);
        self::assertTrue($eventWasFired);
    }

    public function testResendInviteFailsIfUserNotPending()
    {
        self::expectException(\Exception::class);
        self::expectExceptionMessage('UsersManager_ExceptionUserDoesNotExist');

        $this->api->resendInvite('notExistingUser');
    }

    public function testResendInviteFailsWhenExpiryInDaysIsTooHigh()
    {
        $this->api->inviteUser('pendingLoginTest', 'pendingLoginTest@matomo.org', 1);

        self::expectException(\Exception::class);
        self::expectExceptionMessage('UsersManager_ExpiryInDays');

        $this->api->resendInvite('pendingLoginTest', 99999);
    }

    public function testGenerateInviteLinkFailsWhenExpiryInDaysIsTooHigh()
    {
        $this->api->inviteUser('pendingLoginTest', 'pendingLoginTest@matomo.org', 1);

        self::expectException(\Exception::class);
        self::expectExceptionMessage('UsersManager_ExpiryInDays');

        $this->api->generateInviteLink('pendingLoginTest', 99999);
    }

    public function testResendInviteAsInviterWithAdminAccess()
    {
        $this->addUserWithAccess('adminUser', 'admin', 1);
        $this->setCurrentUser('adminUser', 'admin', 1);

        $this->api->inviteUser('pendingLoginTest', 'pendingLoginTest@matomo.org', 1);
        $user = $this->model->isPendingUser('pendingLoginTest');
        self::assertTrue($user);

        $eventWasFired = false;

        EventDispatcher::getInstance()->addObserver(
            'UsersManager.inviteUser.resendInvite',
            function ($userLogin) use (&$eventWasFired) {
                self::assertEquals('pendingLoginTest', $userLogin);
                $eventWasFired = true;
            }
        );

        $this->api->resendInvite('pendingLoginTest', 1);
        self::assertTrue($eventWasFired);
    }

    public function testResendInviteFailsAsInviterWithoutAdminAccess()
    {
        self::expectException(NoAccessException::class);

        $this->addUserWithAccess('adminUser', 'write', 1);

        // fake admin access for inviting the user
        $this->setCurrentUser('adminUser', 'admin', 1);

        $this->api->inviteUser('pendingLoginTest', 'pendingLoginTest@matomo.org', 1);
        $user = $this->model->isPendingUser('pendingLoginTest');
        self::assertTrue($user);

        // degraded to write access
        $this->setCurrentUser('adminUser', 'admin', []);
        $this->setCurrentUser('adminUser', 'write', 1);

        $this->api->resendInvite('pendingLoginTest');
    }

    public function testResendInviteFailsAsNotInvitingAdmin()
    {
        self::expectException(NoAccessException::class);
        self::expectExceptionMessage('UsersManager_ExceptionResendInviteDenied');

        $this->addUserWithAccess('adminUser', 'admin', 1);
        $this->addUserWithAccess('anotherAdminUser', 'admin', 1);

        $this->setCurrentUser('adminUser', 'admin', 1);

        $this->api->inviteUser('pendingLoginTest', 'pendingLoginTest@matomo.org', 1);
        $user = $this->model->isPendingUser('pendingLoginTest');
        self::assertTrue($user);

        // another admin tries to resend invite
        $this->setCurrentUser('anotherAdminUser', 'admin', 1);

        $this->api->resendInvite('pendingLoginTest', 1);
    }

    public function testInvitedUserCanBeRemovedBySuperUser()
    {
        Fixture::createSuperUser();
        $this->addUserWithAccess('adminUser', 'admin', 1);
        $this->setCurrentUser('adminUser', 'admin', 1);

        $this->api->inviteUser('pendingLoginTest', 'pendingLoginTest@matomo.org', 1);
        $user = $this->model->isPendingUser('pendingLoginTest');
        self::assertTrue($user);

        $this->setCurrentUser('superUserLogin', 'superuser', 1);

        $this->api->deleteUser('pendingLoginTest');
        self::assertEmpty($this->model->getUser('pendingLoginTest'));
    }

    public function testInvitedUserCanBeRemovedByInviter()
    {
        Fixture::createSuperUser();
        $this->addUserWithAccess('adminUser', 'admin', 1);
        $this->setCurrentUser('adminUser', 'admin', 1);

        $this->api->inviteUser('pendingLoginTest', 'pendingLoginTest@matomo.org', 1);
        $user = $this->model->isPendingUser('pendingLoginTest');
        self::assertTrue($user);

        $this->api->deleteUser('pendingLoginTest');
        self::assertEmpty($this->model->getUser('pendingLoginTest'));
    }

    public function testInvitedUserCanNOTBeRemovedByOtherAdmin()
    {
        self::expectException(\Exception::class);
        self::expectExceptionMessage('UsersManager_ExceptionUserDoesNotExist');

        $this->addUserWithAccess('adminUser', 'admin', 1);
        $this->addUserWithAccess('adminUser2', 'admin', 1);
        $this->setCurrentUser('adminUser', 'admin', 1);

        $this->api->inviteUser('pendingLoginTest', 'pendingLoginTest@matomo.org', 1);
        $user = $this->model->isPendingUser('pendingLoginTest');
        self::assertTrue($user);

        $this->setCurrentUser('adminUser2', 'admin', 1);

        $this->api->deleteUser('pendingLoginTest');
    }

    private function createCurrentUser()
    {
        $identity = FakeAccess::$identity;
        FakeAccess::$identity = 'someOtherUser';

        $password = 'testpwd';

        try {
            $this->api->addUser($identity, $password, 'currentuser@example.com');
        } finally {
            FakeAccess::$identity = $identity;
        }

        return $password;
    }

    private function getAccessInSite($login, $idSite)
    {
        $access = $this->model->getSitesAccessFromUser($login);
        $ids    = [];
        foreach ($access as $entry) {
            if ($entry['site'] == $idSite) {
                $ids[] = $entry['access'];
            }
        }
        return $ids;
    }

    public function provideContainerConfig()
    {
        return [
            'Piwik\Access'                       => new FakeAccess(),
            'usersmanager.user_preference_names' => \Piwik\DI::add(
                [
                    'randomDoesNotExist',
                    'RandomNOTREQUESTED',
                    'preferenceName',
                ]
            ),
            'observers.global'                   => \Piwik\DI::add(
                [
                    [
                        'Access.Capability.addCapabilities',
                        \Piwik\DI::value(function (&$capabilities) {
                            $capabilities[] = new TestCap1();
                            $capabilities[] = new TestCap2();
                            $capabilities[] = new TestCap3();
                        }),
                    ],
                ]
            ),
        ];
    }

    private function addUserWithAccess($username, $accessLevel, $idSite, $email = null)
    {
        $this->api->addUser($username, 'password', $email ?: "$username@password.de");
        if ($accessLevel == 'superuser') {
            $userUpdater = new UserUpdater();
            $userUpdater->setSuperUserAccessWithoutCurrentPassword($username, true);
        } elseif ($accessLevel) {
            $this->api->setUserAccess($username, $accessLevel, $idSite);
        }
    }

    public function setCurrentUser($username, $accessLevel, $idSite)
    {
        FakeAccess::$identity  = $username;
        FakeAccess::$superUser = $accessLevel == 'superuser';
        if ($accessLevel == 'view') {
            FakeAccess::$idSitesView = is_array($idSite) ? $idSite : [$idSite];
        } elseif ($accessLevel == 'admin') {
            FakeAccess::$idSitesAdmin = is_array($idSite) ? $idSite : [$idSite];
        } elseif ($accessLevel == 'write') {
            FakeAccess::$idSitesWrite = is_array($idSite) ? $idSite : [$idSite];
        }
    }

    private static function assertResultCountHeader($expected)
    {
        self::assertArrayHasKey('X-Matomo-Total-Results', Common::$headersSentInTests, 'X-Matomo-Total-Results header not sent');
        self::assertEquals($expected, Common::$headersSentInTests['X-Matomo-Total-Results']);
    }

    private function cleanUsers(&$users)
    {
        foreach ($users as &$user) {
            unset($user['date_registered']);
            unset($user['invite_expired_at']);
            unset($user['invite_accept_at']);
            unset($user['invite_token']);
            unset($user['invite_link_token']);
            unset($user['invite_status']);
            unset($user['invited_by']);
        }
    }
}
