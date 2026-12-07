<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

declare(strict_types=1);

namespace Piwik\Plugins\UsersManager\UserPreferences;

use Piwik\Config\GeneralConfig;
use Piwik\Http\BadRequestException;
use Piwik\Period\PeriodValidator;
use Piwik\Piwik;
use Piwik\Plugin\UserPreference;
use Piwik\Plugins\UsersManager\API;

class DefaultReportDate extends UserPreference
{
    private const PERIODS_BY_DATE = [
        'today' => 'day',
        'yesterday' => 'day',
        'previous7' => 'range',
        'previous30' => 'range',
        'last7' => 'range',
        'last30' => 'range',
        'week' => 'week',
        'month' => 'month',
        'year' => 'year',
    ];

    public function getName(): string
    {
        return API::PREFERENCE_DEFAULT_REPORT_DATE;
    }

    /**
     * @return string
     */
    public function getDefaultValue(string $userLogin)
    {
        return GeneralConfig::getStringConfigValue('default_day', '');
    }

    /**
     * Accepts the dates the settings page offers, also those whose period is disabled in the UI, and any lastN or
     * previousN: the settings form pre-fills the stored date, and [General] default_day accepts any of them.
     */
    public function validate($value, string $userLogin): void
    {
        if (
            !is_string($value)
            || (
                !array_key_exists($value, $this->getSelectableDates(true))
                && !preg_match('/^(last|previous)[0-9]+$/D', $value)
            )
        ) {
            throw new BadRequestException('Invalid default date');
        }
    }

    /**
     * Returns the dates users can select as their default date on the settings page.
     *
     * @param bool $includeDisabledPeriods whether to include dates whose period is disabled in
     *                                     [General] enabled_periods_UI
     * @return array<string, string> translated label by date
     */
    public function getSelectableDates(bool $includeDisabledPeriods = false): array
    {
        $dates = [
            'today'      => Piwik::translate('Intl_Today'),
            'yesterday'  => Piwik::translate('Intl_Yesterday'),
            'previous7'  => Piwik::translate('General_PreviousDays', 7),
            'previous30' => Piwik::translate('General_PreviousDays', 30),
            'last7'      => Piwik::translate('General_LastDays', 7),
            'last30'     => Piwik::translate('General_LastDays', 30),
            'week'       => Piwik::translate('General_CurrentWeek'),
            'month'      => Piwik::translate('General_CurrentMonth'),
            'year'       => Piwik::translate('General_CurrentYear'),
        ];

        if (!$includeDisabledPeriods) {
            $allowedPeriods = (new PeriodValidator())->getPeriodsAllowedForUI();
            $dates = array_intersect_key($dates, array_intersect(self::PERIODS_BY_DATE, $allowedPeriods));
        }

        /**
         * Triggered when the list of available dates is requested, for example for the
         * User Settings > Report date to load by default.
         *
         * @param array &$dates Array of (date => translation)
         */
        Piwik::postEvent('UsersManager.getDefaultDates', [&$dates]);

        return $dates;
    }
}
