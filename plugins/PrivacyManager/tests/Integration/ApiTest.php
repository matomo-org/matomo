<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\PrivacyManager\tests\Integration;

use Exception;
use Piwik\Access;
use Piwik\Config;
use Piwik\Container\StaticContainer;
use Piwik\NoAccessException;
use Piwik\Option;
use Piwik\Piwik;
use Piwik\Policy\CnilPolicy;
use Piwik\Settings\PolicyEnforcementState;
use Piwik\Plugins\PrivacyManager\API;
use Piwik\Plugins\PrivacyManager\PrivacyManager;
use Piwik\Plugins\PrivacyManager\Settings\ConsentAwareAnalytics;
use Piwik\Plugins\PrivacyManager\Settings\IPAnonymisation;
use Piwik\Plugins\PrivacyManager\Settings\IpAddressMaskLength;
use Piwik\Plugins\PrivacyManager\Settings\ReportRetention;
use Piwik\Tests\Framework\Fixture;
use Piwik\Tests\Framework\Mock\FakeAccess;
use Piwik\Tests\Framework\TestCase\IntegrationTestCase;

/**
 * @group PrivacyManager
 * @group ApiTest
 * @group Api
 * @group Plugins
 */
class ApiTest extends IntegrationTestCase
{
    /**
     * @var API
     */
    private $api;

    /**
     * @var int
     */
    private $siteId;

    public function setUp(): void
    {
        parent::setUp();

        Fixture::createSuperUser();
        $this->siteId = Fixture::createWebsite('2014-01-01 01:02:03');
        $this->api = API::getInstance();
    }

    public function testSetComplianceStatusThrowsExceptionIfInvalidComplianceType(): void
    {
        $this->expectExceptionMessage('Invalid compliance type');
        $this->api->setComplianceStatus(
            (string) $this->siteId,
            'egg',
            true
        );
    }

    public function testSetComplianceStatusThrowsExceptionIfUserDoesntHaveSuperAdmin(): void
    {
        $fakeAccess = StaticContainer::getContainer()->get(Access::class);
        $fakeAccess->setSuperUserAccess(false);

        $this->expectException(NoAccessException::class);

        $this->api->setComplianceStatus(
            (string) $this->siteId,
            'cnil_v1',
            true
        );
    }

    public function testSetComplianceStatusReturnsTheNewStateIfEnabled(): void
    {
        $complianceType = 'cnil_v1';

        $result = $this->api->setComplianceStatus(
            (string) $this->siteId,
            $complianceType,
            true
        );

        $complianceStatus = $this->api->getComplianceStatus($this->siteId, $complianceType);
        $this->assertTrue($complianceStatus['complianceModeEnforced']);
    }

    public function testSetComplianceStatusDoesNotRequirePasswordWhenPostSessionFlagIsZeroEvenIfGetFlagIsOne(): void
    {
        $_GET['force_api_session'] = 1;
        $_POST['token_auth'] = 'postToken';
        $_POST['force_api_session'] = 0;

        try {
            $result = $this->api->setComplianceStatus(
                (string) $this->siteId,
                'cnil_v1',
                true
            );

            $this->assertTrue($result);
        } finally {
            unset($_GET['force_api_session']);
            unset($_POST['token_auth']);
            unset($_POST['force_api_session']);
        }
    }

    public function testSetComplianceStatusRequiresPasswordWhenPostSessionFlagIsOneEvenIfGetFlagIsZero(): void
    {
        $this->expectException(Exception::class);
        $this->expectExceptionMessage('UsersManager_ConfirmWithReAuthentication');

        $_GET['force_api_session'] = 0;
        $_POST['token_auth'] = 'postToken';
        $_POST['force_api_session'] = 1;

        try {
            $this->api->setComplianceStatus(
                (string) $this->siteId,
                'cnil_v1',
                true
            );
        } finally {
            unset($_GET['force_api_session']);
            unset($_POST['token_auth']);
            unset($_POST['force_api_session']);
        }
    }

    public function testIpAddressMaskLengthComplianceUsesCurrentMaskLengthWhenIpAnonymizationIsDisabled(): void
    {
        $anonymizeIp = true;
        $maskLength = 3;
        $this->api->setAnonymizeIpSettings(
            $anonymizeIp,
            $maskLength,
            true
        );

        $this->assertSame(3, IpAddressMaskLength::getCustomValue());
        $this->assertTrue(IpAddressMaskLength::isCompliant(CnilPolicy::class, $this->siteId));

        $anonymizeIp = false;
        $this->api->setAnonymizeIpSettings(
            $anonymizeIp,
            $maskLength,
            true
        );

        $this->assertSame($maskLength, IpAddressMaskLength::getCustomValue());
        $this->assertFalse(IpAddressMaskLength::isCompliant(CnilPolicy::class, $this->siteId));
    }

    public function testSetDeleteLogsSettingsKeepsTheStoredRetentionWhileAPolicyCapsIt(): void
    {
        // what the user had configured before any policy applied
        $this->api->setDeleteLogsSettings(1, 1000, Fixture::ADMIN_USER_PASSWORD);
        $this->assertSame(1000, (int) Option::get('delete_logs_older_than'));

        CnilPolicy::setActiveStatus(null, true);

        try {
            // the field is pre-filled with the capped value the policy puts in effect and the form
            // posts it back whether or not it was touched, so storing it would lose the user's own
            $this->api->setDeleteLogsSettings(1, 759, Fixture::ADMIN_USER_PASSWORD);

            $this->assertSame(1000, (int) Option::get('delete_logs_older_than'));
        } finally {
            CnilPolicy::setActiveStatus(null, false);
        }
    }

    public function testSetDeleteLogsSettingsStoresARetentionStricterThanThePolicyRequires(): void
    {
        $this->api->setDeleteLogsSettings(1, 1000, Fixture::ADMIN_USER_PASSWORD);

        CnilPolicy::setActiveStatus(null, true);

        try {
            // keeping data for less than the cap is the user's own choice and has to be kept
            $this->api->setDeleteLogsSettings(1, 180, Fixture::ADMIN_USER_PASSWORD);

            $this->assertSame(180, (int) Option::get('delete_logs_older_than'));
        } finally {
            CnilPolicy::setActiveStatus(null, false);
        }
    }

    public function testEnforcingOtherSettingsForAllWebsitesLeavesRawDataDeletionAlone(): void
    {
        $this->enableGranularComplianceFeature();
        $this->configureRawDataDeletion(false, 1000);

        $this->api->setCompliancePolicySettings('all', 'cnil_v1', ['PrivacyManager.IPAnonymisation' => 1]);
        $this->api->setCompliancePolicySettings('all', 'cnil_v1', ['PrivacyManager.ReportRetention' => 0]);

        $this->assertRawDataDeletion(false, 1000);
    }

    public function testEnforcingRawDataRetentionForASingleWebsiteLeavesRawDataDeletionAlone(): void
    {
        $this->enableGranularComplianceFeature();
        $this->configureRawDataDeletion(false, 1000);

        $payload = $this->api->setCompliancePolicySettings(
            $this->siteId,
            'cnil_v1',
            ['PrivacyManager.ReportRetention' => 1]
        );
        $this->api->enforceCompliancePolicySettings($this->siteId, 'cnil_v1');
        $this->api->setComplianceStatus((string) $this->siteId, 'cnil_v1', true);

        // deletion is instance wide, turning it on would delete the raw data of every other website
        $this->assertRawDataDeletion(false, 1000);
        $this->assertSame('non_compliant', $this->getSettingsById($payload)['PrivacyManager.ReportRetention']['status']);
    }

    public function testAnAlreadyActivePolicyDoesNotTurnOnRawDataDeletion(): void
    {
        $this->enableGranularComplianceFeature();
        $this->configureRawDataDeletion(false, 1000);

        // the state of an instance that enforced the policy before deletion was tied to it
        CnilPolicy::setActiveStatus(null, true);

        try {
            $this->assertRawDataDeletion(false, 759);

            // nobody confirmed deleting raw data, so the retention is reported as not met
            $settings = $this->getSettingsById($this->api->getCompliancePolicySettings('all', 'cnil_v1'));
            $this->assertTrue($settings['PrivacyManager.ReportRetention']['enforced']);
            $this->assertSame('non_compliant', $settings['PrivacyManager.ReportRetention']['status']);

            // a save that does not change the retention does not turn it on either
            $this->api->setCompliancePolicySettings('all', 'cnil_v1', ['PrivacyManager.ReportRetention' => 1]);
            $this->assertRawDataDeletion(false, 759);
        } finally {
            CnilPolicy::setActiveStatus(null, false);
        }
    }

    /**
     * @return iterable<string, array{int|null, bool, int}>
     */
    public function getRawDataRetentionCases(): iterable
    {
        yield 'longer than the policy allows is capped' => [1000, true, 759];
        yield 'one day over the cap' => [760, true, 759];
        yield 'exactly the cap' => [759, true, 759];
        yield 'a shorter period is kept' => [180, true, 180];
        yield 'one day is the shortest period' => [1, true, 1];
        yield 'nothing stored uses the config default' => [null, true, 180];
        yield 'no retention period never deletes everything' => [0, false, 0];
        yield 'a negative retention period never deletes everything' => [-5, false, -5];
    }

    /**
     * @dataProvider getRawDataRetentionCases
     */
    public function testEnforcingRawDataRetentionForAllWebsitesTurnsOnRawDataDeletion(
        ?int $storedRetention,
        bool $expectedEnabled,
        int $expectedRetention
    ): void {
        $this->enableGranularComplianceFeature();
        $this->configureRawDataDeletion(false, $storedRetention);

        $payload = $this->api->setCompliancePolicySettings(
            'all',
            'cnil_v1',
            ['PrivacyManager.ReportRetention' => 1]
        );

        $this->assertRawDataDeletion($expectedEnabled, $expectedRetention);
        $this->assertSame(
            $expectedEnabled ? 'enforced' : 'non_compliant',
            $this->getSettingsById($payload)['PrivacyManager.ReportRetention']['status']
        );
        // the retention period is applied at read time, what the user stored is kept
        $stored = Option::get('delete_logs_older_than');
        $this->assertSame($storedRetention, false === $stored ? null : (int) $stored);
    }

    public function testTheRawDataDeletionJobRunsOnceRawDataRetentionIsEnforced(): void
    {
        $this->enableGranularComplianceFeature();
        $this->configureRawDataDeletion(false, 1000);

        $privacyManager = new PrivacyManager();
        $this->assertFalse($privacyManager->deleteLogData());
        // the job stopped at the check whether deletion is turned on
        $this->assertFalse(Option::get(PrivacyManager::OPTION_LAST_DELETE_PIWIK_LOGS_INITIAL));

        $this->api->setCompliancePolicySettings('all', 'cnil_v1', ['PrivacyManager.ReportRetention' => 1]);

        $privacyManager->deleteLogData();
        $this->assertEquals(1, Option::get(PrivacyManager::OPTION_LAST_DELETE_PIWIK_LOGS_INITIAL));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public function getAllWebsitesRetentionEntryPoints(): iterable
    {
        yield 'enforcing every setting' => ['enforceCompliancePolicySettings'];
        yield 'the deprecated policy status' => ['setComplianceStatus'];
    }

    /**
     * @dataProvider getAllWebsitesRetentionEntryPoints
     */
    public function testOtherWaysToEnforceRawDataRetentionForAllWebsitesTurnOnRawDataDeletion(string $method): void
    {
        $this->enableGranularComplianceFeature();
        $this->configureRawDataDeletion(false, 1000);

        try {
            if ('setComplianceStatus' === $method) {
                $this->api->setComplianceStatus('all', 'cnil_v1', true);
            } else {
                $this->api->enforceCompliancePolicySettings('all', 'cnil_v1');
            }

            $this->assertRawDataDeletion(true, 759);
        } finally {
            CnilPolicy::setActiveStatus(null, false);
        }
    }

    public function testRawDataRetentionIsNotMetOnceRawDataDeletionIsTurnedOffAgain(): void
    {
        $this->enableGranularComplianceFeature();
        $this->configureRawDataDeletion(false, 1000);
        $this->api->setCompliancePolicySettings('all', 'cnil_v1', ['PrivacyManager.ReportRetention' => 1]);

        $this->api->setDeleteLogsSettings(0, 759, Fixture::ADMIN_USER_PASSWORD);

        $this->assertRawDataDeletion(false, 759);
        $settings = $this->getSettingsById($this->api->getCompliancePolicySettings('all', 'cnil_v1'));
        $this->assertSame('non_compliant', $settings['PrivacyManager.ReportRetention']['status']);

        $this->api->setDeleteLogsSettings(1, 759, Fixture::ADMIN_USER_PASSWORD);

        $settings = $this->getSettingsById($this->api->getCompliancePolicySettings('all', 'cnil_v1'));
        $this->assertSame('enforced', $settings['PrivacyManager.ReportRetention']['status']);

        // releasing the retention leaves the deletion the user confirmed turned on
        $this->api->setCompliancePolicySettings('all', 'cnil_v1', ['PrivacyManager.ReportRetention' => 0]);
        $this->assertRawDataDeletion(true, 1000);
    }

    public function testEnforcingRawDataRetentionKeepsAnAlreadyEnabledDeletion(): void
    {
        $this->enableGranularComplianceFeature();
        $this->configureRawDataDeletion(true, 365);

        $payload = $this->api->setCompliancePolicySettings('all', 'cnil_v1', ['PrivacyManager.ReportRetention' => 1]);

        $this->assertRawDataDeletion(true, 365);
        $this->assertSame('enforced', $this->getSettingsById($payload)['PrivacyManager.ReportRetention']['status']);
    }

    public function testEnforcingRawDataRetentionDoesNotOverrideDeletionSettingsManagedInTheConfig(): void
    {
        $this->enableGranularComplianceFeature();
        $this->configureRawDataDeletion(false, 1000);
        Config::getInstance()->General['enable_delete_old_data_settings_admin'] = 0;

        $payload = $this->api->setCompliancePolicySettings('all', 'cnil_v1', ['PrivacyManager.ReportRetention' => 1]);

        $this->assertSame(0, (int) Option::get('delete_logs_enable'));
        // the config keeps deletion turned off, so the retention is not met
        $retention = $this->getSettingsById($payload)['PrivacyManager.ReportRetention'];
        $this->assertSame('non_compliant', $retention['status']);
        // and the row points to the config, as the UI cannot turn the deletion on
        $this->assertStringContainsString('WhatItDoesDeletionOffInConfig', $retention['whatItDoes']);
    }

    public function testRawDataDeletionTurnedOnInTheConfigMeetsTheRetention(): void
    {
        $this->enableGranularComplianceFeature();
        Config::getInstance()->General['enable_delete_old_data_settings_admin'] = 0;
        Config::getInstance()->Deletelogs['delete_logs_enable'] = 1;

        $retention = $this->getAllWebsitesRetentionRow();

        // the config default of 180 days is within the policy, and deletion runs
        $this->assertSame('compliant', $retention['status']);
        $this->assertStringNotContainsString('DeletionOff', $retention['whatItDoes']);
        $this->assertStringNotContainsString('DeletionOff', $retention['impact']);
        $this->assertFalse(Option::get('delete_logs_enable'));
    }

    public function testARetentionPolicyPinnedInTheConfigIsOnlyMetOnceRawDataDeletionIsTurnedOn(): void
    {
        $this->enableGranularComplianceFeature();
        $this->configureRawDataDeletion(false, 1000);
        Config::getInstance()->CnilPolicy = ['cnil_v1_policy_enabled' => 1];

        try {
            // nothing is saved for a pinned policy, so nothing turns the deletion on
            $this->assertRawDataDeletion(false, 759);
            $retention = $this->getAllWebsitesRetentionRow();
            $this->assertSame('non_compliant', $retention['status']);
            // and the row says why
            $this->assertStringContainsString('WhatItDoesDeletionOff', $retention['whatItDoes']);
            $this->assertStringContainsString('ImpactDeletionOff', $retention['impact']);

            // the Anonymize data form posts back the capped value it is pre-filled with
            $this->api->setDeleteLogsSettings(1, 759, Fixture::ADMIN_USER_PASSWORD);

            $this->assertRawDataDeletion(true, 759);
            $retention = $this->getAllWebsitesRetentionRow();
            $this->assertSame('enforced', $retention['status']);
            $this->assertStringNotContainsString('WhatItDoesDeletionOff', $retention['whatItDoes']);
            $this->assertStringNotContainsString('ImpactDeletionOff', $retention['impact']);
        } finally {
            Config::getInstance()->CnilPolicy = null;
        }
    }

    /**
     * @return iterable<string, array{int|null, int}>
     */
    public function getRetentionOnceEnforcedCases(): iterable
    {
        yield 'longer than the policy allows is capped' => [1000, 759];
        yield 'a shorter period is kept' => [180, 180];
        yield 'nothing stored uses the config default' => [null, 180];
    }

    /**
     * @dataProvider getRetentionOnceEnforcedCases
     */
    public function testTheRetentionOnceEnforcedIsWhatTheDeletionUsesAfterEnforcing(?int $storedRetention, int $expected): void
    {
        $this->enableGranularComplianceFeature();
        $this->configureRawDataDeletion(false, $storedRetention);

        // what the confirmation names before the save is what the deletion uses after it
        $this->assertSame($expected, ReportRetention::getValueOnceEnforced(CnilPolicy::class));

        $this->api->setCompliancePolicySettings('all', 'cnil_v1', ['PrivacyManager.ReportRetention' => 1]);

        $this->assertSame($expected, ReportRetention::getValueOnceEnforced(CnilPolicy::class));
        $this->assertRawDataDeletion(true, $expected);
    }

    public function testAnInvalidRawDataRetentionRequestLeavesRawDataDeletionAlone(): void
    {
        $this->enableGranularComplianceFeature();
        $this->configureRawDataDeletion(false, 1000);

        try {
            $this->api->setCompliancePolicySettings('all', 'cnil_v1', ['PrivacyManager.ReportRetention' => 'banana']);
            $this->fail('An invalid enforcement value should be rejected');
        } catch (Exception $e) {
            $this->assertStringContainsString('PrivacyManager.ReportRetention', $e->getMessage());
        }

        $this->assertRawDataDeletion(false, 1000);
    }

    public function testGetCompliancePolicySettingsThrowsWhenFeatureIsNotEnabled(): void
    {
        $this->disableGranularComplianceFeature();

        $this->expectExceptionMessage('Granular compliance configuration is not enabled');

        $this->api->getCompliancePolicySettings($this->siteId, 'cnil_v1');
    }

    public function testGetCompliancePolicySettingsThrowsForInvalidPolicy(): void
    {
        $this->enableGranularComplianceFeature();

        $this->expectExceptionMessage('Invalid compliance policy');

        $this->api->getCompliancePolicySettings($this->siteId, 'egg');
    }

    public function testGetCompliancePolicySettingsThrowsWithoutSuperUserAccess(): void
    {
        $this->enableGranularComplianceFeature();

        $fakeAccess = StaticContainer::getContainer()->get(Access::class);
        $fakeAccess->setSuperUserAccess(false);

        $this->expectException(NoAccessException::class);

        $this->api->getCompliancePolicySettings($this->siteId, 'cnil_v1');
    }

    public function testGetCompliancePolicySettingsReturnsAllSettingsWithDefaultState(): void
    {
        $this->enableGranularComplianceFeature();

        // IP anonymisation is enabled by default, disable it to get a deterministic non-compliant setting
        $this->api->setAnonymizeIpSettings(false, 2, true);

        $payload = $this->api->getCompliancePolicySettings($this->siteId, 'cnil_v1');

        $this->assertSame('cnil_v1', $payload['policy']);
        $this->assertNotEmpty($payload['title']);
        // the granular table has its own copy, the legacy compliance table keeps the shorter one
        $this->assertSame(CnilPolicy::getGranularDescription(), $payload['description']);
        $this->assertNotSame(CnilPolicy::getDescription(), $payload['description']);
        $this->assertFalse($payload['configControlled']);
        $this->assertFalse($payload['policyEnforced']);

        $settings = $this->getSettingsById($payload);

        foreach ($payload['settings'] as $setting) {
            $this->assertSame(
                ['id', 'name', 'whatItDoes', 'impact', 'status', 'enforced', 'toggleable', 'section'],
                array_keys($setting)
            );
        }

        $ipAnonymisation = $settings['PrivacyManager.IPAnonymisation'];
        $this->assertSame('non_compliant', $ipAnonymisation['status']);
        $this->assertFalse($ipAnonymisation['enforced']);
        $this->assertTrue($ipAnonymisation['toggleable']);
        $this->assertSame('settings', $ipAnonymisation['section']);

        $thirdPartyCookies = $settings['Core.ThirdPartyCookies'];
        $this->assertSame('on_by_default', $thirdPartyCookies['status']);
        $this->assertNull($thirdPartyCookies['enforced']);
        $this->assertFalse($thirdPartyCookies['toggleable']);
        $this->assertSame('external', $thirdPartyCookies['section']);

        $optOut = $settings['cnil_v1.optOut'];
        $this->assertSame('manual', $optOut['status']);
        $this->assertNull($optOut['enforced']);
        $this->assertFalse($optOut['toggleable']);
        $this->assertSame('external', $optOut['section']);
    }

    public function testGetCompliancePolicySettingsReflectsLegacyEnforcedPolicy(): void
    {
        // disable the underlying setting so the requirement can only be met through enforcement
        $this->api->setAnonymizeIpSettings(false, 2, true);
        $this->api->setComplianceStatus((string) $this->siteId, 'cnil_v1', true);

        $this->enableGranularComplianceFeature();

        $payload = $this->api->getCompliancePolicySettings($this->siteId, 'cnil_v1');
        $this->assertTrue($payload['policyEnforced']);

        $settings = $this->getSettingsById($payload);

        // the underlying setting is not configured, the requirement is only met through enforcement
        $this->assertSame('enforced', $settings['PrivacyManager.IPAnonymisation']['status']);
        $this->assertTrue($settings['PrivacyManager.IPAnonymisation']['enforced']);
        $this->assertSame('enforced', $settings['PrivacyManager.DataRoundingEnabled']['status']);

        // the policy was only enforced for one site, the instance-wide view stays unenforced
        $allSitesPayload = $this->api->getCompliancePolicySettings('all', 'cnil_v1');
        $this->assertFalse($allSitesPayload['policyEnforced']);
        $this->assertFalse($this->getSettingsById($allSitesPayload)['PrivacyManager.IPAnonymisation']['enforced']);
    }

    public function testGetCompliancePolicySettingsStatusIsCompliantWhenUnderlyingSettingSatisfiesRequirement(): void
    {
        $this->enableGranularComplianceFeature();

        $this->api->setAnonymizeIpSettings(true, 2, true);

        $payload = $this->api->getCompliancePolicySettings($this->siteId, 'cnil_v1');
        $settings = $this->getSettingsById($payload);

        $this->assertSame('compliant', $settings['PrivacyManager.IPAnonymisation']['status']);
        $this->assertFalse($settings['PrivacyManager.IPAnonymisation']['enforced']);
        $this->assertSame('compliant', $settings['PrivacyManager.IpAddressMaskLength']['status']);
    }

    public function testGetCompliancePolicySettingsExternalStatusReflectsRawConfigDespiteEnforcement(): void
    {
        $this->enableGranularComplianceFeature();

        // raw non-compliant config for an externally managed setting + enforced policy
        Config::getInstance()->Tracker = array_merge(
            Config::getInstance()->Tracker ?: [],
            ['use_third_party_id_cookie' => 1]
        );
        $this->api->setComplianceStatus((string) $this->siteId, 'cnil_v1', true);

        $payload = $this->api->getCompliancePolicySettings($this->siteId, 'cnil_v1');
        $thirdPartyCookies = $this->getSettingsById($payload)['Core.ThirdPartyCookies'];

        // the policy override must not mask the raw non-compliant config
        $this->assertSame('non_compliant', $thirdPartyCookies['status']);
    }

    public function testSetCompliancePolicySettingsThrowsWhenFeatureIsNotEnabled(): void
    {
        $this->disableGranularComplianceFeature();

        $this->expectExceptionMessage('Granular compliance configuration is not enabled');

        $this->api->setCompliancePolicySettings($this->siteId, 'cnil_v1', ['PrivacyManager.IPAnonymisation' => 1]);
    }

    public function testSetCompliancePolicySettingsThrowsForUnknownSettingId(): void
    {
        $this->enableGranularComplianceFeature();

        $this->expectExceptionMessage('The setting "PrivacyManager.Egg" is unknown or cannot be toggled');

        $this->api->setCompliancePolicySettings($this->siteId, 'cnil_v1', ['PrivacyManager.Egg' => 1]);
    }

    public function testSetCompliancePolicySettingsThrowsForExternallyManagedSetting(): void
    {
        $this->enableGranularComplianceFeature();

        $this->expectExceptionMessage('The setting "Core.ThirdPartyCookies" is unknown or cannot be toggled');

        $this->api->setCompliancePolicySettings($this->siteId, 'cnil_v1', ['Core.ThirdPartyCookies' => 1]);
    }

    public function testSetCompliancePolicySettingsThrowsWhenPolicyIsConfigControlled(): void
    {
        $this->enableGranularComplianceFeature();
        Config::getInstance()->CnilPolicy = ['cnil_v1_policy_enabled' => 1];

        $this->expectExceptionMessage('The compliance policy is controlled by the config file and cannot be changed');

        $this->api->setCompliancePolicySettings($this->siteId, 'cnil_v1', ['PrivacyManager.IPAnonymisation' => 1]);
    }

    public function testSetCompliancePolicySettingsRequiresPasswordWhenUsingSessionToken(): void
    {
        $this->enableGranularComplianceFeature();

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('UsersManager_ConfirmWithReAuthentication');

        $_GET['force_api_session'] = 0;
        $_POST['token_auth'] = 'postToken';
        $_POST['force_api_session'] = 1;

        try {
            $this->api->setCompliancePolicySettings($this->siteId, 'cnil_v1', ['PrivacyManager.IPAnonymisation' => 1]);
        } finally {
            unset($_GET['force_api_session']);
            unset($_POST['token_auth']);
            unset($_POST['force_api_session']);
        }
    }

    public function testSetCompliancePolicySettingsEnforcesAndReleasesIndividualSettings(): void
    {
        $this->enableGranularComplianceFeature();

        // make the underlying setting non-compliant so enforcement is observable
        $this->api->setAnonymizeIpSettings(false, 2, true);

        $payload = $this->api->setCompliancePolicySettings(
            $this->siteId,
            'cnil_v1',
            ['PrivacyManager.IPAnonymisation' => 1]
        );

        $settings = $this->getSettingsById($payload);
        $this->assertTrue($settings['PrivacyManager.IPAnonymisation']['enforced']);
        $this->assertSame('enforced', $settings['PrivacyManager.IPAnonymisation']['status']);
        $this->assertFalse($payload['policyEnforced']);

        // settings not present in the request keep their state
        $this->assertFalse($settings['PrivacyManager.DataRoundingEnabled']['enforced']);
        $this->assertSame('non_compliant', $settings['PrivacyManager.DataRoundingEnabled']['status']);

        // the enforced value is applied at read time
        $this->assertGreaterThanOrEqual(1, IPAnonymisation::getInstance($this->siteId)->getValue());

        $payload = $this->api->setCompliancePolicySettings(
            $this->siteId,
            'cnil_v1',
            ['PrivacyManager.IPAnonymisation' => 0]
        );

        $settings = $this->getSettingsById($payload);
        $this->assertFalse($settings['PrivacyManager.IPAnonymisation']['enforced']);
        $this->assertSame('non_compliant', $settings['PrivacyManager.IPAnonymisation']['status']);
    }

    public function testEnforceCompliancePolicySettingsEnforcesAllToggleableSettings(): void
    {
        $this->enableGranularComplianceFeature();

        $payload = $this->api->enforceCompliancePolicySettings($this->siteId, 'cnil_v1');

        $this->assertTrue($payload['policyEnforced']);
        foreach ($payload['settings'] as $setting) {
            if ($setting['toggleable']) {
                $this->assertTrue($setting['enforced'], "setting {$setting['id']} should be enforced");
            }
        }

        // enforcement is written per setting: the legacy whole-policy flag is left untouched,
        // it is only an inheritance default and no longer the source of truth
        $complianceStatus = $this->api->getComplianceStatus($this->siteId, 'cnil_v1');
        $this->assertFalse($complianceStatus['complianceModeEnforced']);
    }

    public function testSetCompliancePolicySettingsCanDisableSingleSettingAfterPolicyWasEnforced(): void
    {
        $this->enableGranularComplianceFeature();

        $this->api->enforceCompliancePolicySettings($this->siteId, 'cnil_v1');

        $payload = $this->api->setCompliancePolicySettings(
            $this->siteId,
            'cnil_v1',
            ['PrivacyManager.DataRoundingEnabled' => 0]
        );

        $settings = $this->getSettingsById($payload);
        $this->assertFalse($settings['PrivacyManager.DataRoundingEnabled']['enforced']);
        $this->assertSame('non_compliant', $settings['PrivacyManager.DataRoundingEnabled']['status']);
        $this->assertTrue($settings['PrivacyManager.CampaignParameterValuesMasked']['enforced']);
        $this->assertFalse($payload['policyEnforced']);
    }

    public function testSetCompliancePolicySettingsCanDisableSingleSettingAfterLegacyPolicyFlagWasSet(): void
    {
        // enforce via the deprecated whole-policy API first
        $this->api->setComplianceStatus((string) $this->siteId, 'cnil_v1', true);

        $this->enableGranularComplianceFeature();

        $payload = $this->api->setCompliancePolicySettings(
            $this->siteId,
            'cnil_v1',
            ['PrivacyManager.DataRoundingEnabled' => 0]
        );

        $settings = $this->getSettingsById($payload);
        $this->assertFalse($settings['PrivacyManager.DataRoundingEnabled']['enforced']);
        $this->assertTrue($settings['PrivacyManager.CampaignParameterValuesMasked']['enforced']);
    }

    public function testSetCompliancePolicySettingsThrowsForUnknownSite(): void
    {
        $this->enableGranularComplianceFeature();

        $this->expectException(\Piwik\Exception\UnexpectedWebsiteFoundException::class);

        $this->api->setCompliancePolicySettings(99999, 'cnil_v1', ['PrivacyManager.IPAnonymisation' => 1]);
    }

    public function testSetCompliancePolicySettingsThrowsForGarbageEnforcementValue(): void
    {
        $this->enableGranularComplianceFeature();

        $this->expectExceptionMessage('Invalid enforcement value for the setting "PrivacyManager.IPAnonymisation"');

        $this->api->setCompliancePolicySettings($this->siteId, 'cnil_v1', ['PrivacyManager.IPAnonymisation' => 'banana']);
    }

    public function testSetCompliancePolicySettingsAnnouncesOnlyTheSettingsItChanged(): void
    {
        $this->enableGranularComplianceFeature();

        // make the underlying setting non-compliant so enforcement is observable
        $this->api->setAnonymizeIpSettings(false, 2, true);

        $updates = $this->captureCompliancePolicySettingsUpdated();

        $this->api->setCompliancePolicySettings(
            $this->siteId,
            'cnil_v1',
            ['PrivacyManager.IPAnonymisation' => 1]
        );

        $this->assertCount(1, $updates);

        $update = $updates[0];
        $this->assertSame('cnil_v1', $update['policy']);
        $this->assertSame($this->siteId, $update['idSite']);
        $this->assertFalse($update['policyEnforced']);

        $changes = $this->getChangesById($update);
        $this->assertArrayHasKey('PrivacyManager.IPAnonymisation', $changes);
        $this->assertSame([
            'id' => 'PrivacyManager.IPAnonymisation',
            'name' => IPAnonymisation::getTitle(),
            'enforced' => true,
            'previousEnforced' => false,
            'status' => 'enforced',
            'previousStatus' => 'non_compliant',
        ], $changes['PrivacyManager.IPAnonymisation']);

        // a setting the request never mentioned is left out
        $this->assertArrayNotHasKey('PrivacyManager.DataRoundingEnabled', $changes);
    }

    public function testEnforceCompliancePolicySettingsAnnouncesASingleUpdateCoveringEverySetting(): void
    {
        $this->enableGranularComplianceFeature();

        $updates = $this->captureCompliancePolicySettingsUpdated();

        $payload = $this->api->enforceCompliancePolicySettings($this->siteId, 'cnil_v1');

        $this->assertCount(1, $updates);

        $update = $updates[0];
        $this->assertSame('cnil_v1', $update['policy']);
        $this->assertTrue($update['policyEnforced']);

        $changes = $this->getChangesById($update);
        foreach ($payload['settings'] as $setting) {
            if ($setting['toggleable']) {
                $this->assertArrayHasKey($setting['id'], $changes, "setting {$setting['id']} should be announced");
                $this->assertTrue($changes[$setting['id']]['enforced']);
            }
        }
    }

    public function testSetCompliancePolicySettingsAnnouncesTheInstanceWideScopeAsNullIdSite(): void
    {
        $this->enableGranularComplianceFeature();

        $updates = $this->captureCompliancePolicySettingsUpdated();

        $this->api->setCompliancePolicySettings(
            'all',
            'cnil_v1',
            ['PrivacyManager.IPAnonymisation' => 1]
        );

        $this->assertCount(1, $updates);
        $this->assertNull($updates[0]['idSite']);
    }

    public function testSetCompliancePolicySettingsAnnouncesNothingWhenTheRequestRepeatsTheCurrentState(): void
    {
        $this->enableGranularComplianceFeature();

        $this->api->setCompliancePolicySettings(
            $this->siteId,
            'cnil_v1',
            ['PrivacyManager.IPAnonymisation' => 1]
        );

        $updates = $this->captureCompliancePolicySettingsUpdated();

        $this->api->setCompliancePolicySettings(
            $this->siteId,
            'cnil_v1',
            ['PrivacyManager.IPAnonymisation' => 1]
        );

        $this->assertCount(0, $updates);
    }

    public function testSetCompliancePolicySettingsWritesNothingWhenOneSettingCannotBeChanged(): void
    {
        $this->enableGranularComplianceFeature();

        // pin one setting's instance wide enforcement state in the config, so it cannot be written
        Config::getInstance()->PrivacyManager = [
            'DataRoundingEnabled' . PolicyEnforcementState::SETTING_NAME_SUFFIX => 1,
        ];

        $updates = $this->captureCompliancePolicySettingsUpdated();

        $thrown = null;

        try {
            $this->api->setCompliancePolicySettings('all', 'cnil_v1', [
                'PrivacyManager.IPAnonymisation' => 1,
                'PrivacyManager.DataRoundingEnabled' => 0,
            ]);
            $this->fail('A setting that cannot be written should be rejected');
        } catch (Exception $e) {
            $thrown = $e;
        }

        // the writable setting listed before the rejected one must not have been written: a change
        // that went live while the request reported failure could never be announced afterwards,
        // because a retry would find nothing left to change
        $this->assertNull(IPAnonymisation::getStoredEnforcementState(null));
        $this->assertCount(0, $updates);

        // and it is refused upfront rather than part way through the write
        $this->assertStringContainsString('PrivacyManager.DataRoundingEnabled', $thrown->getMessage());
    }

    public function testSetCompliancePolicySettingsSucceedsWhenAListenerFails(): void
    {
        $this->enableGranularComplianceFeature();

        Piwik::addAction('PrivacyManager.compliancePolicySettingsUpdated', static function (): void {
            throw new Exception('the audit trail is having a bad day');
        });

        // a broken listener must not report a save that already happened as failed, otherwise the
        // caller retries, finds nothing left to change, and the change is never announced at all
        $payload = $this->api->setCompliancePolicySettings(
            $this->siteId,
            'cnil_v1',
            ['PrivacyManager.IPAnonymisation' => 1]
        );

        $settings = $this->getSettingsById($payload);
        $this->assertTrue($settings['PrivacyManager.IPAnonymisation']['enforced']);
        $this->assertTrue(IPAnonymisation::isEnforced($this->siteId));
    }

    public function testSetCompliancePolicySettingsAnnouncesNothingWhenTheRequestFails(): void
    {
        $this->enableGranularComplianceFeature();

        $updates = $this->captureCompliancePolicySettingsUpdated();

        try {
            $this->api->setCompliancePolicySettings($this->siteId, 'cnil_v1', ['PrivacyManager.Egg' => 1]);
            $this->fail('An unknown setting id should be rejected');
        } catch (Exception $e) {
            $this->assertStringContainsString('is unknown or cannot be toggled', $e->getMessage());
        }

        $this->assertCount(0, $updates);
    }

    /**
     * @return iterable<string, array{0: bool, 1: string}>
     */
    public function getIpSettingWordingCases(): iterable
    {
        yield 'a site that has not opted in keeps the plain wording' => [false, ''];
        yield 'an opted-in site says consent lifts the anonymisation' => [true, 'ConsentAware'];
    }

    /**
     * @dataProvider getIpSettingWordingCases
     */
    public function testGetCompliancePolicySettingsDescribesIpAnonymisationByTheSitesConsentAwareness(bool $optedIn, string $keySuffix): void
    {
        $this->enableGranularComplianceFeature();

        if ($optedIn) {
            $measurable = ConsentAwareAnalytics::getMeasurableSetting($this->siteId);
            $measurable->setValue(true);
            $measurable->save();
        }

        $settings = $this->getSettingsById($this->api->getCompliancePolicySettings($this->siteId, 'cnil_v1'));

        $ipAnonymisation = $settings['PrivacyManager.IPAnonymisation'];
        $this->assertSame(Piwik::translate('PrivacyManager_AnonymizeIpPolicySettingWhatItDoes' . $keySuffix), $ipAnonymisation['whatItDoes']);
        $this->assertSame(Piwik::translate('PrivacyManager_AnonymizeIpPolicySettingImpact' . $keySuffix), $ipAnonymisation['impact']);

        $maskLength = $settings['PrivacyManager.IpAddressMaskLength'];
        $this->assertSame(
            Piwik::translate('PrivacyManager_AnonymizeIpMaskLengthSettingWhatItDoes' . $keySuffix, [2, 2]),
            $maskLength['whatItDoes']
        );
        $this->assertSame(
            Piwik::translate('PrivacyManager_AnonymizeIpMaskLengthSettingImpact' . $keySuffix, [2]),
            $maskLength['impact']
        );
    }

    /**
     * @return \ArrayObject<int, array<string, mixed>>
     */
    private function captureCompliancePolicySettingsUpdated(): \ArrayObject
    {
        $updates = new \ArrayObject();

        Piwik::addAction(
            'PrivacyManager.compliancePolicySettingsUpdated',
            static function (array $update) use ($updates): void {
                $updates[] = $update;
            }
        );

        return $updates;
    }

    /**
     * @param array<string, mixed> $update
     * @return array<string, array<string, mixed>>
     */
    private function getChangesById(array $update): array
    {
        $changes = [];
        foreach ($update['changes'] as $change) {
            $changes[$change['id']] = $change;
        }

        return $changes;
    }

    private function configureRawDataDeletion(bool $enabled, ?int $retention): void
    {
        Option::set('delete_logs_enable', (int) $enabled);
        if (null === $retention) {
            Option::delete('delete_logs_older_than');
        } else {
            Option::set('delete_logs_older_than', $retention);
        }
    }

    private function assertRawDataDeletion(bool $expectedEnabled, int $expectedRetention): void
    {
        $settings = PrivacyManager::getPurgeDataSettings();
        $this->assertSame((int) $expectedEnabled, $settings['delete_logs_enable']);
        $this->assertSame($expectedRetention, $settings['delete_logs_older_than']);
    }

    /**
     * @return array<string, mixed>
     */
    private function getAllWebsitesRetentionRow(): array
    {
        $payload = $this->api->getCompliancePolicySettings('all', 'cnil_v1');

        return $this->getSettingsById($payload)['PrivacyManager.ReportRetention'];
    }

    private function enableGranularComplianceFeature(): void
    {
        Config::getInstance()->FeatureFlags = ['GranularPrivacyCompliance_feature' => 'enabled'];
    }

    private function disableGranularComplianceFeature(): void
    {
        Config::getInstance()->FeatureFlags = ['GranularPrivacyCompliance_feature' => 'disabled'];
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, array<string, mixed>>
     */
    private function getSettingsById(array $payload): array
    {
        $settings = [];
        foreach ($payload['settings'] as $setting) {
            $settings[$setting['id']] = $setting;
        }
        return $settings;
    }

    public function provideContainerConfig()
    {
        return array(
            'Piwik\Access' => new FakeAccess(),
        );
    }
}
