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
class PrivacyComplianceTest extends TestCase
{
    /**
     * Premium plugins apply compliance policy settings only while this flag is active, and they check it by
     * its class name, so removing the class would silently stop them applying a policy.
     */
    public function testStaysActiveForPluginsCheckingItByClassNameEvenWhenTheConfigDisablesIt(): void
    {
        $featureFlagManager = new FeatureFlagManager(
            [new ConfigFeatureFlagStorage(new FakeConfig(['FeatureFlags' => ['PrivacyCompliance_feature' => 'disabled']]))],
            new FakeLogger()
        );

        $this->assertTrue($featureFlagManager->isFeatureActive('Piwik\Plugins\PrivacyManager\FeatureFlags\PrivacyCompliance'));
    }
}
