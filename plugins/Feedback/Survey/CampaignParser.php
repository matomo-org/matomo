<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\Feedback\Survey;

/**
 * Turns the Marketplace's survey campaigns response into the list this installation keeps.
 *
 * A response that is not the expected JSON object is rejected as a whole. Within a valid response
 * every campaign is checked on its own: one that is disabled or has an invalid id, endDate,
 * percentage or surveyUrl is dropped and the others are kept. A field the contract does not name is
 * left out of the kept campaign, so a field the Marketplace adds later does not hide the campaign
 * here. Unknown keys inside a targeting field still never match, see CampaignSelector, so a new
 * targeting condition must be added inside an existing targeting field such as `plugins`: as a
 * top-level field, older versions would ignore it and show the campaign to installations it excludes.
 *
 * @internal
 */
class CampaignParser
{
    public const DEFAULT_INVITATION_INTERVAL_MONTHS = 12;

    private const CAMPAIGN_FIELDS = [
        'id',
        'priority',
        'enabled',
        'endDate',
        'bannerText',
        'ctaText',
        'surveyUrl',
        'userTypes',
        'instanceTypes',
        'plugins',
        'metrics',
        'percentage',
    ];

    /**
     * @return array{campaigns: list<array<string, mixed>>, invitationIntervalMonths: int}
     * @throws \InvalidArgumentException if the response is not a JSON object with a list of campaigns
     */
    public function parse(string $json): array
    {
        $data = json_decode($json, true);

        if (!is_array($data) || array_is_list($data)) {
            throw new \InvalidArgumentException('The survey campaigns response is not a JSON object');
        }

        if (!isset($data['campaigns']) || !is_array($data['campaigns']) || !array_is_list($data['campaigns'])) {
            throw new \InvalidArgumentException('The survey campaigns response has no list of campaigns');
        }

        $campaigns = [];

        foreach ($data['campaigns'] as $campaign) {
            // the first campaign with an ID wins: cohorts and metric results are kept by ID
            if ($this->isValidCampaign($campaign) && !isset($campaigns[$campaign['id']])) {
                $campaigns[$campaign['id']] = array_intersect_key($campaign, array_flip(self::CAMPAIGN_FIELDS));
            }
        }

        return [
            'campaigns' => array_values($campaigns),
            'invitationIntervalMonths' => $this->parseInvitationIntervalMonths($data['invitationIntervalMonths'] ?? null),
        ];
    }

    /**
     * @param mixed $campaign
     */
    public function isValidCampaign($campaign): bool
    {
        return is_array($campaign)
            && !array_is_list($campaign)
            && ($campaign['enabled'] ?? null) === true
            && self::isValidId($campaign['id'] ?? null)
            && self::isValidDate($campaign['endDate'] ?? null)
            && self::isValidPercentage($campaign['percentage'] ?? null)
            && self::isHttpsUrl($campaign['surveyUrl'] ?? null);
    }

    /**
     * @param mixed $value
     */
    private function parseInvitationIntervalMonths($value): int
    {
        return is_int($value) && $value > 0 ? $value : self::DEFAULT_INVITATION_INTERVAL_MONTHS;
    }

    /**
     * @param mixed $value
     */
    private static function isValidId($value): bool
    {
        return is_string($value) && trim($value) !== '';
    }

    /**
     * @param mixed $value
     */
    private static function isValidDate($value): bool
    {
        if (!is_string($value) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $matches)) {
            return false;
        }

        return checkdate((int) $matches[2], (int) $matches[3], (int) $matches[1]);
    }

    /**
     * @param mixed $value
     */
    private static function isValidPercentage($value): bool
    {
        return (is_int($value) || is_float($value)) && $value >= 0 && $value <= 100;
    }

    /**
     * @param mixed $value
     */
    private static function isHttpsUrl($value): bool
    {
        return is_string($value)
            && strpos($value, 'https://') === 0
            && filter_var($value, FILTER_VALIDATE_URL) !== false
            && !empty(parse_url($value, PHP_URL_HOST));
    }
}
