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
 * Always active. Plugins that still check it keep applying compliance policy settings.
 *
 * @deprecated since Matomo 6.1.0, compliance policy settings always apply. Will be removed in Matomo 7.
 */
class PrivacyCompliance implements FeatureFlagInterface, ForcedFeatureFlagStateInterface
{
    public function getName(): string
    {
        return 'PrivacyCompliance';
    }

    public function getForcedFeatureFlagState(): bool
    {
        return true;
    }
}
