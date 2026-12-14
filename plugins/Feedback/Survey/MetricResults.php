<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\Feedback\Survey;

use Piwik\Option;

/**
 * Whether each campaign's metric rules matched when {@link MetricEvaluator} last evaluated them.
 *
 * Only a yes or no per campaign ID is kept, never the metric values. The results belong to the
 * campaign list they were evaluated for: once the list is replaced, they are not served until the
 * list's own evaluation has run.
 *
 * @internal
 */
class MetricResults
{
    private const OPTION_NAME = 'Feedback.surveyCampaignMetricResults';

    private CampaignStore $store;

    public function __construct(CampaignStore $store)
    {
        $this->store = $store;
    }

    /**
     * Whether the campaign's metric rules matched, or null when they were not evaluated for the
     * stored campaign list.
     */
    public function getResult(string $campaignId): ?bool
    {
        return $this->getResults()[$campaignId] ?? null;
    }

    /**
     * The results for the stored campaign list, keyed by campaign ID; empty when they were not
     * evaluated for it.
     *
     * @return array<string, bool>
     */
    public function getResults(): array
    {
        $refreshedAt = $this->store->getRefreshedAt();
        if (null === $refreshedAt) {
            return [];
        }

        $value = $this->loadOption();
        $stored = null === $value ? null : json_decode($value, true);
        if (
            !is_array($stored)
            || ($stored['refreshedAt'] ?? null) !== $refreshedAt
            || !is_array($stored['results'] ?? null)
        ) {
            return [];
        }

        return array_filter($stored['results'], 'is_bool');
    }

    /**
     * @param array<string, bool> $results by campaign ID
     * @param int $refreshedAt {@link CampaignStore::getRefreshedAt()} of the list they were evaluated for
     */
    public function save(array $results, int $refreshedAt): void
    {
        $this->saveOption((string) json_encode([
            'refreshedAt' => $refreshedAt,
            'results' => $results,
        ]));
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
