<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\Feedback\Survey;

use Piwik\Container\StaticContainer;
use Piwik\Plugins\Marketplace\Environment;

/**
 * Decides whether this installation is in a campaign's sample of `percentage` percent.
 *
 * The bucket comes from the installation's Marketplace unique ID and the campaign ID only, so it is
 * the same for every user and page load of an installation, and raising a campaign's percentage
 * only adds installations to it. This feature never sends the ID or the bucket anywhere.
 *
 * @internal
 */
class Cohort
{
    public const BUCKETS = 10000;

    /**
     * @param array<string, mixed> $campaign a campaign from {@link CampaignStore::getCampaigns()}
     */
    public function includes(array $campaign): bool
    {
        return self::isInCohort($this->getInstallationUniqueId(), (string) $campaign['id'], $campaign['percentage']);
    }

    /**
     * @param int|float $percentage 0 to 100
     */
    public static function isInCohort(string $uniqueId, string $campaignId, $percentage): bool
    {
        // rounded, as eg 1.1 * 100 is 110.00000000000001 in floating point
        return self::getBucket($uniqueId, $campaignId) < (int) round($percentage * 100);
    }

    /**
     * @return int 0 to BUCKETS - 1
     */
    public static function getBucket(string $uniqueId, string $campaignId): int
    {
        $prefix = substr(hash('sha256', $uniqueId . ':' . $campaignId), 0, 8);

        // fmod, as hexdec() returns a float above PHP_INT_MAX on 32-bit PHP
        return (int) fmod((float) hexdec($prefix), self::BUCKETS);
    }

    /**
     * The ID the Marketplace already keeps for this installation. Created by the same call the
     * Marketplace makes if it does not exist yet, so both always agree on it.
     */
    protected function getInstallationUniqueId(): string
    {
        return (string) StaticContainer::get(Environment::class)->getUniqueId();
    }
}
