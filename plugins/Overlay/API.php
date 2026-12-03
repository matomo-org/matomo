<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\Overlay;

use Exception;
use Piwik\Common;
use Piwik\Config\GeneralConfig;
use Piwik\DataTable;
use Piwik\Piwik;
use Piwik\Plugins\PrivacyManager\Settings\ConsentAwareAnalytics;
use Piwik\Plugins\Transitions\API as APITransitions;
use Piwik\Tracker\PageUrl;
use Piwik\UrlHelper;

/**
 * The Overlay API exposes translation data and overlay-specific page transition reports.
 *
 * @method static \Piwik\Plugins\Overlay\API getInstance()
 */
class API extends \Piwik\Plugin\API
{
    /**
     * Returns the translation strings used by the Overlay client.
     *
     * @return array<string, string> Overlay translation strings keyed by client-side identifier.
     */
    public function getTranslations()
    {
        $translations = array(
            'oneClick'         => 'Overlay_OneClick',
            'clicks'           => 'Overlay_Clicks',
            'clicksFromXLinks' => 'Overlay_ClicksFromXLinks',
            'link'             => 'Overlay_Link',
        );

        return array_map(array('\\Piwik\\Piwik','translate'), $translations);
    }

    /**
     * Returns the following pages reached after visits to a specific page URL.
     * This is done on the logs, not the archives.
     *
     * Note: if you use this method via the regular API, the number of results will be limited.
     * Make sure, you set filter_limit=-1 in the request.
     *
     * @param string $url Page URL to analyze.
     * @param int $idSite The numeric ID of the website to query.
     * @param 'day'|'week'|'month'|'year'|'range' $period The period to process, processes data for the period
     *                                                   containing the specified date.
     * @param string $date The date or date range to process.
     *                     'YYYY-MM-DD', magic keywords (today, yesterday, lastWeek, lastMonth, lastYear),
     *                     or date range (ie, 'YYYY-MM-DD,YYYY-MM-DD', lastX, previousX).
     * @param string|false|null $segment Custom segment to filter the report.
     *                                   Example: "referrerName==example.com"
     *                                   Supports AND (;) and OR (,) operators.
     * @return DataTable Rows for following pages, outlinks, and downloads reached from the requested URL.
     */
    public function getFollowingPages($url, int $idSite, $period, $date, $segment = false)
    {
        // Check access before touching any site-specific data or caches below.
        Piwik::checkUserHasViewAccess($idSite);

        // A page can be recorded under more than one URL, see
        // PageUrl::excludeQueryParametersFromUrlForEitherConsent(). The pages followed from each are
        // added up, so that the page is reported whole.
        $urls = PageUrl::excludeQueryParametersFromUrlForEitherConsent($url, $idSite);
        // we don't unsanitize $url here. it will be done in the Transitions plugin.

        $limitBeforeGrouping = GeneralConfig::getIntegerConfigValue('overlay_following_pages_limit', 0);
        $reports = array('followingPages', 'outlinks', 'downloads');
        $rowsByReport = [];
        foreach ($reports as $reportName) {
            $rowsByReport[$reportName] = new DataTable();
        }

        // Where consent is measured, a page followed from this one can be recorded under two URLs
        // too, whatever this page's own URL. The Overlay client finds its links by the URL a
        // visitor without consent is recorded under, so each page followed is counted under that.
        $parametersExcludedWithoutConsent = ConsentAwareAnalytics::isMeasuredForSite($idSite)
            ? PageUrl::getQueryParametersToExclude($idSite)
            : null;

        foreach ($urls as $pageUrl) {
            try {
                $transitionsReport = APITransitions::getInstance()->getTransitionsForAction(
                    $pageUrl,
                    $type = 'url',
                    $idSite,
                    $period,
                    $date,
                    $segment,
                    $limitBeforeGrouping,
                    $part = 'followingActions'
                );
            } catch (Exception $e) {
                continue;
            }

            foreach ($reports as $reportName) {
                if (!isset($transitionsReport[$reportName])) {
                    continue;
                }

                foreach ($transitionsReport[$reportName]->getRows() as $row) {
                    if (null === $parametersExcludedWithoutConsent) {
                        $rowsByReport[$reportName]->addRow($row);
                        continue;
                    }

                    if ($reportName === 'followingPages') {
                        $row->setColumn('label', $this->removeParameters((string) $row->getColumn('label'), $parametersExcludedWithoutConsent));
                    }

                    $existingRow = $rowsByReport[$reportName]->getRowFromLabel($row->getColumn('label'));
                    if ($existingRow) {
                        $existingRow->sumRow($row, $enableCopyMetadata = false);
                    } else {
                        $rowsByReport[$reportName]->addRow($row);
                    }
                }
            }
        }

        $resultDataTable = new DataTable();
        foreach ($rowsByReport as $table) {
            foreach ($table->getRows() as $row) {
                // don't touch the row at all for performance reasons
                $resultDataTable->addRow($row);
            }
        }

        return $resultDataTable;
    }

    /**
     * A following page's label, as Transitions reports it (a URL without its scheme, as stored),
     * without the given query parameters: removed from the query, or from the fragment where there
     * is no query, as PageUrl::excludeQueryParametersFromUrl() removes them.
     *
     * @param string[] $parametersToExclude
     */
    private function removeParameters(string $label, array $parametersToExclude): string
    {
        $url = Common::unsanitizeInputValue($label);

        $fragment = '';
        $fragmentStart = strpos($url, '#');
        if (false !== $fragmentStart) {
            $fragment = substr($url, $fragmentStart);
            $url = substr($url, 0, $fragmentStart);
        }

        $queryStart = strpos($url, '?');
        if (false === $queryStart) {
            // as the tracker does, the parameters are removed from the fragment instead
            $fragmentQuery = (string) substr($fragment, 1);
            if ('' === $fragmentQuery) {
                return $label;
            }

            $remainingFragmentQuery = UrlHelper::getQueryStringWithExcludedParameters(
                UrlHelper::getArrayFromQueryString($fragmentQuery),
                $parametersToExclude
            );

            if ($remainingFragmentQuery === $fragmentQuery) {
                return $label;
            }

            return $url . ('' === $remainingFragmentQuery ? '' : '#' . $remainingFragmentQuery);
        }

        $query = substr($url, $queryStart + 1);
        $remainingQuery = UrlHelper::getQueryStringWithExcludedParameters(
            UrlHelper::getArrayFromQueryString($query),
            $parametersToExclude
        );

        if ($remainingQuery === $query) {
            return $label;
        }

        // as PageUrl::excludeQueryParametersFromUrl() rebuilds a URL: the query values come back
        // encoded the way they are stored, the rest of the URL decoded
        return substr($url, 0, $queryStart) . ('' === $remainingQuery ? '' : '?' . $remainingQuery) . $fragment;
    }
}
