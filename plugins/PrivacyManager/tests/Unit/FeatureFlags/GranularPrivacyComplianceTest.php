<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

declare(strict_types=1);

namespace Piwik\Plugins\PrivacyManager\tests\Unit\FeatureFlags;

use PHPUnit\Framework\TestCase;
use Piwik\Plugins\FeatureFlags\FeatureFlagManager;
use Piwik\Plugins\FeatureFlags\Storage\ConfigFeatureFlagStorage;
use Piwik\Tests\Framework\Mock\FakeConfig;
use Piwik\Tests\Framework\Mock\FakeLogger;

/**
 * @group PrivacyManager
 */
class GranularPrivacyComplianceTest extends TestCase
{
    /**
     * Plugins written for Matomo 6.0 may still check this flag before using the granular compliance policy
     * settings, which are now always available, so it must stay active whatever the config says.
     */
    public function testStaysActiveEvenWhenTheConfigDisablesIt(): void
    {
        $featureFlagManager = new FeatureFlagManager(
            [new ConfigFeatureFlagStorage(new FakeConfig(['FeatureFlags' => ['GranularPrivacyCompliance_feature' => 'disabled']]))],
            new FakeLogger()
        );

        $this->assertTrue($featureFlagManager->isFeatureActive('Piwik\Plugins\PrivacyManager\FeatureFlags\GranularPrivacyCompliance'));
    }
}
