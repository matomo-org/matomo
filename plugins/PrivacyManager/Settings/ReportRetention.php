<?php

namespace Piwik\Plugins\PrivacyManager\Settings;

use Piwik\Piwik;
use Piwik\Plugins\PrivacyManager\Controller;
use Piwik\Plugins\PrivacyManager\PrivacyManager;
use Piwik\Policy\PolicyEnforcementBypass;
use Piwik\Settings\Interfaces\ConfigSettingInterface;
use Piwik\Settings\Interfaces\PolicyComparisonInterface;
use Piwik\Settings\Interfaces\SettingValueInterface;
use Piwik\Settings\Interfaces\Traits\PolicyComparisonTrait;
use Piwik\Settings\Interfaces\Traits\Getters\ConfigGetterTrait;
use Piwik\Policy\CnilPolicy;
use Piwik\Settings\Interfaces\OptionSettingInterface;
use Piwik\Settings\Interfaces\Traits\Getters\OptionGetterTrait;

/**
 * @implements ConfigSettingInterface<int|null>
 * @implements PolicyComparisonInterface<int|null>
 * @implements SettingValueInterface<int|null>
 */
class ReportRetention implements
    OptionSettingInterface,
    ConfigSettingInterface,
    PolicyComparisonInterface,
    SettingValueInterface
{
    /**
     * @use ConfigGetterTrait<int|null>
     */
    use ConfigGetterTrait;

    /**
     * @use PolicyComparisonTrait<int|null>
     */
    use PolicyComparisonTrait;

    use OptionGetterTrait;

    private ?int $value;

    private function __construct(?int $value)
    {
        $this->value = $value;
    }

    public function getValue()
    {
        return $this->value;
    }

    protected static function getConfigSettingName(): string
    {
        return 'delete_logs_older_than';
    }

    protected static function getConfigSection(): string
    {
        return 'Deletelogs';
    }

    protected static function getOptionName(?int $idSite = null): string
    {
        return 'delete_logs_older_than';
    }

    public static function getTitle(): string
    {
        return Piwik::translate('PrivacyManager_RetentionPeriodPolicySettingTitle');
    }

    public static function getWhatItDoes(?int $idSite = null): string
    {
        if (!self::isRawDataDeletionEnabled()) {
            // while the deletion settings may only be changed in the config, the UI cannot turn it on
            $key = Controller::isDataPurgeSettingsEnabled()
                ? 'PrivacyManager_RetentionPeriodPolicySettingWhatItDoesDeletionOff'
                : 'PrivacyManager_RetentionPeriodPolicySettingWhatItDoesDeletionOffInConfig';

            return Piwik::translate($key, [self::getPolicyRequirements()[CnilPolicy::class]]);
        }

        return Piwik::translate('PrivacyManager_RetentionPeriodPolicySettingWhatItDoes2', [
            self::getInstance($idSite)->getValue(),
            self::getPolicyRequirements()[CnilPolicy::class],
        ]);
    }

    public static function getImpact(?int $idSite = null): string
    {
        if (!self::isRawDataDeletionEnabled()) {
            return Piwik::translate('PrivacyManager_RetentionPeriodPolicySettingImpactDeletionOff');
        }

        return Piwik::translate('PrivacyManager_RetentionPeriodPolicySettingImpact', [self::getInstance($idSite)->getValue()]);
    }

    public static function getComplianceRequirementNote(?int $idSite = null): string
    {
        if (!self::isRawDataDeletionEnabled()) {
            return Piwik::translate('PrivacyManager_RetentionPeriodPolicySettingRequirementNoteDeletionOff');
        }

        $currentValue = self::getInstance($idSite)->getValue();
        return Piwik::translate('PrivacyManager_RetentionPeriodPolicySettingRequirementNote', $currentValue);
    }

    public static function getInlineHelp(): string
    {
        return '';
    }

    public static function getPolicyOrder(): int
    {
        return 100;
    }

    public static function getPolicyRequirements(): array
    {
        $policyValues = [];
        $policyValues[CnilPolicy::class] = 759;

        return $policyValues;
    }

    public static function getPolicyConstraintType(string $policy): string
    {
        // a policy caps how long data may be kept, retaining it for less stays compliant
        return PolicyComparisonInterface::POLICY_CONSTRAINT_MAX;
    }

    public static function getInstance(?int $idSite = null): self
    {
        $values = self::getPolicyRequiredValues($idSite);
        $optionValue = self::getOptionValue($idSite);
        $values['option'] = isset($optionValue) ? (int) $optionValue : null;
        if (is_null($values['option'])) {
            $values['config'] = self::getConfigValue();
        }
        $strictest = self::getStrictestValueFromArray($values);
        return new self($strictest);
    }

    public static function isCompliant(string $policy, ?int $idSite = null): bool
    {
        $policyValues = self::getPolicyRequirements();

        if (!array_key_exists($policy, $policyValues)) {
            return true;
        }

        // a retention period only limits how long raw data is kept once old raw data is actually
        // deleted, so it is not met while that deletion is turned off
        if (!self::isRawDataDeletionEnabled()) {
            return false;
        }

        $currentValue = self::getInstance($idSite)->getValue();

        return $currentValue <= $policyValues[$policy];
    }

    /**
     * The retention period old raw data is deleted after once the given policy enforces it: the
     * policy only caps the period, so a shorter one configured in Matomo is kept.
     */
    public static function getValueOnceEnforced(string $policy): int
    {
        $ownValue = PolicyEnforcementBypass::run(static function (): int {
            return (int) self::getInstance()->getValue();
        });

        return (int) self::compareStrictness($ownValue, self::getPolicyRequirements()[$policy]);
    }

    private static function isRawDataDeletionEnabled(): bool
    {
        return !empty(PrivacyManager::getPurgeDataSettings()['delete_logs_enable']);
    }

    protected static function compareStrictness($value1, $value2)
    {
        if ($value1 <= $value2) {
            return $value1;
        }
        return $value2;
    }
}
