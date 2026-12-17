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
 * Whether each campaign's metric rules matched when {@link MetricEvaluator} last evaluated them.
 *
 * Only a yes or no per campaign ID is kept, never the metric values. The results belong to the
 * campaign list they were evaluated for: once the list is replaced, they are not served until the
 * list's own evaluation has run.
 *
 * An evaluation that started is recorded until it finishes, so one that never finished, eg in a
 * process that was killed, can be run again from the hourly scheduled task.
 *
 * @internal
 */
class MetricResults
{
    /**
     * An unfinished evaluation is run again once it started this long ago. Under an hour, so the
     * hourly task, which runs at the top of each hour, retries one started partway into the last.
     */
    public const RETRY_AFTER_SECONDS = 3000;

    /**
     * Evaluations started for one list at most, so one that cannot finish is not repeated every hour.
     */
    public const MAX_ATTEMPTS = 3;

    private const OPTION_NAME = 'Feedback.surveyCampaignMetricResults';

    private CampaignStore $store;

    public function __construct(CampaignStore $store)
    {
        $this->store = $store;
    }

    /**
     * The results for the stored campaign list, keyed by campaign ID (an integer key for a numeric
     * ID, as PHP arrays store it); empty when they were not evaluated for it.
     *
     * @return array<int|string, bool>
     */
    public function getResults(): array
    {
        $refreshedAt = $this->store->getRefreshedAt();
        if (null === $refreshedAt) {
            return [];
        }

        $stored = $this->load();
        if (
            null === $stored
            || ($stored['refreshedAt'] ?? null) !== $refreshedAt
            || !is_array($stored['results'] ?? null)
        ) {
            return [];
        }

        return array_filter($stored['results'], 'is_bool');
    }

    /**
     * Whether the stored list still needs an evaluation: it has none, or one that did not finish,
     * started at least RETRY_AFTER_SECONDS ago and fewer than MAX_ATTEMPTS times.
     */
    public function needsEvaluation(): bool
    {
        $refreshedAt = $this->store->getRefreshedAt();
        if (null === $refreshedAt) {
            return false;
        }

        $stored = $this->load();
        if (null === $stored || ($stored['refreshedAt'] ?? null) !== $refreshedAt) {
            return true;
        }

        if (is_array($stored['results'] ?? null)) {
            return $stored['results'] !== array_filter($stored['results'], 'is_bool');
        }

        $startedAt = $stored['startedAt'] ?? null;
        $attempts = $stored['attempts'] ?? null;

        // a state this class did not write is evaluated again rather than left until the next refresh;
        // start() then counts attempts from 1
        if (!is_int($startedAt) || !is_int($attempts)) {
            return true;
        }

        return $attempts < self::MAX_ATTEMPTS
            && Date::getNowTimestamp() - $startedAt >= self::RETRY_AFTER_SECONDS;
    }

    /**
     * Records that an evaluation of the list started. Until {@link save()}, the list has no results.
     *
     * @param int $refreshedAt {@link CampaignStore::getRefreshedAt()} of the list being evaluated
     */
    public function start(int $refreshedAt): void
    {
        $stored = $this->load();
        $attempts = 1;
        if (
            null !== $stored
            && ($stored['refreshedAt'] ?? null) === $refreshedAt
            && !is_array($stored['results'] ?? null)
            && is_int($stored['attempts'] ?? null)
        ) {
            $attempts = $stored['attempts'] + 1;
        }

        $this->saveOption((string) json_encode([
            'refreshedAt' => $refreshedAt,
            'results' => null,
            'startedAt' => Date::getNowTimestamp(),
            'attempts' => $attempts,
        ]));
    }

    /**
     * @param array<int|string, bool> $results by campaign ID
     * @param int $refreshedAt {@link CampaignStore::getRefreshedAt()} of the list they were evaluated for
     */
    public function save(array $results, int $refreshedAt): void
    {
        $this->saveOption((string) json_encode([
            'refreshedAt' => $refreshedAt,
            'results' => $results,
        ]));
    }

    public function clearCache(): void
    {
        Option::clearCachedOption(self::OPTION_NAME);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function load(): ?array
    {
        $value = $this->loadOption();
        $stored = null === $value ? null : json_decode($value, true);

        return is_array($stored) ? $stored : null;
    }

    /**
     * Separated, like the one below, so a unit test can keep the results without a database.
     */
    protected function loadOption(): ?string
    {
        $value = Option::get(self::OPTION_NAME);

        return false === $value ? null : (string) $value;
    }

    protected function saveOption(string $value): void
    {
        Option::set(self::OPTION_NAME, $value);
    }
}
