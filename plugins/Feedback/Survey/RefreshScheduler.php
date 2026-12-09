<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\Feedback\Survey;

use Piwik\Date;
use Piwik\Option;

/**
 * Decides, from the hourly scheduled task, when the survey campaigns are refreshed.
 *
 * Each installation picks a random hour of the day (UTC) once and refreshes in the scheduled run
 * of that hour, so the installations' requests are spread over the whole day instead of all
 * reaching the Marketplace in the same hour. Nothing is started in the background, so there is
 * no waiting process that a scheduler unit could kill on exit.
 *
 * @internal
 */
class RefreshScheduler
{
    /**
     * An hour short of a day, so that the run in the chosen hour finds yesterday's list due even
     * when it ran a little earlier in the hour than yesterday's.
     */
    public const REFRESH_AFTER_SECONDS = 23 * 3600;

    /**
     * When the chosen hour's run did not happen, because nothing drove the scheduler in that
     * hour, the next run after this catches up, so the list does not go stale.
     */
    public const CATCH_UP_AFTER_SECONDS = 25 * 3600;

    private const HOUR_OPTION = 'Feedback.surveyCampaigns.refreshHour';

    private CampaignStore $store;

    private CampaignRefresher $refresher;

    public function __construct(CampaignStore $store, CampaignRefresher $refresher)
    {
        $this->store = $store;
        $this->refresher = $refresher;
    }

    /**
     * Called every hour. Refreshes in this installation's hour once the list is due, or in any
     * hour once the chosen hour was missed.
     */
    public function check(): void
    {
        $now = Date::getNowTimestamp();
        $refreshedAt = $this->store->getRefreshedAt();
        $age = null === $refreshedAt ? null : $now - $refreshedAt;

        if (null !== $age && $age < self::REFRESH_AFTER_SECONDS) {
            return;
        }

        $isOwnHour = (int) gmdate('G', $now) === $this->getRefreshHour();
        $isOverdue = null !== $age && $age >= self::CATCH_UP_AFTER_SECONDS;

        if (!$isOwnHour && !$isOverdue) {
            return;
        }

        // without internet features this stores the empty list and sends nothing
        $this->refresher->refresh();
    }

    /**
     * The hour of the day (UTC, 0 to 23) this installation refreshes in, chosen once at random.
     */
    public function getRefreshHour(): int
    {
        $hour = $this->fetchRefreshHour();

        if (null === $hour || $hour < 0 || $hour > 23) {
            $hour = $this->getRandomHour();
            $this->saveRefreshHour($hour);
        }

        return $hour;
    }

    /**
     * Separated, like the two below, so a test can pin it.
     */
    protected function getRandomHour(): int
    {
        return random_int(0, 23);
    }

    protected function fetchRefreshHour(): ?int
    {
        $value = Option::get(self::HOUR_OPTION);

        return false === $value ? null : (int) $value;
    }

    protected function saveRefreshHour(int $hour): void
    {
        Option::set(self::HOUR_OPTION, (string) $hour);
    }
}
