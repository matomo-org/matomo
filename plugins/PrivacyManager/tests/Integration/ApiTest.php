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
use Piwik\Plugins\PrivacyManager\Settings\ConsentAwareAnalytics;
use Piwik\Plugins\PrivacyManager\Settings\IPAnonymisation;
use Piwik\Plugins\PrivacyManager\Settings\IpAddressMaskLength;
use Piwik\Tests\Framework\Fixture;
use Piwik\Tests\Framework\Mock\FakeAccess;
use Piwik\Tests\Framework\TestCase\IntegrationTestCase;
use Piwik\Tracker\Config\ThirdPartyCookies;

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

    public function testGetCompliancePolicySettingsIgnoresALeftoverDisabledFeatureFlag(): void
    {
        // the granular compliance settings used to be behind a feature flag that existing configs may still disable
        Config::getInstance()->FeatureFlags = ['GranularPrivacyCompliance_feature' => 'disabled'];

        $payload = $this->api->getCompliancePolicySettings($this->siteId, 'cnil_v1');

        $this->assertArrayHasKey('PrivacyManager.IPAnonymisation', $this->getSettingsById($payload));
    }

    public function testGetCompliancePolicySettingsThrowsForInvalidPolicy(): void
    {
        $this->expectExceptionMessage('Invalid compliance policy');

        $this->api->getCompliancePolicySettings($this->siteId, 'egg');
    }

    public function testGetCompliancePolicySettingsThrowsWithoutSuperUserAccess(): void
    {
        $fakeAccess = StaticContainer::getContainer()->get(Access::class);
        $fakeAccess->setSuperUserAccess(false);

        $this->expectException(NoAccessException::class);

        $this->api->getCompliancePolicySettings($this->siteId, 'cnil_v1');
    }

    public function testGetCompliancePolicySettingsReturnsAllSettingsWithDefaultState(): void
    {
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
        $this->assertSame('compliant', $thirdPartyCookies['status']);
        $this->assertFalse($thirdPartyCookies['enforced']);
        $this->assertTrue($thirdPartyCookies['toggleable']);
        $this->assertSame('settings', $thirdPartyCookies['section']);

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
        $this->api->setAnonymizeIpSettings(true, 2, true);

        $payload = $this->api->getCompliancePolicySettings($this->siteId, 'cnil_v1');
        $settings = $this->getSettingsById($payload);

        $this->assertSame('compliant', $settings['PrivacyManager.IPAnonymisation']['status']);
        $this->assertFalse($settings['PrivacyManager.IPAnonymisation']['enforced']);
        $this->assertSame('compliant', $settings['PrivacyManager.IpAddressMaskLength']['status']);
    }

    public function testGetCompliancePolicySettingsReportsThirdPartyCookiesEnforcedByAWholePolicy(): void
    {
        $this->allowThirdPartyCookiesInTheConfig();
        $this->api->setComplianceStatus((string) $this->siteId, 'cnil_v1', true);

        $payload = $this->api->getCompliancePolicySettings($this->siteId, 'cnil_v1');
        $thirdPartyCookies = $this->getSettingsById($payload)['Core.ThirdPartyCookies'];

        $this->assertSame('enforced', $thirdPartyCookies['status']);
        $this->assertTrue($thirdPartyCookies['enforced']);
    }

    public function testGetCompliancePolicySettingsReportsWhereThePolicyIsOnAsAWhole(): void
    {
        $otherSiteId = Fixture::createWebsite('2014-01-01 01:02:03');

        $this->assertNull($this->api->getCompliancePolicySettings($this->siteId, 'cnil_v1')['wholePolicyActive']);
        $this->assertNull($this->api->getCompliancePolicySettings('all', 'cnil_v1')['wholePolicyActive']);

        // turned on for one website with the checkbox of the earlier compliance overview
        $this->api->setComplianceStatus((string) $this->siteId, 'cnil_v1', true);

        $this->assertSame('site', $this->api->getCompliancePolicySettings($this->siteId, 'cnil_v1')['wholePolicyActive']);
        $this->assertNull($this->api->getCompliancePolicySettings($otherSiteId, 'cnil_v1')['wholePolicyActive']);
        $this->assertNull($this->api->getCompliancePolicySettings('all', 'cnil_v1')['wholePolicyActive']);

        // turned on for all websites
        $this->api->setComplianceStatus('all', 'cnil_v1', true);

        $this->assertSame('all', $this->api->getCompliancePolicySettings($otherSiteId, 'cnil_v1')['wholePolicyActive']);
        $this->assertSame('all', $this->api->getCompliancePolicySettings('all', 'cnil_v1')['wholePolicyActive']);
    }

    public function testGetCompliancePolicySettingsReportsNoWholePolicyWhenTheConfigSetsIt(): void
    {
        // the dashboard is read only then, and shows it through configControlled
        Config::getInstance()->CnilPolicy = ['cnil_v1_policy_enabled' => 1];

        $payload = $this->api->getCompliancePolicySettings($this->siteId, 'cnil_v1');

        $this->assertTrue($payload['configControlled']);
        $this->assertNull($payload['wholePolicyActive']);
    }

    public function testSetComplianceStatusCanRefuseToTurnOffAPolicyOnForAllWebsitesFromOneWebsite(): void
    {
        $this->api->setComplianceStatus((string) $this->siteId, 'cnil_v1', true);
        // turned on for all websites after the page for one website was loaded
        $this->api->setComplianceStatus('all', 'cnil_v1', true);

        try {
            $this->api->setComplianceStatus((string) $this->siteId, 'cnil_v1', false, null, true);
            $this->fail('A policy on for all websites was turned off from one website');
        } catch (Exception $e) {
            $this->assertSame(Piwik::translate('PrivacyManager_ComplianceWholePolicyChanged'), $e->getMessage());
        }

        $this->assertTrue(CnilPolicy::isActive(null));
        $this->assertTrue(CnilPolicy::isActive($this->siteId));
    }

    public function testSetComplianceStatusStillTurnsOffAPolicyOnForOneWebsiteOnlyWhenAskedToRefuse(): void
    {
        $this->api->setComplianceStatus((string) $this->siteId, 'cnil_v1', true);

        $this->assertFalse($this->api->setComplianceStatus((string) $this->siteId, 'cnil_v1', false, null, true));

        $this->assertFalse(CnilPolicy::isActive($this->siteId));
    }

    public function testThirdPartyCookiesFollowTheirToggleOnceAWholePolicyIsOn(): void
    {
        $this->allowThirdPartyCookiesInTheConfig();
        $this->api->setComplianceStatus((string) $this->siteId, 'cnil_v1', true);
        $this->assertFalse(ThirdPartyCookies::getInstance($this->siteId)->getValue());

        $toggles = [];
        foreach ($this->getSettingsById($this->api->getCompliancePolicySettings($this->siteId, 'cnil_v1')) as $id => $setting) {
            if ($setting['toggleable']) {
                $toggles[$id] = 0;
            }
        }
        $this->assertArrayHasKey('Core.ThirdPartyCookies', $toggles);
        $payload = $this->api->setCompliancePolicySettings($this->siteId, 'cnil_v1', $toggles);

        $this->assertSame('site', $payload['wholePolicyActive']);
        $this->assertTrue(ThirdPartyCookies::getInstance($this->siteId)->getValue());
    }

    public function testSetCompliancePolicySettingsIgnoresALeftoverDisabledFeatureFlag(): void
    {
        // the granular compliance settings used to be behind a feature flag that existing configs may still disable
        Config::getInstance()->FeatureFlags = ['GranularPrivacyCompliance_feature' => 'disabled'];

        $payload = $this->api->setCompliancePolicySettings(
            $this->siteId,
            'cnil_v1',
            ['PrivacyManager.IPAnonymisation' => 1]
        );

        $this->assertTrue($this->getSettingsById($payload)['PrivacyManager.IPAnonymisation']['enforced']);
    }

    public function testEnforceCompliancePolicySettingsIgnoresALeftoverDisabledFeatureFlag(): void
    {
        // the granular compliance settings used to be behind a feature flag that existing configs may still disable
        Config::getInstance()->FeatureFlags = ['GranularPrivacyCompliance_feature' => 'disabled'];

        $payload = $this->api->enforceCompliancePolicySettings($this->siteId, 'cnil_v1');

        $this->assertTrue($payload['policyEnforced']);
    }

    /**
     * @dataProvider getCompliancePolicySettingsWriteMethods
     */
    public function testCompliancePolicySettingsWritesRequireSuperUserAccess(string $method): void
    {
        $fakeAccess = StaticContainer::getContainer()->get(Access::class);
        $fakeAccess->setSuperUserAccess(false);
        $fakeAccess->setIdSitesAdmin([$this->siteId]);

        $updates = $this->captureCompliancePolicySettingsUpdated();

        try {
            if ($method === 'setCompliancePolicySettings') {
                $this->api->setCompliancePolicySettings(
                    $this->siteId,
                    'cnil_v1',
                    ['PrivacyManager.IPAnonymisation' => 1]
                );
            } else {
                $this->api->enforceCompliancePolicySettings($this->siteId, 'cnil_v1');
            }
            $this->fail('A user without super user access must not change compliance policy settings');
        } catch (NoAccessException $e) {
            // expected
        }

        $this->assertNull(IPAnonymisation::getStoredEnforcementState($this->siteId));
        $this->assertCount(0, $updates);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public function getCompliancePolicySettingsWriteMethods(): iterable
    {
        yield 'set individual settings' => ['setCompliancePolicySettings'];
        yield 'enforce every setting' => ['enforceCompliancePolicySettings'];
    }

    public function testSetCompliancePolicySettingsThrowsForUnknownSettingId(): void
    {
        $this->expectExceptionMessage('The setting "PrivacyManager.Egg" is unknown or cannot be toggled');

        $this->api->setCompliancePolicySettings($this->siteId, 'cnil_v1', ['PrivacyManager.Egg' => 1]);
    }

    public function testSetCompliancePolicySettingsTurnsThirdPartyCookiesOffForOneWebsite(): void
    {
        $otherSiteId = Fixture::createWebsite('2014-01-01 01:02:03');
        $this->allowThirdPartyCookiesInTheConfig();

        $this->api->setCompliancePolicySettings($this->siteId, 'cnil_v1', ['Core.ThirdPartyCookies' => 1]);

        $this->assertFalse(ThirdPartyCookies::getInstance($this->siteId)->getValue());
        $this->assertTrue(ThirdPartyCookies::getInstance($otherSiteId)->getValue());
        $this->assertTrue(ThirdPartyCookies::getInstance()->getValue());
    }

    public function testSetCompliancePolicySettingsThrowsWhenPolicyIsConfigControlled(): void
    {
        Config::getInstance()->CnilPolicy = ['cnil_v1_policy_enabled' => 1];

        $this->expectExceptionMessage('The compliance policy is controlled by the config file and cannot be changed');

        $this->api->setCompliancePolicySettings($this->siteId, 'cnil_v1', ['PrivacyManager.IPAnonymisation' => 1]);
    }

    public function testSetCompliancePolicySettingsRequiresPasswordWhenUsingSessionToken(): void
    {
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
        $this->expectException(\Piwik\Exception\UnexpectedWebsiteFoundException::class);

        $this->api->setCompliancePolicySettings(99999, 'cnil_v1', ['PrivacyManager.IPAnonymisation' => 1]);
    }

    public function testSetCompliancePolicySettingsThrowsForGarbageEnforcementValue(): void
    {
        $this->expectExceptionMessage('Invalid enforcement value for the setting "PrivacyManager.IPAnonymisation"');

        $this->api->setCompliancePolicySettings($this->siteId, 'cnil_v1', ['PrivacyManager.IPAnonymisation' => 'banana']);
    }

    public function testSetCompliancePolicySettingsAnnouncesOnlyTheSettingsItChanged(): void
    {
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

    private function allowThirdPartyCookiesInTheConfig(): void
    {
        Config::getInstance()->Tracker = array_merge(
            Config::getInstance()->Tracker ?: [],
            ['use_third_party_id_cookie' => 1]
        );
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
