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
use Piwik\SettingsPiwik;

/**
 * The survey campaigns this installation last received from the Marketplace.
 *
 * Reading never contacts the Marketplace: {@link CampaignRefresher} fills the store from the
 * scheduled tasks. Whatever cannot be trusted to be current reads as no campaigns at all.
 *
 * @internal
 */
class CampaignStore
{
    /**
     * A list not refreshed for this long is not served: it is refreshed every 24 hours, so this
     * means refreshes have stopped, and the campaigns may have changed since.
     */
    public const MAX_AGE_SECONDS = 2 * 86400;

    private const OPTION_NAME = 'Feedback.surveyCampaigns';

    private CampaignParser $parser;

    public function __construct(CampaignParser $parser)
    {
        $this->parser = $parser;
    }

    /**
     * The enabled campaigns, as associative arrays with the Marketplace's field names. Campaigns
     * past their endDate (UTC), and campaigns with a field this version does not know, are left out.
     *
     * Of the known fields, only `enabled` (true), `id` (non-empty string), `endDate` (YYYY-MM-DD),
     * `percentage` (0 to 100) and `surveyUrl` (https:// with a host) are checked. The others, such as
     * `bannerText`, `ctaText`, `priority`, `userTypes`, `instanceTypes`, `plugins` and `metrics`,
     * are as the Marketplace sent them and may be missing or of any type: check them before use,
     * and escape them like any other external text.
     *
     * @return list<array<string, mixed>>
     */
    public function getCampaigns(): array
    {
        if (!$this->isInternetEnabled()) {
            return [];
        }

        $stored = $this->load();

        if (null === $stored || Date::getNowTimestamp() - $stored['refreshedAt'] >= self::MAX_AGE_SECONDS) {
            return [];
        }

        // the Marketplace serves a campaign up to and including its end date
        $today = gmdate('Y-m-d', Date::getNowTimestamp());

        return array_values(array_filter($stored['campaigns'], function (array $campaign) use ($today) {
            return $campaign['endDate'] >= $today;
        }));
    }

    /**
     * How many months a user is left alone after being asked to take a survey.
     */
    public function getInvitationIntervalMonths(): int
    {
        $stored = $this->load();

        return $stored['invitationIntervalMonths'] ?? CampaignParser::DEFAULT_INVITATION_INTERVAL_MONTHS;
    }

    /**
     * When the list was last replaced, by a successful refresh or by an empty list, or null when
     * it never was.
     */
    public function getRefreshedAt(): ?int
    {
        $stored = $this->load();

        return $stored['refreshedAt'] ?? null;
    }

    /**
     * Makes the next read see a list another process stored meanwhile: options are cached for the
     * whole request.
     */
    public function clearCache(): void
    {
        Option::clearCachedOption(self::OPTION_NAME);
    }

    /**
     * @param array{campaigns: list<array<string, mixed>>, invitationIntervalMonths: int} $parsed
     *        what {@link CampaignParser::parse()} returned
     */
    public function save(array $parsed): void
    {
        $this->saveOption((string) json_encode([
            'refreshedAt' => Date::getNowTimestamp(),
            'invitationIntervalMonths' => $parsed['invitationIntervalMonths'],
            'campaigns' => $parsed['campaigns'],
        ]));
    }

    /**
     * Replaces the list with no campaigns, for when it cannot be refreshed.
     */
    public function saveEmpty(): void
    {
        $this->save([
            'campaigns' => [],
            'invitationIntervalMonths' => CampaignParser::DEFAULT_INVITATION_INTERVAL_MONTHS,
        ]);
    }

    /**
     * @return array{refreshedAt: int, invitationIntervalMonths: int, campaigns: list<array<string, mixed>>}|null
     */
    private function load(): ?array
    {
        $value = $this->loadOption();
        $stored = null === $value ? null : json_decode($value, true);

        if (
            !is_array($stored)
            || !is_int($stored['refreshedAt'] ?? null)
            || !is_int($stored['invitationIntervalMonths'] ?? null)
            || !is_array($stored['campaigns'] ?? null)
        ) {
            return null;
        }

        // checked again so that a value not written by save(), or written by an older version, can
        // never hand an invalid campaign to a page load
        $stored['campaigns'] = array_values(array_filter($stored['campaigns'], [$this->parser, 'isValidCampaign']));

        return $stored;
    }

    /**
     * Separated, like the two below, so a unit test can keep the list without a database.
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

    public function isInternetEnabled(): bool
    {
        return SettingsPiwik::isInternetEnabled();
    }
}
