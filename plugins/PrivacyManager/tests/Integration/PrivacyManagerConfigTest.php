<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\PrivacyManager\tests\Integration;

use Piwik\Option;
use Piwik\Plugins\PrivacyManager\Config as PrivacyManagerConfig;
use Piwik\Plugins\PrivacyManager\API;
use Piwik\Plugins\PrivacyManager\ReferrerAnonymizer;
use Piwik\Tests\Framework\Fixture;
use Piwik\Tests\Framework\TestCase\IntegrationTestCase;
use Piwik\Tracker\Cache as TrackerCache;

/**
 * @group Plugins
 */
class PrivacyManagerConfigTest extends IntegrationTestCase
{
    /**
     * @var PrivacyManagerConfig
     */
    private $config;

    public function setUp(): void
    {
        parent::setUp();
        Fixture::createWebsite('2024-01-01 00:00:00');
        Fixture::createWebsite('2025-01-01 00:00:00');

        $this->config = new PrivacyManagerConfig();
    }

    private function setConfigSiteId(?int $siteId): void
    {
        $this->config->setIdSite($siteId);
    }

    public function testUseAnonymizedIpForVisitEnrichment()
    {
        $this->assertFalse($this->config->useAnonymizedIpForVisitEnrichment);

        $this->config->useAnonymizedIpForVisitEnrichment = true;

        $this->assertTrue($this->config->useAnonymizedIpForVisitEnrichment);

        $this->config->useAnonymizedIpForVisitEnrichment = false;

        $this->assertFalse($this->config->useAnonymizedIpForVisitEnrichment);
    }

    public function testDoNotTrackEnabled()
    {
        $this->assertFalse($this->config->doNotTrackEnabled);

        $this->config->doNotTrackEnabled = true;

        $this->assertTrue($this->config->doNotTrackEnabled);

        $this->config->doNotTrackEnabled = false;

        $this->assertFalse($this->config->doNotTrackEnabled);
    }

    public function testIpAnonymizerEnabled()
    {
        $this->assertTrue($this->config->ipAnonymizerEnabled);

        $this->config->ipAnonymizerEnabled = false;

        $this->assertFalse($this->config->ipAnonymizerEnabled);
    }

    public function testIpAnonymizerEnabledCnilPolicyDisabled()
    {
        API::getInstance()->setComplianceStatus('all', 'cnil_v1', $enabled = false);
        $this->assertTrue($this->config->ipAnonymizerEnabled);

        $this->config->ipAnonymizerEnabled = false;
        $this->assertFalse($this->config->ipAnonymizerEnabled);

        $this->setConfigSiteId(2);
        // site specific value missing, fallback to global
        $this->assertFalse($this->config->ipAnonymizerEnabled);
    }

    public function testIpAnonymizerEnabledCnilPolicyEnabled()
    {
        API::getInstance()->setComplianceStatus('all', 'cnil_v1', $enabled = true);
        $this->assertTrue($this->config->ipAnonymizerEnabled);

        $this->config->ipAnonymizerEnabled = false;
        $this->assertTrue($this->config->ipAnonymizerEnabled);

        $this->setConfigSiteId(2);
        // site specific value missing, fallback to global previously set to false, but policy overridden to true again
        $this->assertTrue($this->config->ipAnonymizerEnabled);

        $this->config->ipAnonymizerEnabled = false;
        $this->assertTrue($this->config->ipAnonymizerEnabled);
    }

    public function testIpAddressMaskLength()
    {
        $this->assertSame(2, $this->config->ipAddressMaskLength);

        $this->config->ipAddressMaskLength = 19;

        $this->assertSame(19, $this->config->ipAddressMaskLength);
    }

    public function testIpAddressMaskLengthCnilPolicyDisabled()
    {
        $this->setConfigSiteId(null);

        API::getInstance()->setComplianceStatus('all', 'cnil_v1', $enabled = false);
        $this->assertSame(2, $this->config->ipAddressMaskLength);

        $this->config->ipAddressMaskLength = 1;
        $this->assertSame(1, $this->config->ipAddressMaskLength);

        $this->config->ipAddressMaskLength = 3;
        $this->setConfigSiteId(2);
        // site specific value missing, fallback to global
        $this->assertSame(3, $this->config->ipAddressMaskLength);

        // set weaker value than the policy requires
        $this->config->ipAddressMaskLength = 1;
        $this->assertSame(1, $this->config->ipAddressMaskLength);
    }

    public function testIpAddressMaskLengthCnilPolicyEnabled()
    {
        API::getInstance()->setComplianceStatus('all', 'cnil_v1', $enabled = true);
        $this->assertSame(2, $this->config->ipAddressMaskLength);

        $this->config->ipAddressMaskLength = 1;
        $this->assertSame(2, $this->config->ipAddressMaskLength);

        $this->setConfigSiteId(2);
        // set stronger value than the policy requires
        $this->config->ipAddressMaskLength = 3;
        $this->assertSame(3, $this->config->ipAddressMaskLength);

        // set weaker value than the policy requires
        $this->config->ipAddressMaskLength = 1;
        $this->assertSame(2, $this->config->ipAddressMaskLength);
    }

    public function testAnonymizeOrderId()
    {
        $this->assertFalse($this->config->anonymizeOrderId);

        $this->config->anonymizeOrderId = true;

        $this->assertTrue($this->config->anonymizeOrderId);
    }

    public function testAnonymizeUserId()
    {
        $this->assertFalse($this->config->anonymizeUserId);

        $this->config->anonymizeUserId = true;

        $this->assertTrue($this->config->anonymizeUserId);
    }

    public function testAnonymizeReferrer()
    {
        $this->assertSame('', $this->config->anonymizeReferrer);

        $this->config->anonymizeReferrer = ReferrerAnonymizer::EXCLUDE_PATH;

        $this->assertSame(ReferrerAnonymizer::EXCLUDE_PATH, $this->config->anonymizeReferrer);
    }

    public function testAnonymizeReferrerCnilPolicyDisabled()
    {
        $this->setConfigSiteId(null);

        API::getInstance()->setComplianceStatus('all', 'cnil_v1', $enabled = false);
        $this->assertSame(ReferrerAnonymizer::EXCLUDE_NONE, $this->config->anonymizeReferrer);

        $this->config->anonymizeReferrer = ReferrerAnonymizer::EXCLUDE_QUERY;
        $this->assertSame(ReferrerAnonymizer::EXCLUDE_QUERY, $this->config->anonymizeReferrer);

        $this->config->anonymizeReferrer = ReferrerAnonymizer::EXCLUDE_PATH;
        $this->setConfigSiteId(2);
        // site specific value missing, fallback to global
        $this->assertSame(ReferrerAnonymizer::EXCLUDE_PATH, $this->config->anonymizeReferrer);

        // set weaker value than the policy requires
        $this->config->anonymizeReferrer = ReferrerAnonymizer::EXCLUDE_QUERY;
        $this->assertSame(ReferrerAnonymizer::EXCLUDE_QUERY, $this->config->anonymizeReferrer);
    }

    public function testAnonymizeReferrerCnilPolicyEnabled()
    {
        API::getInstance()->setComplianceStatus('all', 'cnil_v1', $enabled = true);
        $this->assertSame(ReferrerAnonymizer::EXCLUDE_PATH, $this->config->anonymizeReferrer);

        $this->config->anonymizeReferrer = ReferrerAnonymizer::EXCLUDE_QUERY;
        $this->assertSame(ReferrerAnonymizer::EXCLUDE_PATH, $this->config->anonymizeReferrer);

        $this->setConfigSiteId(2);
        // set stronger value than the policy requires
        $this->config->anonymizeReferrer = ReferrerAnonymizer::EXCLUDE_ALL;
        $this->assertSame(ReferrerAnonymizer::EXCLUDE_ALL, $this->config->anonymizeReferrer);

        // set weaker value than the policy requires
        $this->config->anonymizeReferrer = ReferrerAnonymizer::EXCLUDE_QUERY;
        $this->assertSame(ReferrerAnonymizer::EXCLUDE_PATH, $this->config->anonymizeReferrer);
    }

    /**
     * The tracker needs the value the admin configured themselves as well as the one being
     * enforced, and must get it without querying - hence from the tracker cache rather than from
     * ReferrerAnonymisation::getCustomValue().
     */
    public function testGetConfiguredValueReturnsTheAdminsOwnValueWhileAPolicyEnforcesAStricterOne()
    {
        API::getInstance()->setComplianceStatus('all', 'cnil_v1', $enabled = true);

        $this->config->anonymizeReferrer = ReferrerAnonymizer::EXCLUDE_QUERY;

        $this->assertSame(ReferrerAnonymizer::EXCLUDE_PATH, $this->config->anonymizeReferrer, 'the policy should be enforced');
        $this->assertSame(ReferrerAnonymizer::EXCLUDE_QUERY, $this->config->getConfiguredValue('anonymizeReferrer'));
    }

    /**
     * Consent lifts the IP anonymisation a policy enforces back to the admin's own settings, so the
     * tracker needs both of them as configured, and both from the same site.
     */
    public function testGetConfiguredValueReturnsTheAdminsOwnIpSettingsWhileAPolicyEnforcesStricterOnes()
    {
        API::getInstance()->setComplianceStatus('all', 'cnil_v1', $enabled = true);

        $this->setConfigSiteId(2);
        $this->config->ipAnonymizerEnabled = false;
        $this->config->ipAddressMaskLength = 1;

        $this->assertTrue($this->config->ipAnonymizerEnabled, 'the policy should be enforced');
        $this->assertSame(2, $this->config->ipAddressMaskLength, 'the policy should be enforced');
        $this->assertFalse($this->config->getConfiguredValue('ipAnonymizerEnabled'));
        $this->assertSame(1, $this->config->getConfiguredValue('ipAddressMaskLength'));
    }

    /**
     * A tracker cache written before the admin's own values were cached alongside the enforced ones
     * has no entry for them. That must not read as anonymisation being off: the values the policy
     * enforces stand, so consent lifts nothing until the cache is rebuilt.
     */
    public function testGetConfiguredIpSettingsKeepThePolicysMaskWhenTheTrackerCacheLacksThem()
    {
        $this->setConfigSiteId(1);
        $this->config->ipAnonymizerEnabled = false;
        $this->config->ipAddressMaskLength = 1;
        API::getInstance()->setComplianceStatus('all', 'cnil_v1', $enabled = true);

        $siteCache = TrackerCache::getCacheWebsiteAttributes(1);
        $this->assertFalse($siteCache['PrivacyManager.ipAnonymizerEnabledConfiguredValue'], 'precondition: the value is cached');
        unset($siteCache['PrivacyManager.ipAnonymizerEnabledConfiguredValue'], $siteCache['PrivacyManager.ipAddressMaskLengthConfiguredValue']);
        TrackerCache::$cache->save(1, $siteCache);

        $generalCache = TrackerCache::getCacheGeneral();
        unset($generalCache['PrivacyManager.ipAnonymizerEnabledConfiguredValue'], $generalCache['PrivacyManager.ipAddressMaskLengthConfiguredValue']);
        TrackerCache::setCacheGeneral($generalCache);

        $this->assertTrue($this->config->getConfiguredValue('ipAnonymizerEnabled'));
        $this->assertSame(2, $this->config->getConfiguredValue('ipAddressMaskLength'));
    }

    /**
     * A tracker cache written before the configured value was kept in it says nothing about what
     * the admin chose, so the enforced value stands: falling back to the setting's default could
     * be less strict than what the admin chose themselves.
     */
    public function testGetConfiguredValueKeepsTheEnforcedValueWhereTheCacheLacksTheConfiguredOne()
    {
        $idSite = Fixture::createWebsite('2024-01-01 00:00:00');

        $siteCache = TrackerCache::getCacheWebsiteAttributes($idSite);
        $siteCache['PrivacyManager.anonymizeReferrer'] = ReferrerAnonymizer::EXCLUDE_ALL;
        unset($siteCache['PrivacyManager.anonymizeReferrerConfiguredValue']);
        TrackerCache::$cache->save($idSite, $siteCache);

        // written before the configured value was kept, the general cache lacks it too
        $generalCache = TrackerCache::getCacheGeneral();
        unset($generalCache['PrivacyManager.anonymizeReferrerConfiguredValue']);
        TrackerCache::setCacheGeneral($generalCache);

        $config = new PrivacyManagerConfig($idSite);

        $this->assertSame(ReferrerAnonymizer::EXCLUDE_ALL, $config->getConfiguredValue('anonymizeReferrer'));
        $this->assertFalse($config->isConfiguredValueOverriddenByPolicy());
    }

    public function testGetConfiguredValueOfTheOrderIdAnonymisationIgnoresThePolicy()
    {
        API::getInstance()->setComplianceStatus('all', 'cnil_v1', $enabled = true);

        $this->assertTrue($this->config->anonymizeOrderId, 'the policy should be enforced');
        $this->assertFalse($this->config->getConfiguredValue('anonymizeOrderId'));
    }

    /**
     * An admin who turns order ID anonymisation on for the whole instance has it applied to every
     * site, as it is where no policy is enforced, even one that stores its own value as off.
     */
    public function testConfiguredValueOfTheOrderIdAnonymisationIsTheStricterOfTheInstanceAndTheSite()
    {
        Option::set('PrivacyManager.anonymizeOrderId', '1');
        Option::set('PrivacyManager.idSite(1).anonymizeOrderId', '0');

        $trackerCache = [];
        $this->config->setIdSite(1);
        $content = $this->config->setTrackerCache($trackerCache);

        $this->assertTrue($content['PrivacyManager.anonymizeOrderIdConfiguredValue']);
    }

    /**
     * A tracker cache written before the configured value was cached in it says nothing about
     * what the admin configured, so the enforced value stands.
     */
    public function testGetConfiguredOrderIdAnonymisationFallsBackToTheEnforcedValueWhenItIsNotCached()
    {
        API::getInstance()->setComplianceStatus('all', 'cnil_v1', $enabled = true);

        $generalCache = TrackerCache::getCacheGeneral();
        unset($generalCache['PrivacyManager.anonymizeOrderIdConfiguredValue']);
        TrackerCache::setCacheGeneral($generalCache);

        $this->assertTrue($this->config->getConfiguredValue('anonymizeOrderId'));
    }

    /**
     * Right after a deploy, a site's tracker cache entry can predate the configured value while
     * the general entry already holds it. The general value says nothing about a site whose admin
     * turned order ID anonymisation on for that site alone, so the enforced value stands until the
     * site's entry is rewritten.
     */
    public function testGetConfiguredOrderIdAnonymisationKeepsTheEnforcedValueWhereOnlyTheSitesEntryLacksIt()
    {
        API::getInstance()->setComplianceStatus('all', 'cnil_v1', $enabled = true);
        $idSite = Fixture::createWebsite('2024-01-01 00:00:00');

        $siteCache = TrackerCache::getCacheWebsiteAttributes($idSite);
        unset($siteCache['PrivacyManager.anonymizeOrderIdConfiguredValue']);
        TrackerCache::$cache->save($idSite, $siteCache);

        $generalCache = TrackerCache::getCacheGeneral();
        $generalCache['PrivacyManager.anonymizeOrderIdConfiguredValue'] = false;
        TrackerCache::setCacheGeneral($generalCache);

        $config = new PrivacyManagerConfig($idSite);

        $this->assertTrue($config->getConfiguredValue('anonymizeOrderId'));
    }

    public function testGetConfiguredValueRejectsASettingItIsNotCachedFor()
    {
        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('The configured value of anonymizeUserId is not available to the tracker');

        $this->config->getConfiguredValue('anonymizeUserId');
    }

    public function testSetTrackerCacheContent()
    {
        $trackerCache = ['existingEntry' => 'test'];
        $content = $this->config->setTrackerCache($trackerCache);

        $expected = [
            'existingEntry' => 'test',
            'PrivacyManager.ipAddressMaskLength' => 2,
            'PrivacyManager.ipAddressMaskLengthConfiguredValue' => 2,
            'PrivacyManager.ipAnonymizerEnabled' => true,
            'PrivacyManager.ipAnonymizerEnabledConfiguredValue' => true,
            'PrivacyManager.doNotTrackEnabled'   => false,
            'PrivacyManager.anonymizeUserId'     => false,
            'PrivacyManager.anonymizeOrderId'    => false,
            'PrivacyManager.anonymizeOrderIdConfiguredValue' => false,
            'PrivacyManager.anonymizeReferrer'   => '',
            'PrivacyManager.anonymizeReferrerConfiguredValue' => '',
            'PrivacyManager.useAnonymizedIpForVisitEnrichment' => false,
            'PrivacyManager.forceCookielessTracking' => false,
            'PrivacyManager.randomizeConfigId' => false,
        ];

        $this->assertEquals($expected, $content);
    }

    public function testSetTrackerCacheContentShouldGetValuesFromConfig()
    {
        Option::set('PrivacyManager.ipAddressMaskLength', '232');

        $trackerCache = ['existingEntry' => 'test'];
        $content = $this->config->setTrackerCache($trackerCache);

        $this->assertEquals(232, $content['PrivacyManager.ipAddressMaskLength']);
    }

    public function testSetTrackerCacheContentShouldGetValuesFromConfigForSite()
    {
        Option::set('PrivacyManager.idSite(1).ipAddressMaskLength', '345');

        $trackerCache = ['existingEntry' => 'test'];
        $this->config->setIdSite(1);
        $content = $this->config->setTrackerCache($trackerCache);

        $this->assertEquals(345, $content['PrivacyManager.ipAddressMaskLength']);
    }

    public function testSetTrackerCacheContentForSiteShouldFallbackToGlobalSettings()
    {
        Option::set('PrivacyManager.anonymizeReferrer', ReferrerAnonymizer::EXCLUDE_QUERY);

        $trackerCache = ['existingEntry' => 'test'];
        $this->config->setIdSite(1);
        $content = $this->config->setTrackerCache($trackerCache);

        $this->assertEquals(ReferrerAnonymizer::EXCLUDE_QUERY, $content['PrivacyManager.anonymizeReferrer']);
    }

    public function testDirectSettingGlobalConfigIsReflectedViaFallbackForSite()
    {
        $this->config->setIdSite(null);
        $this->config->randomizeConfigId = true;
        $this->config->setIdSite(2);

        $this->assertEquals(true, $this->config->randomizeConfigId);
    }
}
