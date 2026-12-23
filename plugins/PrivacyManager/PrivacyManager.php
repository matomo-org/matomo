<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\PrivacyManager;

use HTML_QuickForm2_DataSource_Array;
use Piwik\Columns\DimensionSegmentFactory;
use Piwik\Common;
use Piwik\Config as PiwikConfig;
use Piwik\Container\StaticContainer;
use Piwik\DataTable;
use Piwik\DataTable\DataTableInterface;
use Piwik\Date;
use Piwik\Db;
use Piwik\Metrics;
use Piwik\Option;
use Piwik\Period;
use Piwik\Period\Range;
use Piwik\Piwik;
use Piwik\Plugins\PrivacyManager\Settings\ConsentAwareAnalytics;
use Piwik\Plugin;
use Piwik\Plugins\CoreHome\Columns\UserId;
use Piwik\Plugins\CoreHome\Columns\VisitId;
use Piwik\Plugins\CoreHome\Columns\VisitIp;
use Piwik\Plugins\CoreHome\Columns\VisitorId;
use Piwik\Plugins\Goals\Archiver;
use Piwik\Plugins\Live\Live;
use Piwik\Plugins\Installation\FormDefaultSettings;
use Piwik\Plugins\PrivacyManager\Model\LogDataAnonymizations;
use Piwik\Plugins\PrivacyManager\Settings\IPAnonymisation;
use Piwik\Plugins\SegmentEditor\Settings\LimitSegments;
use Piwik\Request;
use Piwik\Segment\SegmentsList;
use Piwik\Site;
use Piwik\Tracker\Cache;
use Piwik\Tracker\GoalManager;
use Piwik\View;
use Piwik\Plugins\PrivacyManager\Settings\ReportRetention as ReportRetentionSetting;
use Piwik\Policy\PolicyManager;
use Piwik\Settings\PolicyEnforcementState;

/**
 * Specifically include this for Tracker API (which does not use autoloader)
 */
require_once PIWIK_INCLUDE_PATH . '/plugins/PrivacyManager/DoNotTrackHeaderChecker.php';
require_once PIWIK_INCLUDE_PATH . '/plugins/PrivacyManager/IPAnonymizer.php';

class PrivacyManager extends Plugin
{
    /**
     * The parameter with which the GDPR tools ask API.getSegmentsMetadata for the segments they can search by.
     */
    public const DATA_SUBJECT_SEARCH_SEGMENTS_PARAMETER = 'forDataSubjectSearch';

    public const OPTION_LAST_DELETE_PIWIK_LOGS = "lastDelete_piwik_logs";
    public const OPTION_LAST_DELETE_UNUSED_LOG_ACTIONS = "lastDelete_piwik_unused_log_actions";
    public const OPTION_LAST_DELETE_PIWIK_REPORTS = 'lastDelete_piwik_reports';
    public const OPTION_LAST_DELETE_PIWIK_LOGS_INITIAL = "lastDelete_piwik_logs_initial";
    public const OPTION_USERID_SALT = 'useridsalt';


    // options for data purging feature array[configName => configSection]
    public static $purgeDataOptions = [
        'delete_logs_enable'                   => 'Deletelogs',
        'delete_logs_schedule_lowest_interval' => 'Deletelogs',
        'delete_logs_older_than'               => 'Deletelogs',
        'delete_logs_max_rows_per_query'       => 'Deletelogs',
        'delete_logs_unused_actions_schedule_lowest_interval' => 'Deletelogs',
        'delete_logs_unused_actions_max_rows_per_query'       => 'Deletelogs',
        'enable_auto_database_size_estimate'   => 'Deletelogs',
        'enable_database_size_estimate'        => 'Deletelogs',
        'delete_reports_enable'                => 'Deletereports',
        'delete_reports_older_than'            => 'Deletereports',
        'delete_reports_keep_basic_metrics'    => 'Deletereports',
        'delete_reports_keep_day_reports'      => 'Deletereports',
        'delete_reports_keep_week_reports'     => 'Deletereports',
        'delete_reports_keep_month_reports'    => 'Deletereports',
        'delete_reports_keep_year_reports'     => 'Deletereports',
        'delete_reports_keep_range_reports'    => 'Deletereports',
        'delete_reports_keep_segment_reports'  => 'Deletereports',
    ];

    private $dntChecker = null;
    private $ipAnonymizer = null;

    public function __construct()
    {
        parent::__construct();

        $this->dntChecker = new DoNotTrackHeaderChecker();
        $this->ipAnonymizer = new IPAnonymizer();
    }

    public function install()
    {
        StaticContainer::get('Piwik\Plugins\PrivacyManager\Model\LogDataAnonymizations')->install();
    }

    public function uninstall()
    {
        StaticContainer::get('Piwik\Plugins\PrivacyManager\Model\LogDataAnonymizations')->install();
    }

    /**
     * Returns true if it is likely that the data for this report has been purged and if the
     * user should be told about that.
     *
     * In order for this function to return true, the following must also be true:
     * - The data table for this report must either be empty or not have been fetched.
     * - The period of this report is not a multiple period.
     * - The date of this report must be older than the delete_reports_older_than config option.
     * @param  DataTableInterface|null $dataTable
     * @return bool
     */
    public static function hasReportBeenPurged($dataTable)
    {
        $strPeriod = Common::getRequestVar('period', false);
        $strDate   = Common::getRequestVar('date', false);

        if (
            false !== $strPeriod
            && false !== $strDate
            && (is_null($dataTable)
                || (!empty($dataTable) && $dataTable->getRowsCount() == 0))
        ) {
            $reportDate = self::getReportDate($strPeriod, $strDate);

            if (empty($reportDate)) {
                return false;
            }

            $reportYear = $reportDate->toString('Y');
            $reportMonth = $reportDate->toString('m');

            if (static::shouldReportBePurged($reportYear, $reportMonth)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param DataTable|null $dataTable
     * @param int|null $logsOlderThan If set, it is assumed that log deletion is enabled with the given amount of days
     * @return bool
     */
    public static function haveLogsBeenPurged($dataTable, $logsOlderThan = null)
    {
        if (!empty($dataTable) && $dataTable->getRowsCount() != 0) {
            return false;
        }

        if ($logsOlderThan === null) {
            $settings = PrivacyManager::getPurgeDataSettings();

            if ($settings['delete_logs_enable'] == 0) {
                return false;
            }

            $logsOlderThan = $settings['delete_logs_older_than'];
        }

        $logsOlderThan = (int) $logsOlderThan;

        $strPeriod = Common::getRequestVar('period', false);
        $strDate   = Common::getRequestVar('date', false);

        if (false === $strPeriod || false === $strDate) {
            return false;
        }

        $logsOlderThan = Date::now()->subDay(1 + $logsOlderThan);
        $reportDate = self::getReportDate($strPeriod, $strDate);

        if (empty($reportDate)) {
            return false;
        }

        return $reportDate->isEarlier($logsOlderThan);
    }

    /**
     * @see \Piwik\Plugin::registerEvents
     */
    public function registerEvents()
    {
        return [
            'AssetManager.getStylesheetFiles'         => 'getStylesheetFiles',
            'Tracker.setTrackerCacheGeneral'          => 'setTrackerCacheGeneral',
            'Tracker.Cache.getSiteAttributes'         => 'setTrackerCacheSiteAttributes',
            'Tracker.isExcludedVisit'                 => [$this->dntChecker, 'checkHeaderInTracker'],
            'Tracker.setVisitorIp'                    => [$this->ipAnonymizer, 'setVisitorIpAddress'],
            'Installation.defaultSettingsForm.init'   => 'installationFormInit',
            'Installation.defaultSettingsForm.submit' => 'installationFormSubmit',
            'Translate.getClientSideTranslationKeys'  => 'getClientSideTranslationKeys',
            // after the other segment filters, which may remove what the GDPR tools need to search by
            'Segment.filterSegments'                  => ['function' => 'addDataSubjectSearchSegments', 'after' => true],
            'Template.pageFooter'                     => 'renderPrivacyPolicyLinks',
            'Db.getTablesInstalled'                   => 'getTablesInstalled',
            'Visualization.beforeRender'              => 'onConfigureVisualisation',
            'CustomJsTracker.shouldAddTrackerFile'    => 'shouldAddTrackerFile',
            'Request.shouldDisablePostProcessing'     => 'shouldDisablePostProcessing',
            'SitesManager.deleteSite.end'             => 'deleteSiteSpecificAnonymisationSettings',
        ];
    }

    public function shouldDisablePostProcessing(&$shouldDisable, $request)
    {
        // We disable the post processor for this API method as it passes through the results of
        // `Live.getLastVisitsDetails`, which is already post processed.
        // Otherwise, the PostProcessor would trigger warning when trying to calculate a totals row.
        if (isset($request['method']) && ($request['method'] === 'PrivacyManager.findDataSubjects')) {
            $shouldDisable = true;
        }
    }

    public function onConfigureVisualisation(Plugin\Visualization $view)
    {
        $roundingRequest = [
            'idSite' => $view->requestConfig->getRequestParam('idSite'),
            'segment' => $view->requestConfig->getRequestParam('segment'),
        ];

        if (DataRounding::shouldApplyForRequest($roundingRequest)) {
            if (!$view->config->show_footer_message) {
                $view->config->show_footer_message = '';
            } elseif (!str_ends_with($view->config->show_footer_message, '<br/>')) {
                $view->config->show_footer_message .= '<br/>';
            }

            $view->config->show_footer_message .= Piwik::translate('PrivacyManager_InfoCountsRoundedForPrivacy') . '<br/>';
        }

        if ($view->requestConfig->getApiModuleToRequest() === 'Referrers' && !$view->requestConfig->idSubtable) {
            $idSite = $view->requestConfig->getRequestParam('idSite');
            if (!is_numeric($idSite) || !$idSite) {
                $idSite = null;
            } else {
                $idSite = (int) $idSite;
            }
            $config = new Config($idSite);
            if ($config->anonymizeReferrer == ReferrerAnonymizer::EXCLUDE_NONE) {
                return;
            }
            if (!$view->config->show_footer_message) {
                $view->config->show_footer_message = '';
            }
            $methods = ReferrerAnonymizer::getAvailableAnonymizationOptions();
            if (!empty($methods[$config->anonymizeReferrer])) {
                $view->config->show_footer_message .= Piwik::translate('PrivacyManager_InfoSomeReferrerInfoMayBeAnonymized', $methods[$config->anonymizeReferrer]);
            }
        }
    }

    /**
     * Register the new tables, so Matomo knows about them.
     *
     * @param array $allTablesInstalled
     */
    public function getTablesInstalled(&$allTablesInstalled)
    {
        $allTablesInstalled[] = Common::prefixTable(LogDataAnonymizations::getDbTableName());
    }

    public function isTrackerPlugin()
    {
        return true;
    }

    /**
     * Whether the request being served is the GDPR tools searching for data subjects, or listing the segments they
     * can search by, for a user with admin access to at least one website.
     *
     * Only the root request counts, as for the visits log check in Live's API, so a search sent within a bulk
     * request does not.
     */
    private static function isDataSubjectSearchRequest(): bool
    {
        $rootApiMethod = \Piwik\API\Request::getRootApiRequestMethod();

        if ($rootApiMethod === 'PrivacyManager.findDataSubjects') {
            return Piwik::isUserHasSomeAdminAccess();
        }

        return $rootApiMethod === 'API.getSegmentsMetadata'
            && 1 === Request::fromRequest()->getIntegerParameter(self::DATA_SUBJECT_SEARCH_SEGMENTS_PARAMETER, 0)
            && Piwik::isUserHasSomeAdminAccess();
    }

    /**
     * Whether the GDPR tools, in the request being served, may search every requested website by the segments that
     * identify a visitor: none of the websites the user can view is one the GDPR tools cannot search (see
     * {@link getIdSitesByDataSubjectSearchScope()}), and any of them that limits the segments is one where only the
     * visits of visitors who gave consent can be found. Elsewhere, a limit on segments stays in force.
     *
     * Every site list the request holds must qualify, whether given as idSite or idSites, in the query or the body,
     * as the segments list may read any of them.
     */
    private static function canDataSubjectSearchUseVisitorSegments(): bool
    {
        if (!self::isDataSubjectSearchRequest()) {
            return false;
        }

        $siteLists = [];
        foreach ([Request::fromGet(), Request::fromPost()] as $request) {
            foreach (['idSite', 'idSites'] as $name) {
                $siteList = $request->getParameter($name, '');
                if ('' !== $siteList && [] !== $siteList) {
                    $siteLists[] = $siteList;
                }
            }
        }

        if (empty($siteLists)) {
            return false;
        }

        foreach ($siteLists as $siteList) {
            $sites = self::getIdSitesByDataSubjectSearchScope($siteList);

            if (!empty($sites['none']) || (empty($sites['all']) && empty($sites['consentedVisitsOnly']))) {
                return false;
            }

            foreach ($sites['all'] as $idSite) {
                if (LimitSegments::getInstance($idSite)->getValue()) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Puts back the segments that identify a visitor - user ID, visitor ID, visit ID and visitor IP - for the GDPR
     * tools, where a compliance policy limits the visitor profile to the visits of visitors who gave consent and so
     * removes them. Only those are needed to find a data subject; every other segment the policy removes stays
     * removed. The search itself only returns the visits of visitors who gave consent on such a website.
     *
     * Runs after the other segment filters, so that it sees what they removed.
     */
    public function addDataSubjectSearchSegments(SegmentsList &$list, array $idSites): void
    {
        if (!self::canDataSubjectSearchUseVisitorSegments()) {
            return;
        }

        foreach ([new UserId(), new VisitorId(), new VisitId(), new VisitIp()] as $dimension) {
            if (null !== $list->getSegment($dimension->getSegmentName())) {
                continue;
            }

            $factory = new DimensionSegmentFactory($dimension);

            if ($dimension instanceof UserId || $dimension instanceof VisitorId) {
                // their own configuration only adds the segment where the visitor profile is enabled
                $list->addSegment($factory->createSegment(null));
            } else {
                $dimension->configureSegments($list, $factory);
            }
        }
    }

    /**
     * Sorts the requested websites the user can view by which of their visits the GDPR tools can find: all of them,
     * only those of visitors who gave consent, or none.
     *
     * The answer is kept for the request, as a search asks for it several times.
     *
     * @internal
     * @param int|string|array<int|string> $idSite Website ID(s), as accepted by {@link Site::getIdSitesFromIdSitesString()}.
     * @return array{all: int[], consentedVisitsOnly: int[], none: int[]}
     */
    public static function getIdSitesByDataSubjectSearchScope($idSite): array
    {
        $cache = \Piwik\Cache::getTransientCache();
        $cacheKey = 'PrivacyManager.getIdSitesByDataSubjectSearchScope.'
            . md5(Piwik::getCurrentUserLogin() . (json_encode($idSite) ?: ''));

        if ($cache->contains($cacheKey)) {
            return $cache->fetch($cacheKey);
        }

        $sites = ['all' => [], 'consentedVisitsOnly' => [], 'none' => []];

        foreach (Site::getIdSitesFromIdSitesString($idSite, false, true) as $siteId) {
            if (!Piwik::isUserHasViewAccess($siteId)) {
                continue;
            }

            $siteId = (int) $siteId;

            if (Live::isVisitorProfileEnabled($siteId)) {
                // returns false if either logs or profiles are disabled
                $scope = 'all';
            } elseif (Live::isVisitorProfileLimitedToConsentedVisits($siteId) && Piwik::isUserHasAdminAccess($siteId)) {
                // the policy disables the visits log, while the settings keep the visitor profile enabled. Only a
                // user with admin access to the website answers its visitors' requests to access or erase their data
                $scope = 'consentedVisitsOnly';
            } else {
                $scope = 'none';
            }

            $sites[$scope][] = $siteId;
        }

        $cache->save($cacheKey, $sites);

        return $sites;
    }

    public function getClientSideTranslationKeys(&$translationKeys)
    {
        $translationKeys[] = 'CoreAdminHome_OptOutExplanation';
        $translationKeys[] = 'CoreAdminHome_OptOutExplanationIntro';
        $translationKeys[] = 'CoreAdminHome_OptOutCustomOptOutLink';
        $translationKeys[] = 'CoreAdminHome_SettingsSaveSuccess';
        $translationKeys[] = 'General_Action';
        $translationKeys[] = 'General_ClickHere';
        $translationKeys[] = 'General_DailyReports';
        $translationKeys[] = 'General_Details';
        $translationKeys[] = 'General_Id';
        $translationKeys[] = 'General_MonthlyReports';
        $translationKeys[] = 'General_Ok';
        $translationKeys[] = 'General_RangeReports';
        $translationKeys[] = 'General_Recommended';
        $translationKeys[] = 'General_UserId';
        $translationKeys[] = 'General_Visit';
        $translationKeys[] = 'General_VisitId';
        $translationKeys[] = 'General_VisitorID';
        $translationKeys[] = 'General_VisitorIP';
        $translationKeys[] = 'General_Website';
        $translationKeys[] = 'General_WeeklyReports';
        $translationKeys[] = 'General_YearlyReports';
        $translationKeys[] = 'Intl_PeriodDays';
        $translationKeys[] = 'Intl_PeriodMonths';
        $translationKeys[] = 'Live_ViewVisitorProfile';
        $translationKeys[] = 'PrivacyManager_AddUserIdToSearch';
        $translationKeys[] = 'PrivacyManager_AddVisitorIPToSearch';
        $translationKeys[] = 'PrivacyManager_AddVisitorIdToSearch';
        $translationKeys[] = 'PrivacyManager_AnonymizeData';
        $translationKeys[] = 'PrivacyManager_AnonymizeDataConfirm';
        $translationKeys[] = 'PrivacyManager_AnonymizeDataNow';
        $translationKeys[] = 'PrivacyManager_AnonymizeIp';
        $translationKeys[] = 'PrivacyManager_AnonymizeIpDescription';
        $translationKeys[] = 'PrivacyManager_AnonymizeIpHelp';
        $translationKeys[] = 'PrivacyManager_AnonymizeIpInlineHelp';
        $translationKeys[] = 'PrivacyManager_AnonymizeIpMaskLengtDescription';
        $translationKeys[] = 'PrivacyManager_AnonymizeLocation';
        $translationKeys[] = 'PrivacyManager_AnonymizeLocationHelp';
        $translationKeys[] = 'Ecommerce_AnonymizeOrderIdNote';
        $translationKeys[] = 'PrivacyManager_AnonymizeProcessInfo';
        $translationKeys[] = 'PrivacyManager_AnonymizeReferrer';
        $translationKeys[] = 'PrivacyManager_AnonymizeReferrerNote';
        $translationKeys[] = 'PrivacyManager_AnonymizeRowDataFrom';
        $translationKeys[] = 'PrivacyManager_AnonymizeRowDataTo';
        $translationKeys[] = 'PrivacyManager_AnonymizeSites';
        $translationKeys[] = 'PrivacyManager_AnonymizeUserId';
        $translationKeys[] = 'PrivacyManager_AnonymizeUserIdHelp';
        $translationKeys[] = 'PrivacyManager_AskingForConsent';
        $translationKeys[] = 'PrivacyManager_AwarenessDocumentation';
        $translationKeys[] = 'PrivacyManager_AwarenessDocumentationDesc1';
        $translationKeys[] = 'PrivacyManager_AwarenessDocumentationDesc2';
        $translationKeys[] = 'PrivacyManager_AwarenessDocumentationDesc3';
        $translationKeys[] = 'PrivacyManager_AwarenessDocumentationDesc4';
        $translationKeys[] = 'PrivacyManager_AwarenessDocumentationIntro';
        $translationKeys[] = 'PrivacyManager_BackgroundColor';
        $translationKeys[] = 'PrivacyManager_ConsentManagementPlatforms';
        $translationKeys[] = 'PrivacyManager_ConsentManagementPlatformsIntro';
        $translationKeys[] = 'PrivacyManager_ConsentManagementPlatformsOutro';
        $translationKeys[] = 'PrivacyManager_ConsentNotRequiredCondition1';
        $translationKeys[] = 'PrivacyManager_ConsentNotRequiredCondition2';
        $translationKeys[] = 'PrivacyManager_ConsentNotRequiredCondition3';
        $translationKeys[] = 'PrivacyManager_ConsentNotRequiredCondition4';
        $translationKeys[] = 'PrivacyManager_ConsentNotRequiredIntro';
        $translationKeys[] = 'PrivacyManager_ConsentRequirements';
        $translationKeys[] = 'PrivacyManager_ConsentRequirementsIntro';
        $translationKeys[] = 'PrivacyManager_ConsentRequirementsReasonPersonalData';
        $translationKeys[] = 'PrivacyManager_ConsentRequirementsReasonStorage';
        $translationKeys[] = 'PrivacyManager_ApplyStyling';
        $translationKeys[] = 'PrivacyManager_BackgroundColor';
        $translationKeys[] = 'PrivacyManager_BuildYourOwn';
        $translationKeys[] = 'PrivacyManager_DBPurged';
        $translationKeys[] = 'PrivacyManager_DataProcessingAgreement';
        $translationKeys[] = 'PrivacyManager_DataProcessingAgreementIntro1Linked';
        $translationKeys[] = 'PrivacyManager_DataProcessingAgreementIntro2';
        $translationKeys[] = 'PrivacyManager_DataRetention';
        $translationKeys[] = 'PrivacyManager_DataRetentionInMatomo';
        $translationKeys[] = 'PrivacyManager_DataRetentionOverall';
        $translationKeys[] = 'PrivacyManager_DeleteAggregateReportsDetailedInfo';
        $translationKeys[] = 'PrivacyManager_DeleteBothConfirmTitle';
        $translationKeys[] = 'PrivacyManager_DeleteBothConfirmBody';
        $translationKeys[] = 'PrivacyManager_DeleteDataDescription';
        $translationKeys[] = 'PrivacyManager_DeleteDataInterval';
        $translationKeys[] = 'PrivacyManager_DeleteLogsConfirmTitle';
        $translationKeys[] = 'PrivacyManager_DeleteLogsConfirmBody';
        $translationKeys[] = 'PrivacyManager_DeleteLogsOlderThan';
        $translationKeys[] = 'PrivacyManager_DeleteOldAggregatedReports';
        $translationKeys[] = 'PrivacyManager_DeleteOldRawData';
        $translationKeys[] = 'PrivacyManager_DeleteRawDataInfo';
        $translationKeys[] = 'PrivacyManager_DeleteReportsConfirmTitle';
        $translationKeys[] = 'PrivacyManager_DeleteReportsConfirmBody';
        $translationKeys[] = 'PrivacyManager_DeleteReportsInfo2';
        $translationKeys[] = 'PrivacyManager_DeleteReportsInfo3';
        $translationKeys[] = 'PrivacyManager_DeleteReportsOlderThan';
        $translationKeys[] = 'PrivacyManager_DeleteSchedulingSettings';
        $translationKeys[] = 'PrivacyManager_DeleteSelectedVisits';
        $translationKeys[] = 'PrivacyManager_DeleteVisitsConfirm';
        $translationKeys[] = 'PrivacyManager_DeletionFromMatomoOnly';
        $translationKeys[] = 'PrivacyManager_DoNotTrack_Description';
        $translationKeys[] = 'PrivacyManager_DoNotTrack_Disabled';
        $translationKeys[] = 'PrivacyManager_DoNotTrack_DisabledMoreInfo';
        $translationKeys[] = 'PrivacyManager_DoNotTrack_Enabled';
        $translationKeys[] = 'PrivacyManager_DoNotTrack_EnabledMoreInfo';
        $translationKeys[] = 'PrivacyManager_DoNotTrack_SupportDNTPreference';
        $translationKeys[] = 'PrivacyManager_DoNotTrack_Deprecated';
        $translationKeys[] = 'PrivacyManager_ExportSelectedVisits';
        $translationKeys[] = 'PrivacyManager_ExportingNote';
        $translationKeys[] = 'PrivacyManager_EPrivacyAnonymousTrackingConsent';
        $translationKeys[] = 'PrivacyManager_EPrivacyCheckLocalRules';
        $translationKeys[] = 'PrivacyManager_EPrivacyConsentRequired';
        $translationKeys[] = 'PrivacyManager_EPrivacyDirectiveArticle53Intro';
        $translationKeys[] = 'PrivacyManager_EPrivacyExampleAuthenticationSecurity';
        $translationKeys[] = 'PrivacyManager_EPrivacyExampleCartBilling';
        $translationKeys[] = 'PrivacyManager_EPrivacyExampleConsentStatus';
        $translationKeys[] = 'PrivacyManager_EPrivacyExampleLoadBalancing';
        $translationKeys[] = 'PrivacyManager_EPrivacyExamplePersonalisation';
        $translationKeys[] = 'PrivacyManager_EPrivacyExceptionsExist';
        $translationKeys[] = 'PrivacyManager_EPrivacyFurtherInformationTitle';
        $translationKeys[] = 'PrivacyManager_EPrivacyFurtherInfoDirectiveAndAnalytics';
        $translationKeys[] = 'PrivacyManager_EPrivacyFurtherInfoFrenchVisitors';
        $translationKeys[] = 'PrivacyManager_EPrivacyFurtherInfoTdddgCompliance';
        $translationKeys[] = 'PrivacyManager_EPrivacyFurtherInfoWithoutConsent';
        $translationKeys[] = 'PrivacyManager_EPrivacyIntro';
        $translationKeys[] = 'PrivacyManager_EPrivacyLaws';
        $translationKeys[] = 'PrivacyManager_EPrivacyNationalImplementationAnalyticsExempt';
        $translationKeys[] = 'PrivacyManager_EPrivacyNationalImplementationPriorConsent';
        $translationKeys[] = 'PrivacyManager_EPrivacyNationalImplementationsTitle';
        $translationKeys[] = 'PrivacyManager_EPrivacyStrictlyNecessaryExamplesTitle';
        $translationKeys[] = 'PrivacyManager_EPrivacyTransmissionException';
        $translationKeys[] = 'PrivacyManager_FindDataSubjectsBy';
        $translationKeys[] = 'PrivacyManager_FindMatchingDataSubjects';
        $translationKeys[] = 'PrivacyManager_FontColor';
        $translationKeys[] = 'PrivacyManager_FontFamily';
        $translationKeys[] = 'PrivacyManager_FontSize';
        $translationKeys[] = 'PrivacyManager_ForceCookielessTracking';
        $translationKeys[] = 'PrivacyManager_ForceCookielessTrackingDescription';
        $translationKeys[] = 'PrivacyManager_ForceCookielessTrackingDescription2';
        $translationKeys[] = 'PrivacyManager_ForceCookielessTrackingDescriptionNotWritable';
        $translationKeys[] = 'PrivacyManager_GdprChecklistDesc1';
        $translationKeys[] = 'PrivacyManager_GdprChecklistDesc2';
        $translationKeys[] = 'PrivacyManager_GdprChecklists';
        $translationKeys[] = 'PrivacyManager_GdprOverview';
        $translationKeys[] = 'PrivacyManager_GdprOverviewApplicabilityCondition1';
        $translationKeys[] = 'PrivacyManager_GdprOverviewApplicabilityCondition2';
        $translationKeys[] = 'PrivacyManager_GdprOverviewApplicabilityCondition2Detail1';
        $translationKeys[] = 'PrivacyManager_GdprOverviewApplicabilityCondition2Detail2';
        $translationKeys[] = 'PrivacyManager_GdprOverviewApplicabilityIntro';
        $translationKeys[] = 'PrivacyManager_GdprOverviewIntro1';
        $translationKeys[] = 'PrivacyManager_GdprOverviewIntro2';
        $translationKeys[] = 'PrivacyManager_GdprOverviewIntro3';
        $translationKeys[] = 'PrivacyManager_GdprOverviewIntro4';
        $translationKeys[] = 'PrivacyManager_GdprOverviewKeyPoint1';
        $translationKeys[] = 'PrivacyManager_GdprOverviewMatomoPersonalData';
        $translationKeys[] = 'PrivacyManager_GdprTools';
        $translationKeys[] = 'PrivacyManager_GdprToolsOverviewHint';
        $translationKeys[] = 'PrivacyManager_GdprToolsPageIntro1';
        $translationKeys[] = 'PrivacyManager_GdprToolsPageIntro2';
        $translationKeys[] = 'PrivacyManager_GdprToolsPageIntroAccessRight';
        $translationKeys[] = 'PrivacyManager_GdprToolsPageIntroEraseRight';
        $translationKeys[] = 'PrivacyManager_GeolocationAnonymizeIpNote';
        $translationKeys[] = 'PrivacyManager_GetPurgeEstimate';
        $translationKeys[] = 'PrivacyManager_DetermineConsentNeedAction1';
        $translationKeys[] = 'PrivacyManager_DetermineConsentNeedAction2';
        $translationKeys[] = 'PrivacyManager_DetermineConsentNeedIntro';
        $translationKeys[] = 'PrivacyManager_HandlingPreviouslyCollectedData';
        $translationKeys[] = 'PrivacyManager_HandlingPreviouslyCollectedDataDetails';
        $translationKeys[] = 'PrivacyManager_HandlingPreviouslyCollectedDataIntro';
        $translationKeys[] = 'PrivacyManager_HowToObtainValidConsent';
        $translationKeys[] = 'PrivacyManager_IndividualsRights';
        $translationKeys[] = 'PrivacyManager_IndividualsRightsAccess';
        $translationKeys[] = 'PrivacyManager_IndividualsRightsChildren';
        $translationKeys[] = 'PrivacyManager_IndividualsRightsErasure';
        $translationKeys[] = 'PrivacyManager_IndividualsRightsInform';
        $translationKeys[] = 'PrivacyManager_IndividualsRightsIntro';
        $translationKeys[] = 'PrivacyManager_IndividualsRightsObject';
        $translationKeys[] = 'PrivacyManager_IndividualsRightsPortability';
        $translationKeys[] = 'PrivacyManager_IndividualsRightsRectification';
        $translationKeys[] = 'PrivacyManager_KeepBasicMetrics';
        $translationKeys[] = 'PrivacyManager_KeepBasicMetricsReportsDetailedInfo';
        $translationKeys[] = 'PrivacyManager_KeepDataFor';
        $translationKeys[] = 'PrivacyManager_KeepReportSegments';
        $translationKeys[] = 'PrivacyManager_LastAction';
        $translationKeys[] = 'PrivacyManager_LastDelete';
        $translationKeys[] = 'PrivacyManager_LeastDaysInput';
        $translationKeys[] = 'PrivacyManager_LeastMonthsInput';
        $translationKeys[] = 'PrivacyManager_MatchingDataSubjects';
        $translationKeys[] = 'PrivacyManager_NextDelete';
        $translationKeys[] = 'PrivacyManager_NoDataSubjectsFound';
        $translationKeys[] = 'PrivacyManager_OptOutAppearance';
        $translationKeys[] = 'PrivacyManager_OptOutCustomize';
        $translationKeys[] = 'PrivacyManager_OptOutHtmlCode';
        $translationKeys[] = 'PrivacyManager_OptOutPreview';
        $translationKeys[] = 'PrivacyManager_OptOutUseTracker';
        $translationKeys[] = 'PrivacyManager_OptOutUseStandalone';
        $translationKeys[] = 'PrivacyManager_OptOutCodeTypeExplanation';
        $translationKeys[] = 'PrivacyManager_OptOutExplanationCookieDeletion';
        $translationKeys[] = 'PrivacyManager_OptOutExplanationCookieDeletionCheck';
        $translationKeys[] = 'PrivacyManager_OptOutExplanationIntro';
        $translationKeys[] = 'PrivacyManager_OptOutRememberToTest';
        $translationKeys[] = 'PrivacyManager_OptOutRememberToTestBody';
        $translationKeys[] = 'PrivacyManager_OptOutRememberToTestStep1';
        $translationKeys[] = 'PrivacyManager_OptOutRememberToTestStep2';
        $translationKeys[] = 'PrivacyManager_OptOutRememberToTestStep3';
        $translationKeys[] = 'PrivacyManager_OptOutRememberToTestStep4';
        $translationKeys[] = 'PrivacyManager_PseudonymizeUserId';
        $translationKeys[] = 'PrivacyManager_PseudonymizeUserIdNote';
        $translationKeys[] = 'PrivacyManager_PseudonymizeUserIdNote2';
        $translationKeys[] = 'PrivacyManager_PurgeNow';
        $translationKeys[] = 'PrivacyManager_PurgeNowConfirmTitle';
        $translationKeys[] = 'PrivacyManager_PurgeNowConfirmBody';
        $translationKeys[] = 'PrivacyManager_PurgingData';
        $translationKeys[] = 'PrivacyManager_RawDataNeverRemoved';
        $translationKeys[] = 'PrivacyManager_RawDataRemovedAfter';
        $translationKeys[] = 'PrivacyManager_ReportsDataSavedEstimate';
        $translationKeys[] = 'PrivacyManager_ReportsNeverRemoved';
        $translationKeys[] = 'PrivacyManager_ReportsRemovedAfter';
        $translationKeys[] = 'PrivacyManager_OnlyConsentedVisitsCanBeFound';
        $translationKeys[] = 'PrivacyManager_ResultIncludesAllVisits';
        $translationKeys[] = 'CoreHome_ConsentState';
        $translationKeys[] = 'CoreHome_ConsentStateConsented';
        $translationKeys[] = 'PrivacyManager_ResultTruncated';
        $translationKeys[] = 'PrivacyManager_SaveSettingsBeforePurge';
        $translationKeys[] = 'PrivacyManager_SearchForDataSubject';
        $translationKeys[] = 'PrivacyManager_SecurityProcedures';
        $translationKeys[] = 'PrivacyManager_SecurityProceduresDesc1';
        $translationKeys[] = 'PrivacyManager_SecurityProceduresDesc2';
        $translationKeys[] = 'PrivacyManager_SecurityProceduresDesc3';
        $translationKeys[] = 'PrivacyManager_SecurityProceduresDesc4';
        $translationKeys[] = 'PrivacyManager_SecurityProceduresIntro';
        $translationKeys[] = 'PrivacyManager_SeeAlsoOurOfficialGuidePrivacy';
        $translationKeys[] = 'PrivacyManager_SelectWebsite';
        $translationKeys[] = 'PrivacyManager_SiteDataNotAvailable';
        $translationKeys[] = 'PrivacyManager_SiteDataNotAvailableCertainSites';
        $translationKeys[] = 'PrivacyManager_VisitorLogsProfilesDisabledMessage';
        $translationKeys[] = 'PrivacyManager_VisitorLogsProfilesSiteNamesDisabledMessage';
        $translationKeys[] = 'PrivacyManager_PleaseEnableVisitorLogsProfiles';
        $translationKeys[] = 'PrivacyManager_PleaseEnableVisitorLogsProfilesSites';
        $translationKeys[] = 'PrivacyManager_TeaserHeader';
        $translationKeys[] = 'PrivacyManager_TrackingOptOut';
        $translationKeys[] = 'PrivacyManager_UsersOptOutIntro';
        $translationKeys[] = 'PrivacyManager_ShowIntro';
        $translationKeys[] = 'PrivacyManager_UnderstandingYourLegalObligations';
        $translationKeys[] = 'PrivacyManager_UnderstandingYourLegalObligationsBulletExemptions';
        $translationKeys[] = 'PrivacyManager_UnderstandingYourLegalObligationsBulletNoComplianceRequirements';
        $translationKeys[] = 'PrivacyManager_UnderstandingYourLegalObligationsBulletPersonalDataOnly';
        $translationKeys[] = 'PrivacyManager_UnderstandingYourLegalObligationsBulletStrictConsent';
        $translationKeys[] = 'PrivacyManager_UnderstandingYourLegalObligationsBulletTransparencyOptOut';
        $translationKeys[] = 'PrivacyManager_UnderstandingYourLegalObligationsIntro1';
        $translationKeys[] = 'PrivacyManager_UnderstandingYourLegalObligationsIntro2';
        $translationKeys[] = 'PrivacyManager_UnderstandingYourLegalObligationsIntro3';
        $translationKeys[] = 'PrivacyManager_UnderstandingYourLegalObligationsIntro4';
        $translationKeys[] = 'PrivacyManager_UnderstandingYourLegalObligationsIntro5';
        $translationKeys[] = 'PrivacyManager_UnsetActionColumns';
        $translationKeys[] = 'PrivacyManager_UnsetActionColumnsHelp';
        $translationKeys[] = 'PrivacyManager_UnsetVisitColumns';
        $translationKeys[] = 'PrivacyManager_UnsetVisitColumnsHelp';
        $translationKeys[] = 'PrivacyManager_UseAnonymizeIp';
        $translationKeys[] = 'Ecommerce_UseAnonymizeOrderId';
        $translationKeys[] = 'PrivacyManager_UseAnonymizeTrackingData';
        $translationKeys[] = 'PrivacyManager_UseAnonymizedIpForVisitEnrichment';
        $translationKeys[] = 'PrivacyManager_UseAnonymizedIpForVisitEnrichmentDesc';
        $translationKeys[] = 'PrivacyManager_UseAnonymizedIpForVisitEnrichmentNote';
        $translationKeys[] = 'PrivacyManager_UseAnonymizedIpForVisitEnrichmentReadMore';
        $translationKeys[] = 'PrivacyManager_UseDeleteLog';
        $translationKeys[] = 'PrivacyManager_UseDeleteReports';
        $translationKeys[] = 'PrivacyManager_VisitsMatchedCriteria';
        $translationKeys[] = 'PrivacyManager_VisitsSuccessfullyDeleted';
        $translationKeys[] = 'PrivacyManager_VisitsSuccessfullyExported';
        $translationKeys[] = 'PrivacyManager_WhenDoINeedConsent';
        $translationKeys[] = 'PrivacyManager_ValidConsentRequirement1';
        $translationKeys[] = 'PrivacyManager_ValidConsentRequirement2';
        $translationKeys[] = 'PrivacyManager_ValidConsentRequirement3';
        $translationKeys[] = 'PrivacyManager_ValidConsentRequirement4';
        $translationKeys[] = 'PrivacyManager_ValidConsentRequirement5';
        $translationKeys[] = 'PrivacyManager_ValidConsentRequirement6';
        $translationKeys[] = 'PrivacyManager_ValidConsentRequirement7';
        $translationKeys[] = 'PrivacyManager_ValidConsentRequirement8';
        $translationKeys[] = 'PrivacyManager_ValidConsentRequirement9';
        $translationKeys[] = 'PrivacyManager_ValidConsentRequirement10';
        $translationKeys[] = 'UsersManager_AllWebsites';
        $translationKeys[] = 'PrivacyManager_ConsentManager';
        $translationKeys[] = 'PrivacyManager_ConsentManagerDetected';
        $translationKeys[] = 'PrivacyManager_ConsentManagerConnected';
        $translationKeys[] = 'PrivacyManager_PreviousRawDataAnonymizations';
        $translationKeys[] = 'PrivacyManager_Requester';
        $translationKeys[] = 'PrivacyManager_AffectedIDSites';
        $translationKeys[] = 'PrivacyManager_AffectedDate';
        $translationKeys[] = 'PrivacyManager_Anonymize';
        $translationKeys[] = 'PrivacyManager_VisitColumns';
        $translationKeys[] = 'CorePluginsAdmin_Status';
        $translationKeys[] = 'PrivacyManager_LinkVisitActionColumns';
        $translationKeys[] = 'PrivacyManager_IPAddress';
        $translationKeys[] = 'PrivacyManager_ScheduledDate';
        $translationKeys[] = 'PrivacyManager_JobStartDate';
        $translationKeys[] = 'PrivacyManager_JobFinishDate';
        $translationKeys[] = 'PrivacyManager_CurrentOutput';
        $translationKeys[] = 'PrivacyManager_Output';
        $translationKeys[] = 'PrivacyManager_Scheduled';
        $translationKeys[] = 'PrivacyManager_InProgress';
        $translationKeys[] = 'PrivacyManager_AnonymizePreviousData';
        $translationKeys[] = 'PrivacyManager_AnonymizePreviousDataDescription';
        $translationKeys[] = 'PrivacyManager_AnonymizePreviousDataOnlySuperUser';
        $translationKeys[] = 'Overlay_Location';
        $translationKeys[] = 'General_UserId';
        $translationKeys[] = 'General_Done';
        $translationKeys[] = 'PrivacyManager_UseRandomizeConfigId';
        $translationKeys[] = 'PrivacyManager_RandomizeConfigIdNote';
        $translationKeys[] = 'PrivacyManager_RandomizeConfigIdNoteWarning';
        $translationKeys[] = 'PrivacyManager_ConfirmConfigRandomisationEnabled';
        $translationKeys[] = 'PrivacyManager_ConfirmConfigRandomisationEnabledPerSite';
        $translationKeys[] = 'PrivacyManager_ConfirmConfigRandomisationExplanation';
        $translationKeys[] = 'PrivacyManager_SiteAnonymizationConfig';
        $translationKeys[] = 'PrivacyManager_UseSystemSettings';
        $translationKeys[] = 'PrivacyManager_UseSiteSpecificSettings';
        $translationKeys[] = 'PrivacyManager_UseSiteSpecificSettingsHelpText';
        $translationKeys[] = 'PrivacyManager_Compliance';
        $translationKeys[] = 'PrivacyManager_ComplianceApplySettingsTo';
        $translationKeys[] = 'PrivacyManager_ComplianceScopeSingleWebsite';
        $translationKeys[] = 'PrivacyManager_ComplianceScopeOverrideNote';
        $translationKeys[] = 'PrivacyManager_ComplianceScopeAllWebsitesNotice';
        $translationKeys[] = 'PrivacyManager_ComplianceHybridTrackingTitle';
        $translationKeys[] = 'PrivacyManager_ComplianceHybridTrackingConsentedDataNote';
        $translationKeys[] = 'PrivacyManager_ComplianceHybridTrackingDescription';
        $translationKeys[] = 'PrivacyManager_ComplianceHybridTrackingRequirementsIntro';
        $translationKeys[] = 'PrivacyManager_ComplianceHybridTrackingRequirementPolicy';
        $translationKeys[] = 'PrivacyManager_ComplianceHybridTrackingRequirementConsent';
        $translationKeys[] = 'PrivacyManager_ComplianceHybridTrackingToggleTitle';
        $translationKeys[] = 'PrivacyManager_ComplianceHybridTrackingToggleHelpAllWebsites';
        $translationKeys[] = 'PrivacyManager_ComplianceHybridTrackingToggleHelpSingleWebsite';
        $translationKeys[] = 'PrivacyManager_ComplianceHybridTrackingEnabledForAllWebsites';
        $translationKeys[] = 'PrivacyManager_ComplianceScopeSingleWebsiteNotice';
        $translationKeys[] = 'PrivacyManager_ComplianceEnforceCheckboxIntro';
        $translationKeys[] = 'PrivacyManager_ComplianceEnforceCheckboxTitle';
        $translationKeys[] = 'PrivacyManager_ComplianceEnforceCheckboxHelp';
        $translationKeys[] = 'PrivacyManager_ComplianceEnforceRetentionConfirmTitle';
        $translationKeys[] = 'PrivacyManager_ComplianceEnforceRetentionConfirmBody';
        $translationKeys[] = 'PrivacyManager_ComplianceTableSettingName';
        $translationKeys[] = 'PrivacyManager_ComplianceTableSettingStatus';
        $translationKeys[] = 'PrivacyManager_ComplianceTableSettingNotes';
        $translationKeys[] = 'PrivacyManager_ComplianceCompliant';
        $translationKeys[] = 'PrivacyManager_ComplianceNonCompliant';
        $translationKeys[] = 'PrivacyManager_ComplianceComplianceUnknown';
        $translationKeys[] = 'PrivacyManager_ComplianceEnforceAllTitle';
        $translationKeys[] = 'PrivacyManager_ComplianceCNILEnforceAllDescription';
        $translationKeys[] = 'PrivacyManager_ComplianceEnforceAllSettings';
        $translationKeys[] = 'General_Description';
        $translationKeys[] = 'PrivacyManager_ComplianceTableImpact';
        $translationKeys[] = 'PrivacyManager_ComplianceStatusEnforced';
        $translationKeys[] = 'PrivacyManager_ComplianceStatusCompliantEnforced';
        $translationKeys[] = 'PrivacyManager_ComplianceStatusAppliesOnSave';
        $translationKeys[] = 'PrivacyManager_ComplianceStatusOnByDefault';
        $translationKeys[] = 'PrivacyManager_ComplianceStatusManual';
        $translationKeys[] = 'PrivacyManager_ComplianceSettingsSaved';
        $translationKeys[] = 'PrivacyManager_ComplianceManagedOutsideTitle';
        $translationKeys[] = 'General_ErrorTryAgain';
        $translationKeys[] = 'General_ExceptionContactSupportGeneric';
        $translationKeys[] = 'PrivacyManager_ComplianceCNILTitle';
        $translationKeys[] = 'PrivacyManager_ComplianceCNILDescription';
        $translationKeys[] = 'General_MultiSitesSummary';
    }

    public function setTrackerCacheGeneral(&$cacheContent)
    {
        $config = new Config();
        $config->setTrackerCache($cacheContent);
        $cacheContent[self::OPTION_USERID_SALT] = self::getUserIdSalt();

        $purgeSettings = PrivacyManager::getPurgeDataSettings();
        $cacheContent['delete_logs_enable'] = $purgeSettings['delete_logs_enable'];
        $cacheContent['delete_logs_schedule_lowest_interval'] = $purgeSettings['delete_logs_schedule_lowest_interval'];
        $cacheContent['delete_logs_older_than'] = $purgeSettings['delete_logs_older_than'];
    }

    public function setTrackerCacheSiteAttributes(&$cacheContent, int $idSite): void
    {
        $config = new Config($idSite);
        $config->setTrackerCache($cacheContent);

        PolicyManager::storePolicySettingValuesInTrackerCache($cacheContent, $idSite);

        // a website enforcing a shorter retention has its raw data deleted earlier than the instance
        // wide value in the general cache says, so tracking requests must not add data older than that
        $purgeSettings = self::getPurgeDataSettings();
        if (!empty($purgeSettings['delete_logs_enable'])) {
            $siteRetentionDays = self::getStricterSiteRetentionDays($idSite, (int) $purgeSettings['delete_logs_older_than']);
            if (null !== $siteRetentionDays) {
                $cacheContent['delete_logs_older_than'] = $siteRetentionDays;
            }
        }

        $cacheContent[ConsentAwareAnalytics::TRACKER_CACHE_KEY] = ConsentAwareAnalytics::isEnabledForSite($idSite);
    }

    public function getStylesheetFiles(&$stylesheets)
    {
        $stylesheets[] = "plugins/PrivacyManager/vue/src/OptOutCustomizer/OptOutCustomizer.less";
        $stylesheets[] = "plugins/PrivacyManager/vue/src/ManageGdpr/ManageGdpr.less";
        $stylesheets[] = "plugins/PrivacyManager/stylesheets/gdprOverview.less";
        $stylesheets[] = "plugins/PrivacyManager/vue/src/AnonymizeLogData/AnonymizeLogData.less";
        $stylesheets[] = "plugins/PrivacyManager/stylesheets/footerLinks.less";
        $stylesheets[] = "plugins/PrivacyManager/stylesheets/compliance.less";
    }

    /**
     * Customize the Installation "default settings" form.
     */
    public function installationFormInit(FormDefaultSettings $form)
    {
        $form->addElement(
            'checkbox',
            'anonymise_ip',
            null,
            [
                'content' => '<div class="form-help">' . Piwik::translate('PrivacyManager_AnonymizeIpExtendedHelp', ['213.34.51.91', '213.34.0.0']) . '</div> &nbsp;&nbsp;' . IPAnonymisation::getInlineHelp(),
            ]
        );

        // default values
        $form->addDataSource(new HTML_QuickForm2_DataSource_Array([
            'do_not_track' => $this->dntChecker->isActive(),
            'anonymise_ip' => IPAnonymizer::isActive(),
        ]));
    }

    /**
     * Process the Installation "default settings" form submission
     */
    public function installationFormSubmit(FormDefaultSettings $form)
    {
        $anonymiseIp = (bool) $form->getSubmitValue('anonymise_ip');
        if ($anonymiseIp) {
            IPAnonymizer::activate();
        } else {
            IPAnonymizer::deactivate();
        }
    }

    /**
     * Returns the settings for the data purging feature.
     *
     * @return array<string, int>
     */
    public static function getPurgeDataSettings(): array
    {
        $settings = [];

        // load settings from ini config
        $config = PiwikConfig::getInstance();
        foreach (self::$purgeDataOptions as $configKey => $configSection) {
            $values = $config->$configSection;
            $settings[$configKey] = (int) $values[$configKey];
        }

        if (!Controller::isDataPurgeSettingsEnabled()) {
            return $settings;
        }

        // load the settings for the data purging settings
        foreach (self::$purgeDataOptions as $configName => $configSection) {
            $value = Option::get($configName);
            if ($value !== false) {
                $settings[$configName] = (int) $value;
            }
        }

        if (!empty($settings['delete_logs_older_than'])) {
            $settings['delete_logs_older_than'] = ReportRetentionSetting::getInstance()->getValue();
        }

        return $settings;
    }

    /**
     * Returns the retention period of each of the given websites that enforces a retention policy
     * of its own that is shorter than the one applied to all websites, so its raw data is deleted
     * earlier.
     *
     * Only websites with enforcement or policy state stored for them alone can be stricter, and one
     * query finds those, so an instance where no website has such state does no per website work.
     *
     * A website can only be stricter through the retention a policy requires, so when the caller
     * only deals with data newer than the shortest of those, there is nothing to look up at all.
     *
     * @param int[] $idSites The websites to check.
     * @param int $deleteLogsOlderThan The number of days after which raw data of all websites is deleted.
     * @param Date|null $oldestDate The oldest date the caller deals with, or null to always check.
     * @return array<int, int> The shorter number of days, indexed by website id.
     * @internal
     */
    public static function getStricterSiteRetentionPeriods(array $idSites, int $deleteLogsOlderThan, ?Date $oldestDate = null): array
    {
        if ($deleteLogsOlderThan <= 0 || empty($idSites)) {
            return [];
        }

        $policyRetentions = array_filter(ReportRetentionSetting::getPolicyRequirements(), 'is_int');
        if (empty($policyRetentions)) {
            return [];
        }

        if (
            null !== $oldestDate
            && !$oldestDate->isEarlier(Date::factory('today')->subDay(min($policyRetentions)))
        ) {
            return [];
        }

        $idSites = array_flip(array_map('intval', $idSites));

        $periods = [];
        foreach (self::getIdSitesWithOwnPolicyState() as $idSite) {
            if (!isset($idSites[$idSite])) {
                continue;
            }

            $retentionDays = self::getStricterSiteRetentionDays($idSite, $deleteLogsOlderThan);
            if (null !== $retentionDays) {
                $periods[$idSite] = $retentionDays;
            }
        }

        return $periods;
    }

    /**
     * Returns the retention period of the given website when it enforces a retention policy of its
     * own that is shorter than the one applied to all websites, so its raw data is deleted earlier.
     *
     * Only a website's own enforcement can make it stricter: the instance wide value already
     * includes any instance wide enforcement, and the configured option is the same for every
     * website, so null is returned for a website that enforces nothing. The website's value is
     * compared with the instance wide value as well as with the given number of days, because the
     * two can differ: when the data deletion settings cannot be changed in the UI, the purge uses
     * the value from the config file while the stored option, which the retention setting reads,
     * may still hold an older value.
     *
     * @param int $deleteLogsOlderThan The number of days after which raw data of all websites is deleted.
     * @return int|null The shorter number of days, or null when the website has no shorter period.
     * @internal
     */
    public static function getStricterSiteRetentionDays(int $idSite, int $deleteLogsOlderThan): ?int
    {
        if ($deleteLogsOlderThan <= 0) {
            return null;
        }

        $instanceRetention = ReportRetentionSetting::getInstance()->getValue();
        $siteRetention = ReportRetentionSetting::getInstance($idSite)->getValue();

        if (
            is_int($instanceRetention)
            && is_int($siteRetention)
            && $siteRetention > 0
            && $siteRetention < $instanceRetention
            && $siteRetention < $deleteLogsOlderThan
        ) {
            return $siteRetention;
        }

        return null;
    }

    /**
     * Returns the websites that have an enforcement state of a policy setting, or the state of a
     * compliance policy, stored for them alone. The names are matched by suffix, which may include
     * websites that turn out not to be stricter, but never leaves one out.
     *
     * @return int[]
     */
    private static function getIdSitesWithOwnPolicyState(): array
    {
        $rows = Db::fetchAll(
            sprintf(
                'SELECT DISTINCT idsite FROM `%s` WHERE setting_name LIKE ? OR setting_name LIKE ?',
                Common::prefixTable('site_setting')
            ),
            ['%' . PolicyEnforcementState::SETTING_NAME_SUFFIX, '%_policy_enabled']
        );

        return array_map('intval', array_column($rows, 'idsite'));
    }

    /**
     * Saves the supplied data purging settings.
     *
     * @param array $settings The settings to save.
     */
    public static function savePurgeDataSettings($settings)
    {
        foreach (self::$purgeDataOptions as $configName => $configSection) {
            if (isset($settings[$configName])) {
                Option::set($configName, (int) $settings[$configName]);
            }
        }

        Cache::deleteTrackerCache();
    }

    /**
     * Deletes old archived data (reports & metrics).
     *
     * Archive tables are not optimized after, as that is handled by a separate scheduled task
     * in CoreAdminHome. This is a scheduled task and will only execute every N days. The number
     * of days is determined by the delete_logs_schedule_lowest_interval config option.
     *
     * If delete_reports_enable is set to 1, old archive data is deleted. The following
     * config options can tweak this behavior:
     * - delete_reports_older_than: The number of months after which archive data is considered
     *                              old. The current month is not considered when applying this
     *                              value.
     * - delete_reports_keep_basic_metrics: If set to 1, keeps certain metric data. Right now,
     *                                      all metric data is kept.
     * - delete_reports_keep_day_reports: If set to 1, keeps old daily reports.
     * - delete_reports_keep_week_reports: If set to 1, keeps old weekly reports.
     * - delete_reports_keep_month_reports: If set to 1, keeps old monthly reports.
     * - delete_reports_keep_year_reports: If set to 1, keeps old yearly reports.
     */
    public function deleteReportData()
    {
        $settings = self::getPurgeDataSettings();

        // Make sure, data deletion is enabled
        if ($settings['delete_reports_enable'] == 0) {
            return false;
        }

        // make sure purging should run at this time (unless this is a forced purge)
        if (!$this->shouldPurgeData($settings, self::OPTION_LAST_DELETE_PIWIK_REPORTS, 'delete_logs_schedule_lowest_interval')) {
            return false;
        }

        // set last run time
        Option::set(self::OPTION_LAST_DELETE_PIWIK_REPORTS, Date::factory('today')->getTimestamp());

        ReportsPurger::make($settings, self::getAllMetricsToKeep())->purgeData();
        return true;
    }

    /**
     * Deletes old raw data based on the options set in the Deletelogs config
     * section. This is a scheduled task and will only execute every N days. The number
     * of days is determined by the delete_logs_schedule_lowest_interval config option.
     *
     * If delete_logs_enable is set to 1, old data in the log_visit, log_conversion,
     * log_conversion_item and log_link_visit_action tables is deleted. The following
     * options can tweak this behavior:
     * - delete_logs_older_than: The number of days after which raw data is considered old.
     *
     * @ToDo: return number of Rows deleted in last run; Display age of "oldest" row to help the user setting
     *        the day offset;
     */
    public function deleteLogData()
    {
        $settings = self::getPurgeDataSettings();

        // Make sure, data deletion is enabled
        if ($settings['delete_logs_enable'] == 0) {
            return false;
        }

        // make sure purging should run at this time
        if (!$this->shouldPurgeData($settings, self::OPTION_LAST_DELETE_PIWIK_LOGS, 'delete_logs_schedule_lowest_interval')) {
            return false;
        }

        /*
         * Tell the DB that log deletion has run BEFORE deletion is executed;
         * If deletion / table optimization exceeds execution time, other tasks maybe prevented of being executed
         * every time, when the schedule is triggered.
         */
        $lastDeleteDate = Date::factory("today")->getTimestamp();
        Option::set(self::OPTION_LAST_DELETE_PIWIK_LOGS, $lastDeleteDate);

        $shouldDeleteUnusedLogActions = $this->shouldPurgeData($settings, self::OPTION_LAST_DELETE_UNUSED_LOG_ACTIONS, 'delete_logs_unused_actions_schedule_lowest_interval');
        if ($shouldDeleteUnusedLogActions) {
            Option::set(self::OPTION_LAST_DELETE_UNUSED_LOG_ACTIONS, $lastDeleteDate);
        }

        // execute the purge
        /** @var LogDataPurger $logDataPurger */
        $logDataPurger = StaticContainer::get('Piwik\Plugins\PrivacyManager\LogDataPurger');
        $logDataPurger->purgeData($settings['delete_logs_older_than'], $shouldDeleteUnusedLogActions);

        return true;
    }

    /**
     * Returns an array describing what data would be purged if both raw data & report
     * purging is invoked.
     *
     * The returned array maps table names with the number of rows that will be deleted.
     * If the table name is mapped with -1, the table will be dropped.
     *
     * @param array $settings The config options to use in the estimate. If null, the real
     *                        options are used.
     * @return array
     */
    public static function getPurgeEstimate($settings = null)
    {
        if (is_null($settings)) {
            $settings = self::getPurgeDataSettings();
        }

        $result = [];

        if ($settings['delete_logs_enable']) {
            /** @var LogDataPurger $logDataPurger */
            $logDataPurger = StaticContainer::get('Piwik\Plugins\PrivacyManager\LogDataPurger');
            $result = array_merge($result, $logDataPurger->getPurgeEstimate($settings['delete_logs_older_than']));
        }

        if ($settings['delete_reports_enable']) {
            $reportsPurger = ReportsPurger::make($settings, self::getAllMetricsToKeep());
            $result = array_merge($result, $reportsPurger->getPurgeEstimate());
        }

        return $result;
    }

    private static function getReportDate($strPeriod, $strDate)
    {
        // if range, only look at the first date
        if ($strPeriod === 'range') {
            $idSite = Request::fromRequest()->getIntegerParameter('idSite', 0);

            if ($idSite) {
                $site     = new Site($idSite);
                $timezone = $site->getTimezone();
            } else {
                $timezone = 'UTC';
            }

            $period     = new Range('range', $strDate, $timezone);
            $reportDate = $period->getDateStart();
        } elseif (Period::isMultiplePeriod($strDate, $strPeriod)) {
            // if a multiple period, this function is irrelevant
            return false;
        } else {
            // otherwise, use the date as given
            $reportDate = Date::factory($strDate);
        }

        return $reportDate;
    }

    /**
     * Returns true if a report with the given year & month should be purged or not.
     *
     * If reportsOlderThan is set to null or not supplied, this function will check if
     * a report should be purged, based on existing configuration. In this case, if
     * delete_reports_enable is set to 0, this function will return false.
     *
     * @param int $reportDateYear The year of the report in question.
     * @param int $reportDateMonth The month of the report in question.
     * @param int|Date $reportsOlderThan If an int, the number of months a report must be older than
     *                                         in order to be purged. If a date, the date a report must be
     *                                         older than in order to be purged.
     * @return bool
     */
    public static function shouldReportBePurged($reportDateYear, $reportDateMonth, $reportsOlderThan = null)
    {
        // if no 'older than' value/date was supplied, use existing config
        if (is_null($reportsOlderThan)) {
            // if report deletion is not enabled, the report shouldn't be purged
            $settings = self::getPurgeDataSettings();
            if ($settings['delete_reports_enable'] == 0) {
                return false;
            }

            $reportsOlderThan = $settings['delete_reports_older_than'];
        }

        // if a integer was supplied, assume it is the number of months a report must be older than
        if (!($reportsOlderThan instanceof Date)) {
            $reportsOlderThan = Date::factory('today')->subMonth(1 + $reportsOlderThan);
        }

        return ReportsPurger::shouldReportBePurged($reportDateYear, $reportDateMonth, $reportsOlderThan);
    }

    /**
     * Returns the general metrics to keep when the 'delete_reports_keep_basic_metrics'
     * config is set to 1.
     */
    private static function getMetricsToKeep()
    {
        return ['nb_uniq_visitors', 'nb_visits', 'nb_users', 'nb_actions', 'max_actions',
                'sum_visit_length', 'bounce_count', 'nb_visits_converted', 'nb_conversions',
                'revenue', 'quantity', 'price', 'orders', 'uniques_estimated'];
    }

    /**
     * Returns the goal metrics to keep when the 'delete_reports_keep_basic_metrics'
     * config is set to 1.
     */
    private static function getGoalMetricsToKeep()
    {
        // keep all goal metrics
        return array_values(Metrics::$mappingFromIdToNameGoal);
    }

    /**
     * Returns the names of metrics that should be kept when purging as they appear in
     * archive tables.
     */
    public static function getAllMetricsToKeep()
    {
        $metricsToKeep = self::getMetricsToKeep();

        // convert goal metric names to correct archive names
        if (Common::isGoalPluginEnabled()) {
            $goalMetricsToKeep = self::getGoalMetricsToKeep();

            $maxGoalId = self::getMaxGoalId();

            // for each goal metric, there's a different name for each goal, including the overview,
            // the order report & cart report
            foreach ($goalMetricsToKeep as $metric) {
                for ($i = 1; $i <= $maxGoalId; ++$i) { // maxGoalId can be 0
                    $metricsToKeep[] = Archiver::getRecordName($metric, $i);
                }

                $metricsToKeep[] = Archiver::getRecordName($metric);
                $metricsToKeep[] = Archiver::getRecordName($metric, GoalManager::IDGOAL_ORDER);
                $metricsToKeep[] = Archiver::getRecordName($metric, GoalManager::IDGOAL_CART);
            }
        }

        return $metricsToKeep;
    }

    /**
     * Returns true if one of the purge data tasks should run now, false if it shouldn't.
     */
    private function shouldPurgeData($settings, $lastRanOption, $setting)
    {
        // Log deletion may not run until it is once rescheduled (initial run). This is the
        // only way to guarantee the calculated next scheduled deletion time.
        $initialDelete = Option::get(self::OPTION_LAST_DELETE_PIWIK_LOGS_INITIAL);
        if (empty($initialDelete)) {
            Option::set(self::OPTION_LAST_DELETE_PIWIK_LOGS_INITIAL, 1);
            return false;
        }

        // Make sure, log purging is allowed to run now
        $lastDelete = Option::get($lastRanOption);
        $deleteIntervalDays = $settings[$setting];
        $deleteIntervalSeconds = $this->getDeleteIntervalInSeconds($deleteIntervalDays);

        if (
            $lastDelete === false
            || $lastDelete === ''
            || ((int)$lastDelete + $deleteIntervalSeconds) <= time()
        ) {
            return true;
        } else // not time to run data purge
        {
            return false;
        }
    }

    private function getDeleteIntervalInSeconds($deleteInterval)
    {
        return (int)$deleteInterval * 24 * 60 * 60;
    }

    private static function getMaxGoalId()
    {
        return Db::fetchOne("SELECT MAX(idgoal) FROM " . Common::prefixTable('goal'));
    }

    /**
     * Returns a unique salt used for pseudonimisation of user id only
     *
     * @return string
     */
    public static function getUserIdSalt()
    {
        $salt = Option::get(self::OPTION_USERID_SALT);
        if (empty($salt)) {
            $salt = Common::getRandomString($len = 40, $alphabet = "abcdefghijklmnoprstuvwxyzABCDEFGHIJKLMNOPRSTUVWXYZ0123456789_-$");
            Option::set(self::OPTION_USERID_SALT, $salt, 1);
        }
        return $salt;
    }

    public function renderPrivacyPolicyLinks(&$out)
    {
        $settings = new SystemSettings();

        if (!$this->shouldRenderFooterLinks($settings)) {
            return;
        }

        $imprintUrl           = $settings->imprintUrl->getValue();
        $privacyPolicyUrl     = $settings->privacyPolicyUrl->getValue();
        $termsAndConditionUrl = $settings->termsAndConditionUrl->getValue();

        if (empty($imprintUrl) && empty($privacyPolicyUrl) && empty($termsAndConditionUrl)) {
            return;
        }

        $view = new View('@PrivacyManager/footerLinks.twig');
        $view->imprintUrl  = $imprintUrl;
        $view->privacyPolicyUrl  = $privacyPolicyUrl;
        $view->termsAndCondition = $termsAndConditionUrl;
        $out .= $view->render();
    }

    private function shouldRenderFooterLinks(SystemSettings $settings)
    {
        if (Piwik::isUserIsAnonymous()) {
            return true;
        }

        $module = Common::getRequestVar('module', false);
        if ($module == 'Widgetize') {
            return (bool)$settings->showInEmbeddedWidgets->getValue();
        }

        return false;
    }

    public function shouldAddTrackerFile(&$shouldAdd, $pluginName)
    {
        if ($pluginName === 'PrivacyManager') {
            $shouldAdd = self::isCookieLessTrackingForced();
        }
    }

    /**
     * Returns if cookie less tracking is forced
     */
    public static function isCookieLessTrackingForced(): bool
    {
        $config = new Config();
        return $config->forceCookielessTracking;
    }

    public static function getMaskLengthOptions(): array
    {
        return [
            [
                'key' => '1',
                'value' => Piwik::translate('PrivacyManager_AnonymizeIpMaskLength', ["1","192.168.100.xxx"]),
                'description' => '',
            ],
            [
                'key' => '2',
                'value' => Piwik::translate('PrivacyManager_AnonymizeIpMaskLength', ["2","192.168.xxx.xxx"]),
                'description' => Piwik::translate('General_Recommended'),
            ],
            [
                'key' => '3',
                'value' => Piwik::translate('PrivacyManager_AnonymizeIpMaskLength', ["3","192.xxx.xxx.xxx"]),
                'description' => '',
            ],
            [
                'key' => '4',
                'value' => Piwik::translate('PrivacyManager_AnonymizeIpMaskFully'),
                'description' => '',
            ],
        ];
    }

    public static function getUseAnonymizedIpForVisitEnrichmentOptions(): array
    {
        return [
            [
                'key' => '1',
                'value' => Piwik::translate('General_Yes'),
                'description' => Piwik::translate(
                    'PrivacyManager_UseAnonymizedIpForVisitEnrichmentYesDesc'
                ),
            ],
            [
                'key' => '0',
                'value' => Piwik::translate('General_No'),
                'description' => Piwik::translate(
                    'PrivacyManager_UseAnonymizedIpForVisitEnrichmentNoDesc'
                ),
            ],
        ];
    }

    public static function getScheduleDeletionOptions(): array
    {
        return [
            [
                'key' => '1',
                'value' => Piwik::translate('Intl_PeriodDay'),
            ],
            [
                'key' => '7',
                'value' => Piwik::translate('Intl_PeriodWeek'),
            ],
            [
                'key' => '30',
                'value' => Piwik::translate('Intl_PeriodMonth'),
            ],
        ];
    }

    /**
     * Delete site-specific anonymisation settings (option values) for a given site
     */
    public function deleteSiteSpecificAnonymisationSettings(int $idSite): void
    {
        (new Config($idSite))->removeForSite();
    }
}
