<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\PrivacyManager;

use Piwik\Exception\DI\DependencyException;
use Piwik\Exception\DI\NotFoundException;
use Piwik\Option;
use Piwik\Plugins\PrivacyManager\Settings\ReferrerAnonymisation as ReferrerAnonymizationSettings;
use Piwik\Tracker\Cache;
use Piwik\Plugins\PrivacyManager\Settings\IpAddressMaskLength as IpAddressMaskLengthSetting;
use Piwik\Plugins\PrivacyManager\Settings\IPAnonymisation as IPAnonymisationSetting;
use Piwik\Plugins\Ecommerce\Settings\OrderIdAnonymization as OrderIdAnonymizationSetting;

/**
 * @property bool $doNotTrackEnabled    Enable / Disable Do Not Track {@see DoNotTrackHeaderChecker}
 * @property bool $ipAnonymizerEnabled  Enable / Disable IP Anonymizer {@see IPAnonymizer}
 * @property bool $useAnonymizedIpForVisitEnrichment Set this setting to 0 to let plugins use the full
 *                                      non-anonymized IP address when enriching visitor information.
 *                                      When set to 1, by default, Geo Location via geoip and Provider reverse name lookups
 *                                      will use the anonymized IP address when anonymization is enabled.
 * @property int  $ipAddressMaskLength  Anonymize a visitor's IP address after testing for "Ip exclude"
 *                                      This value is the level of anonymization Piwik will use; if the IP
 *                                      anonymization is deactivated, this value is ignored. For IPv4/IPv6 addresses,
 *                                      valid values are the number of octets in IP address to mask (from 0 to 4).
 *                                      For IPv6 addresses 0..4 means that 0, 64, 80, 104 or all bits are masked.
 * @property bool $forceCookielessTracking If enabled, Matomo will try to force tracking without cookies
 * @property bool $anonymizeUserId      If enabled, it will pseudo anonymize the User ID
 * @property bool $anonymizeOrderId     If enabled, it will anonymize the Order ID
 * @property string  $anonymizeReferrer  Whether the referrer should be anonymized and how it much it should be anonymized
 * @property bool $randomizeConfigId    If enabled, Matomo will generate a new random Config ID (fingerprint) for each tracking request
 */
class Config
{
    /**
     * If provided, tells the config to only apply to a specific site ID.
     */
    private ?int $idSite = null;

    /**
     * Suffix of the tracker cache entries holding a setting's configured value, that is the value
     * an admin set themselves, before the stricter requirement a compliance policy may enforce on
     * top of it.
     */
    public const CONFIGURED_VALUE_CACHE_SUFFIX = 'ConfiguredValue';

    /**
     * Settings that consent lifts back to the value the admin configured themselves. The tracker
     * needs that configured value alongside the enforced one, and
     * ConsentAwareAnalytics::hasRelaxableRestriction() counts each of them where a policy enforces
     * something else, so adding a setting here is all either needs. Caching it for every setting
     * would only duplicate entries a policy can never override.
     */
    private const CACHE_CONFIGURED_VALUE_FOR = ['anonymizeReferrer', 'anonymizeOrderId', 'ipAnonymizerEnabled', 'ipAddressMaskLength'];

    public function __construct(?int $idSite = null)
    {
        $this->setIdSite($idSite);
    }

    private $properties = [
        'useAnonymizedIpForVisitEnrichment' => ['type' => 'boolean', 'default' => false],
        'ipAddressMaskLength'               => ['type' => 'integer', 'default' => 2],
        'doNotTrackEnabled'                 => ['type' => 'boolean', 'default' => false],
        'ipAnonymizerEnabled'               => ['type' => 'boolean', 'default' => true],
        'forceCookielessTracking'           => ['type' => 'boolean', 'default' => false],
        'anonymizeUserId'                   => ['type' => 'boolean', 'default' => false],
        'anonymizeOrderId'                  => ['type' => 'boolean', 'default' => false],
        'anonymizeReferrer'                 => ['type' => 'string', 'default' => ''],
        'randomizeConfigId'                 => ['type' => 'boolean', 'default' => false],
    ];

    public function __set($name, $value)
    {
        if (!array_key_exists($name, $this->properties)) {
            throw new \Exception(sprintf('Property %s does not exist', $name));
        }

        $this->set($name, $value, $this->properties[$name]);
    }

    public function __get($name)
    {
        if (!array_key_exists($name, $this->properties)) {
            throw new \Exception(sprintf('Property %s does not exist', $name));
        }

        return $this->getFromTrackerCache($name, $this->properties[$name]);
    }

    public function prefix(string $optionName, bool $addIdSite = true): string
    {
        // if requested, adding the site ID in the middle to have all the site-specific settings together
        return 'PrivacyManager.' . (($addIdSite && $this->idSite) ? "idSite($this->idSite)." : '') . $optionName;
    }

    private function getFromSpecificTrackerCache(string $name, array $cache, array $config, bool $useFallback = true)
    {
        if (array_key_exists($name, $cache)) {
            $value = $cache[$name];
            settype($value, $config['type']);

            return $value;
        }

        return $useFallback ? $config['default'] : null;
    }

    private function getFromTrackerCache(string $name, array $config)
    {
        $generalCache = Cache::getCacheGeneral();
        $name = $this->prefix($name, false); // when getting from tracker cache, we always want the generic name
        if ($this->idSite) {
            $cache = Cache::getCacheWebsiteAttributes($this->idSite);
        } else {
            $cache = $generalCache; // so that we always have some cache to check below
        }

        // check specific cache first, if no value found there return from general cache or use default
        $valueSite = $this->getFromSpecificTrackerCache($name, $cache, $config, $useFallback = false);
        $valueGeneralWithFallback = $this->getFromSpecificTrackerCache($name, $generalCache, $config);

        return $valueSite ?? $valueGeneralWithFallback;
    }

    /**
     * If PrivacyCompliance is enabled and specific settings are requested, return their value, otherwise
     * return a provided option value
     *
     * @param false|string $optionValue
     * @return int|mixed|null
     * @throws DependencyException
     * @throws NotFoundException
     */
    private function getOptionValueWithPrivacyComplianceOverride(string $name, ?int $idSite, $optionValue)
    {
        if ($name === 'ipAddressMaskLength') {
            return IpAddressMaskLengthSetting::getInstance($idSite)->getValue();
        }
        if ($name === 'ipAnonymizerEnabled') {
            return IPAnonymisationSetting::getInstance($idSite)->getValue();
        }
        if ($name === 'anonymizeReferrer') {
            return ReferrerAnonymizationSettings::getInstance($idSite)->getValue();
        }
        if ($name === 'anonymizeOrderId') {
            return OrderIdAnonymizationSetting::getInstance($idSite)->getValue();
        }

        return $optionValue;
    }

    /**
     * Get a value from the option table, with a potential compliance policy override and a fallback value
     * if there's no option stored for the given name yet
     *
     * @return mixed
     * @throws DependencyException
     * @throws NotFoundException
     */
    public function getFromOption(string $name, bool $allowPolicyComplianceOverride = true)
    {
        $optionValue = Option::get($this->prefix($name));
        $value = $allowPolicyComplianceOverride
            ? $this->getOptionValueWithPrivacyComplianceOverride($name, $this->idSite, $optionValue)
            : $optionValue;

        // fallback to global settings if we don't have specific site settings saved
        if (false === $value && !$this->hasSiteSpecificSettings($name)) {
            $optionValue = Option::get($this->prefix($name, false));
            $value = $allowPolicyComplianceOverride
                ? $this->getOptionValueWithPrivacyComplianceOverride($name, null, $optionValue)
                : $optionValue;
        }

        $config = $this->getPropertyConfig($name);

        if (isset($value) && false !== $value) {
            settype($value, $config['type']);
        } else {
            $value = $config['default'];
        }

        return $value;
    }

    private function set($name, $value, $config): void
    {
        if ('boolean' == $config['type']) {
            $value = $value ? '1' : '0';
        } else {
            settype($value, $config['type']);
        }

        Option::set($this->prefix($name), $value);
        Cache::deleteTrackerCache();
    }

    public function setIdSite(?int $idSite): void
    {
        if (null === $idSite || $idSite > 0) {
            $this->idSite = $idSite;
        }
    }

    public function setTrackerCache(array &$cacheContent): array
    {
        foreach ($this->getConfigPropertyNames() as $name) {
            // when setting tracker cache, we always want generic name
            $cacheContent[$this->prefix($name, false)] = $this->getFromOption($name);

            if (in_array($name, self::CACHE_CONFIGURED_VALUE_FOR, true)) {
                $cacheContent[$this->prefix($name . self::CONFIGURED_VALUE_CACHE_SUFFIX, false)]
                    = $this->getConfiguredValueFromOption($name);
            }
        }

        return $cacheContent;
    }

    /**
     * The value an admin configured for this setting themselves, as stored, for the tracker cache.
     *
     * @return mixed
     */
    private function getConfiguredValueFromOption(string $name)
    {
        if ($name === 'anonymizeOrderId') {
            // an admin may turn order ID anonymisation on for the whole instance or for one site,
            // and either applies, as it does where no policy is enforced
            // (see OrderIdAnonymizationSetting::getInstance())
            return OrderIdAnonymizationSetting::getCustomValue()
                || OrderIdAnonymizationSetting::getCustomValue($this->idSite);
        }

        return $this->getFromOption($name, $allowPolicyComplianceOverride = false);
    }

    /**
     * The value an admin configured for this setting themselves, without the stricter requirement a
     * compliance policy may be enforcing on top of it.
     *
     * Reads the tracker cache, so unlike {@see getFromOption()} it costs no query and is safe to
     * call while tracking.
     *
     * @return mixed
     */
    public function getConfiguredValue(string $name)
    {
        if (!in_array($name, self::CACHE_CONFIGURED_VALUE_FOR, true)) {
            throw new \Exception(sprintf('The configured value of %s is not available to the tracker', $name));
        }

        // a tracker cache written before this value was cached in it says nothing about what the
        // admin configured, so the enforced value stands rather than the setting's default, which
        // may be less strict than what the admin chose
        $config = $this->getPropertyConfig($name);
        $config['default'] = $this->__get($name);
        $cacheName = $name . self::CONFIGURED_VALUE_CACHE_SUFFIX;

        if ($this->idSite) {
            // a site's entry always holds this value once written, so an entry without it is one
            // written before it was cached: the general entry would then stand in for a value the
            // admin may have configured for this site alone
            return $this->getFromSpecificTrackerCache(
                $this->prefix($cacheName, false),
                Cache::getCacheWebsiteAttributes($this->idSite),
                $config
            );
        }

        return $this->getFromTrackerCache($cacheName, $config);
    }

    /**
     * Whether a compliance policy enforces, for any setting consent lifts, something other than
     * what the admin configured themselves. Reads the tracker cache, so it is safe while tracking.
     *
     * @param string[]|null $names only these settings, rather than every one consent lifts
     */
    public function isConfiguredValueOverriddenByPolicy(?array $names = null): bool
    {
        foreach ($names ?? self::CACHE_CONFIGURED_VALUE_FOR as $name) {
            // the mask length is only a saved preference while IP anonymisation is off, and the
            // enforced value is never laxer than the admin's, so then neither anonymises anything
            if ('ipAddressMaskLength' === $name && !$this->__get('ipAnonymizerEnabled')) {
                continue;
            }

            if ($this->__get($name) !== $this->getConfiguredValue($name)) {
                return true;
            }
        }

        return false;
    }

    public function getConfigPropertyNames(): array
    {
        return array_keys($this->properties);
    }

    private function getPropertyConfig(string $name): array
    {
        return $this->properties[$name] ?? [];
    }

    public function removeForSite(): void
    {
        if ($this->idSite) {
            Option::deleteLike($this->prefix('%'));
        }
    }

    private function hasSiteSpecificSettings(string $name = '%'): bool
    {
        return $this->idSite && count(Option::getLike($this->prefix($name))) > 0;
    }

    public function useSiteSpecificSettings(): bool
    {
        if (!$this->idSite) {
            return false;
        }

        return $this->hasSiteSpecificSettings();
    }
}
