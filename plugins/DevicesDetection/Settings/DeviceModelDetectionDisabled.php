<?php

namespace Piwik\Plugins\DevicesDetection\Settings;

use Piwik\Piwik;
use Piwik\Plugins\PrivacyManager\Settings\ConsentAwareAnalytics;
use Piwik\Plugins\PrivacyManager\Settings\CompliancePolicyEnforcedSetting;
use Piwik\Policy\CnilPolicy;

class DeviceModelDetectionDisabled extends CompliancePolicyEnforcedSetting
{
    public static function getTitle(): string
    {
        return Piwik::translate('DevicesDetection_DeviceModelDetectionDisabled');
    }

    public static function getWhatItDoes(?int $idSite = null): string
    {
        return ConsentAwareAnalytics::translateForScope($idSite, 'DevicesDetection_DeviceModelDetectionDisabledWhatItDoes');
    }

    public static function getImpact(?int $idSite = null): string
    {
        return ConsentAwareAnalytics::translateForScope($idSite, 'DevicesDetection_DeviceModelDetectionDisabledImpact');
    }

    public static function getComplianceRequirementNote(?int $idSite = null): string
    {
        return ConsentAwareAnalytics::translateForScope($idSite, 'DevicesDetection_DeviceModelDetectionDisabledRequirementNote');
    }

    public static function getPolicyOrder(): int
    {
        return 25;
    }

    public static function getPolicyRequirements(): array
    {
        return [
            CnilPolicy::class => true,
        ];
    }
}
