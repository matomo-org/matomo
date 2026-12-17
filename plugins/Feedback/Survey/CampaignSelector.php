<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\Feedback\Survey;

use Piwik\Access;
use Piwik\Date;
use Piwik\Piwik;
use Piwik\Plugin\Manager as PluginManager;

/**
 * Chooses the stored survey campaigns the current user may be invited to on this page load.
 *
 * Every targeting field a campaign sets must match. A field that is missing, null or empty sets no
 * condition; one of an unexpected type, with an entry of an unexpected type or with a key this
 * version does not know, never matches.
 * Selection reads only what this installation already has: the stored campaign list, the current
 * user's access, the activated plugins and the stored metric results. It never contacts the
 * Marketplace or reads archives.
 *
 * @internal
 */
class CampaignSelector
{
    public const USER_TYPE_VIEW = 'view';
    public const USER_TYPE_WRITE = 'write';
    public const USER_TYPE_ADMIN = 'admin';
    public const USER_TYPE_SUPERUSER = 'superuser';

    public const INSTANCE_TYPE_CLOUD = 'cloud';
    public const INSTANCE_TYPE_ONPREMISE = 'onpremise';

    private CampaignStore $store;
    private MetricResults $metricResults;
    private Cohort $cohort;

    /**
     * @var array<int|string, bool>|null loaded once per selection, by the first campaign with metric rules
     */
    private ?array $selectionMetricResults = null;

    public function __construct(CampaignStore $store, MetricResults $metricResults, Cohort $cohort)
    {
        $this->store = $store;
        $this->metricResults = $metricResults;
        $this->cohort = $cohort;
    }

    /**
     * The campaigns the current user is eligible for, earliest `endDate` first, then by `id`.
     *
     * @param int|null $idSite the website the user is looking at, null when none is selected
     * @return list<array<string, mixed>> campaigns as {@link CampaignStore::getCampaigns()} returns them
     */
    public function getEligibleCampaigns(?int $idSite): array
    {
        if ($this->isUserAnonymous() || $this->isPluginActivated('WhiteLabel')) {
            return [];
        }

        // the store leaves them out too, checked again so that selection never depends on how it does
        $today = gmdate('Y-m-d', Date::getNowTimestamp());

        $this->selectionMetricResults = null;
        $eligible = [];
        foreach ($this->store->getCampaigns() as $campaign) {
            if ($campaign['endDate'] >= $today && $this->isEligible($campaign, $idSite)) {
                $eligible[] = $campaign;
            }
        }

        usort($eligible, function (array $a, array $b) {
            return strcmp($a['endDate'], $b['endDate']) ?: strcmp($a['id'], $b['id']);
        });

        return $eligible;
    }

    /**
     * @param array<string, mixed> $campaign
     */
    private function isEligible(array $campaign, ?int $idSite): bool
    {
        // cheapest first: the cohort hashes, and the role may load the user's access
        return $this->matchesInstanceType($campaign)
            && $this->matchesPlugins($campaign['plugins'] ?? null)
            && $this->matchesMetrics($campaign)
            && $this->cohort->includes($campaign)
            && $this->matchesUserTypes($campaign['userTypes'] ?? null, $idSite);
    }

    /**
     * @param mixed $userTypes
     */
    private function matchesUserTypes($userTypes, ?int $idSite): bool
    {
        if (null === $userTypes || [] === $userTypes) {
            return true;
        }

        $userTypes = $this->toListOfStrings($userTypes);
        if (null === $userTypes) {
            return false;
        }

        $userTypes = array_map('strtolower', $userTypes);

        // checked first, as a superuser has the admin role on every website
        if ($this->hasSuperUserAccess()) {
            return in_array(self::USER_TYPE_SUPERUSER, $userTypes, true);
        }

        if (null === $idSite) {
            return false;
        }

        $role = $this->getRoleForSite($idSite);

        return in_array($role, [self::USER_TYPE_VIEW, self::USER_TYPE_WRITE, self::USER_TYPE_ADMIN], true)
            && in_array($role, $userTypes, true);
    }

    /**
     * Whether the campaign targets this kind of installation, which no user or page changes.
     *
     * @param array<string, mixed> $campaign
     */
    public function matchesInstanceType(array $campaign): bool
    {
        return $this->matchesInstanceTypes($campaign['instanceTypes'] ?? null);
    }

    /**
     * @param mixed $instanceTypes
     */
    private function matchesInstanceTypes($instanceTypes): bool
    {
        if (null === $instanceTypes || [] === $instanceTypes) {
            return true;
        }

        $instanceTypes = $this->toListOfStrings($instanceTypes);
        if (null === $instanceTypes) {
            return false;
        }

        $instanceType = $this->isPluginActivated('Cloud') ? self::INSTANCE_TYPE_CLOUD : self::INSTANCE_TYPE_ONPREMISE;

        return in_array($instanceType, array_map('strtolower', $instanceTypes), true);
    }

    /**
     * @param mixed $plugins `{"active": [...], "inactive": [...], "noPremiumPlugins": bool}`
     */
    private function matchesPlugins($plugins): bool
    {
        if (null === $plugins || [] === $plugins) {
            return true;
        }

        if (
            !is_array($plugins)
            || array_is_list($plugins)
            || array_diff(array_keys($plugins), ['active', 'inactive', 'noPremiumPlugins']) !== []
        ) {
            return false;
        }

        $active = $this->toListOfStrings($plugins['active'] ?? []);
        $inactive = $this->toListOfStrings($plugins['inactive'] ?? []);
        $noPremiumPlugins = $plugins['noPremiumPlugins'] ?? false;
        if (null === $active || null === $inactive || !is_bool($noPremiumPlugins)) {
            return false;
        }

        foreach ($active as $pluginName) {
            if (!$this->isPluginActivated($pluginName)) {
                return false;
            }
        }

        foreach ($inactive as $pluginName) {
            if ($this->isPluginActivated($pluginName)) {
                return false;
            }
        }

        return !$noPremiumPlugins || !$this->hasActivatedPremiumPlugin();
    }

    /**
     * @param array<string, mixed> $campaign
     */
    private function matchesMetrics(array $campaign): bool
    {
        $rules = $campaign['metrics'] ?? null;
        if (null === $rules || [] === $rules) {
            return true;
        }

        // the results are totals over every website, so only a superuser may be selected by them
        if (!$this->hasSuperUserAccess()) {
            return false;
        }

        // evaluated after the list was stored, see MetricEvaluator: never read here
        $this->selectionMetricResults ??= $this->metricResults->getResults();

        return true === ($this->selectionMetricResults[$campaign['id']] ?? null);
    }

    /**
     * @param mixed $value
     * @return string[]|null null when the value is not a list of strings
     */
    private function toListOfStrings($value): ?array
    {
        if (!is_array($value) || !array_is_list($value)) {
            return null;
        }

        foreach ($value as $entry) {
            if (!is_string($entry)) {
                return null;
            }
        }

        return $value;
    }

    /**
     * The methods below are separated so that a unit test can describe the user and installation.
     */
    protected function isUserAnonymous(): bool
    {
        return Piwik::isUserIsAnonymous();
    }

    protected function hasSuperUserAccess(): bool
    {
        return Piwik::hasUserSuperUserAccess();
    }

    /**
     * @return string view, write, admin or noaccess
     */
    protected function getRoleForSite(int $idSite): string
    {
        return (string) Access::getInstance()->getRoleForSite($idSite);
    }

    protected function isPluginActivated(string $pluginName): bool
    {
        return PluginManager::getInstance()->isPluginActivated($pluginName);
    }

    /**
     * From the activated plugins' own metadata, never from the Marketplace.
     */
    protected function hasActivatedPremiumPlugin(): bool
    {
        return PluginManager::getInstance()->hasPremiumFeatures();
    }
}
