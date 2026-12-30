<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

declare(strict_types=1);

namespace Piwik\Tests\Integration\Updates;

use Piwik\Config;
use Piwik\Container\StaticContainer;
use Piwik\Plugins\PrivacyManager\Settings\IPAnonymisation;
use Piwik\Plugins\UserId\Settings\UserIdDisabled;
use Piwik\Policy\CnilPolicy;
use Piwik\Policy\PolicyManager;
use Piwik\Tests\Framework\Fixture;
use Piwik\Tests\Framework\TestCase\IntegrationTestCase;
use Piwik\Updater;
use Piwik\Updates\Updates_6_2_0_b1;

require_once __DIR__ . '/../../../../core/Updates/6.2.0-b1.php';

/**
 * @group Updates
 * @group PolicySettings
 */
class Updates620b1Test extends IntegrationTestCase
{
    /** @var int */
    private $siteWithPolicy;

    /** @var int */
    private $siteWithoutPolicy;

    public function setUp(): void
    {
        parent::setUp();

        $this->siteWithPolicy = (int) Fixture::createWebsite('2020-01-01 00:00:00');
        $this->siteWithoutPolicy = (int) Fixture::createWebsite('2020-01-01 00:00:00');

        PolicyManager::setPolicyActiveStatus(CnilPolicy::class, true, $this->siteWithPolicy);
    }

    public function testKeepsASettingTurnedOffForAllWebsitesOffOnAWebsiteWithItsOwnPolicy(): void
    {
        IPAnonymisation::setEnforced(false);
        $this->assertTrue(IPAnonymisation::isEnforced($this->siteWithPolicy));

        $this->runUpdate();

        $this->assertFalse(IPAnonymisation::isEnforced($this->siteWithPolicy));
        $this->assertFalse(IPAnonymisation::getStoredEnforcementState($this->siteWithPolicy));
        $this->assertNull(IPAnonymisation::getStoredEnforcementState($this->siteWithoutPolicy));
        // the other settings of the policy were not turned off, so they stay enforced
        $this->assertTrue(UserIdDisabled::isEnforced($this->siteWithPolicy));
        $this->assertNull(UserIdDisabled::getStoredEnforcementState($this->siteWithPolicy));
    }

    public function testLeavesAWebsiteWithAStateOfItsOwnAlone(): void
    {
        IPAnonymisation::setEnforced(false);
        IPAnonymisation::setEnforced(true, $this->siteWithPolicy);

        $this->runUpdate();

        $this->assertTrue(IPAnonymisation::getStoredEnforcementState($this->siteWithPolicy));
        $this->assertTrue(IPAnonymisation::isEnforced($this->siteWithPolicy));
    }

    public function testChangesNothingWithoutASettingTurnedOffForAllWebsites(): void
    {
        IPAnonymisation::setEnforced(true);

        $this->runUpdate();

        foreach ([$this->siteWithPolicy, $this->siteWithoutPolicy] as $idSite) {
            $this->assertNull(IPAnonymisation::getStoredEnforcementState($idSite));
            $this->assertNull(UserIdDisabled::getStoredEnforcementState($idSite));
        }
    }

    public function testChangesNothingWhileTheConfigSetsThePolicy(): void
    {
        IPAnonymisation::setEnforced(false);
        Config::getInstance()->CnilPolicy = ['cnil_v1_policy_enabled' => 1];

        $this->runUpdate();

        $this->assertNull(IPAnonymisation::getStoredEnforcementState($this->siteWithPolicy));
    }

    public function testCanRunTwice(): void
    {
        IPAnonymisation::setEnforced(false);

        $this->runUpdate();
        $this->runUpdate();

        $this->assertFalse(IPAnonymisation::isEnforced($this->siteWithPolicy));
        $this->assertNull(IPAnonymisation::getStoredEnforcementState($this->siteWithoutPolicy));
    }

    private function runUpdate(): void
    {
        StaticContainer::get(Updates_6_2_0_b1::class)->doUpdate(new Updater());
    }
}
