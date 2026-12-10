<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

declare(strict_types=1);

namespace Piwik\Plugins\PrivacyManager\FeatureFlags;

use Piwik\Plugins\FeatureFlags\FeatureFlagInterface;
use Piwik\Plugins\FeatureFlags\ForcedFeatureFlagStateInterface;

/**
 * Always active. Matomo no longer checks it: granular compliance policy settings are always available.
 *
 * @deprecated since Matomo 6.1.0, granular compliance policy settings are always available. Will be removed in Matomo 7.
 */
class GranularPrivacyCompliance implements FeatureFlagInterface, ForcedFeatureFlagStateInterface
{
    public function getName(): string
    {
        return 'GranularPrivacyCompliance';
    }

    public function getForcedFeatureFlagState(): bool
    {
        return true;
    }
}
