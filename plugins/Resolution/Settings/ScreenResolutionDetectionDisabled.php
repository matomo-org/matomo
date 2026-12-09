<?php

namespace Piwik\Plugins\Resolution\Settings;

use Piwik\Piwik;
use Piwik\Plugins\PrivacyManager\Settings\CompliancePolicyEnforcedSetting;
use Piwik\Plugins\PrivacyManager\Settings\ConsentAwareAnalytics;
use Piwik\Policy\CnilPolicy;

class ScreenResolutionDetectionDisabled extends CompliancePolicyEnforcedSetting
{
    public static function getTitle(): string
    {
        return Piwik::translate('Resolution_ScreenResolutionDetectionDisabled');
    }

    public static function getWhatItDoes(?int $idSite = null): string
    {
        return ConsentAwareAnalytics::translateForScope($idSite, 'Resolution_ScreenResolutionDetectionDisabledWhatItDoes');
    }

    public static function getImpact(?int $idSite = null): string
    {
        return ConsentAwareAnalytics::translateForScope($idSite, 'Resolution_ScreenResolutionDetectionDisabledImpact');
    }

    public static function getComplianceRequirementNote(?int $idSite = null): string
    {
        return ConsentAwareAnalytics::translateForScope($idSite, 'Resolution_ScreenResolutionDetectionDisabledRequirementNote');
    }

    public static function getPolicyOrder(): int
    {
        return 30;
    }

    public static function getPolicyRequirements(): array
    {
        return [
            CnilPolicy::class => true,
        ];
    }
}
