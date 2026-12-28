<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\Marketplace;

use Piwik\Container\StaticContainer;
use Piwik\Log\LoggerInterface;
use Piwik\Piwik;
use Piwik\Plugin;
use Piwik\Plugins\Marketplace\Plugins\InvalidLicenses;
use Piwik\Plugins\Marketplace\PluginTrial\DecisionNotifications;
use Piwik\Plugins\Marketplace\PluginTrial\RequestHistory;
use Piwik\Plugins\Marketplace\PluginTrial\Service as PluginTrialService;
use Piwik\Plugins\Marketplace\PluginTrial\Storage;
use Piwik\Plugins\UsersManager\Model as UsersModel;
use Piwik\Request;
use Piwik\Request\AuthenticationToken;
use Piwik\SettingsPiwik;
use Piwik\Widget\WidgetsList;

class Marketplace extends \Piwik\Plugin
{
    /**
     * @see \Piwik\Plugin::registerEvents
     */
    public function registerEvents()
    {
        return array(
            'AssetManager.getJavaScriptFiles' => 'getJsFiles',
            'AssetManager.getStylesheetFiles' => 'getStylesheetFiles',
            'Translate.getClientSideTranslationKeys' => 'getClientSideTranslationKeys',
            'Controller.CoreHome.checkForUpdates' => 'checkForUpdates',
            'Installation.defaultSettingsForm.submit' => 'warmCacheAfterInstallation',
            'CoreUpdater.update.end' => 'warmCacheAfterUpdate',
            'Controller.CoreHome.markNotificationAsRead' => 'dismissPluginTrialNotification',
            'Request.dispatch' => 'createPluginTrialNotification',
            'PluginManager.pluginActivated' => 'removePluginTrialRequest',
            'UsersManager.deleteUser' => 'anonymizePluginTrialRequests',
            'Widget.filterWidgets' => 'filterWidgets',
        );
    }

    public function isTrackerPlugin()
    {
        return true;
    }

    public function requiresInternetConnection()
    {
        return true;
    }

    /**
     * Keeps the overview lists through the flush and refreshes them in the background, so that a
     * click on "check for updates" leaves the next Marketplace page no emptier than it was.
     */
    public function checkForUpdates()
    {
        // the event is posted before the controller checks access and the token, so without this any
        // request could flush the caches and start a refresh process. The token is compared as
        // Controller::checkTokenInUrl() does, which lets a request with no token for a user with none through
        if (!Piwik::isUserHasSomeAdminAccess()) {
            return;
        }

        if (StaticContainer::get(AuthenticationToken::class)->getAuthToken() !== (string) Piwik::getCurrentUserTokenAuth()) {
            return;
        }

        $client = StaticContainer::get(Api\Client::class);
        StaticContainer::get(BackgroundWarmer::class)->keepSpawnHoldsThrough(function () use ($client) {
            $client->clearCacheEntriesExceptOverviewLists();
        });
        StaticContainer::get(InvalidLicenses::class)->clearCache();

        // not refreshed in the request: the flush also took the hold that stops repeated clicks each
        // fetching the lists. Where nothing can be spawned the kept lists stay until a visit or the
        // scheduler refreshes them
        $this->warmCacheSafely('the update check', function (BackgroundWarmer $warmer) use ($client) {
            $age = $client->getOverviewListsAge();

            if (null === $age || $age >= Api\Client::PLUGIN_LIST_REFRESH_AFTER_SECONDS) {
                $warmer->refreshNow(Api\Client::PLUGIN_LIST_REFRESH_AFTER_SECONDS);
            }
        }, StaticContainer::get(LoggerInterface::class));
    }

    /**
     * Warms the lists as the administrator leaves the installer. The hourly check would get there
     * much later: the scheduler only books a task it has never seen for its next full hour.
     */
    public function warmCacheAfterInstallation(): void
    {
        // anything thrown here would stop the installation from being marked as completed
        $this->warmCacheSafely('the installation', function (BackgroundWarmer $warmer) {
            // records this request's PHP version, which the child puts in its cache keys in place
            // of its own; no page has asked the Marketplace for anything yet to record it
            StaticContainer::get(Environment::class)->getWebPhpVersion();
            $warmer->refreshAfterInstallation();
        }, StaticContainer::get(LoggerInterface::class));
    }

    /**
     * Refills the lists soon after an update, which clears every cache and changes the cache keys
     * of a new Matomo version.
     */
    public function warmCacheAfterUpdate(): void
    {
        // the installer runs the updater too, while Matomo still keeps every cache in memory, and
        // warmCacheAfterInstallation() covers that case
        if (!SettingsPiwik::isMatomoInstalled()) {
            return;
        }

        // the logger is resolved now: by the time a shutdown function runs the container can be
        // gone, and looking it up from the catch would then throw out of the shutdown function
        $logger = StaticContainer::get(LoggerInterface::class);

        // the event fires while the updater is still in flight, and building a warmer - the
        // scheduler among it - from there has been seen to change what other plugins report: it
        // moved PrivacyManager's anonymisation settings in NoVisitTest
        $this->deferToEndOfRequest(function () use ($logger) {
            $this->warmCacheSafely('the update', function (BackgroundWarmer $warmer) {
                $warmer->refreshAfterUpdate(Api\Client::PLUGIN_LIST_REFRESH_AFTER_SECONDS);
            }, $logger);
        });
    }

    /**
     * Separated so a test can run what was deferred, which a shutdown function gives it no way to.
     */
    protected function deferToEndOfRequest(callable $callback): void
    {
        register_shutdown_function($callback);
    }

    private function warmCacheSafely(string $occasion, callable $refresh, LoggerInterface $logger): void
    {
        try {
            $refresh(StaticContainer::get(BackgroundWarmer::class));
        } catch (\Throwable $e) {
            $logger->warning(
                'Could not warm the Marketplace cache after {occasion}: {message}',
                ['occasion' => $occasion, 'message' => $e->getMessage(), 'ignoreInScreenWriter' => true]
            );
        }
    }

    public function getStylesheetFiles(&$stylesheets)
    {
        $stylesheets[] = "plugins/Marketplace/stylesheets/marketplace.less";
        $stylesheets[] = "plugins/Marketplace/stylesheets/plugin-details.less";
        $stylesheets[] = "plugins/Marketplace/stylesheets/marketplace-widget.less";
        $stylesheets[] = "plugins/Marketplace/stylesheets/rich-menu-button.less";
        $stylesheets[] = "plugins/Marketplace/vue/src/Marketplace/Marketplace.less";
        $stylesheets[] = "plugins/Marketplace/vue/src/MarketplaceHero/MarketplaceHero.less";
        $stylesheets[] = "plugins/Marketplace/vue/src/CategoryTabs/CategoryTabs.less";
        $stylesheets[] = "plugins/Marketplace/vue/src/SortMenu/SortMenu.less";
        $stylesheets[] = "plugins/Marketplace/vue/src/PluginCard/PluginCard.less";
        $stylesheets[] = "plugins/Marketplace/vue/src/PluginCard/PluginCardSkeleton.less";
        $stylesheets[] = "plugins/Marketplace/vue/src/PluginGrid/PluginGrid.less";
        $stylesheets[] = "plugins/Marketplace/vue/src/PluginGrid/EmptyState.less";
        $stylesheets[] = "plugins/Marketplace/vue/src/PluginSection/PluginSection.less";
        $stylesheets[] = "plugins/Marketplace/vue/src/PluginList/CTAStatus.less";
        $stylesheets[] = "plugins/Marketplace/vue/src/MarketplaceButton/MarketplaceButton.less";
        $stylesheets[] = "plugins/Marketplace/vue/src/PluginDetails/PluginDetails.less";
        $stylesheets[] = "plugins/Marketplace/vue/src/PluginDetails/PluginDetailsSkeleton.less";
        $stylesheets[] = "plugins/Marketplace/vue/src/PluginDetails/ShopPricing.less";
        $stylesheets[] = "plugins/Marketplace/vue/src/SortableHeader/SortableHeader.less";
        $stylesheets[] = "plugins/Marketplace/vue/src/ManageRequests/ManageRequests.less";
        $stylesheets[] = "plugins/Marketplace/vue/src/ManageRequestsSuperUser/ManageRequestsSuperUser.less";
        $stylesheets[] = "plugins/Marketplace/vue/src/PluginRequestModal/PluginRequestModal.less";
    }

    public function getJsFiles(&$jsFiles)
    {
        $jsFiles[] = "node_modules/iframe-resizer/js/iframeResizer.min.js";
    }

    public function getClientSideTranslationKeys(&$translationKeys)
    {
        $translationKeys[] = 'CorePluginsAdmin_Activate';
        $translationKeys[] = 'CorePluginsAdmin_Changelog';
        $translationKeys[] = 'CorePluginsAdmin_Deactivate';
        $translationKeys[] = 'CorePluginsAdmin_MissingRequirementsNotice';
        $translationKeys[] = 'CorePluginsAdmin_MissingRequirementsNotYetCompatibleNotice';
        $translationKeys[] = 'CorePluginsAdmin_PluginsExtendPiwik';
        $translationKeys[] = 'CorePluginsAdmin_Status';
        $translationKeys[] = 'CorePluginsAdmin_Theme';
        $translationKeys[] = 'CorePluginsAdmin_Themes';
        $translationKeys[] = 'CorePluginsAdmin_ThemesDescription';
        $translationKeys[] = 'CorePluginsAdmin_ViewAllMarketplacePlugins';
        $translationKeys[] = 'CoreUpdater_UpdateTitle';
        $translationKeys[] = 'General_Details';
        $translationKeys[] = 'General_Documentation';
        $translationKeys[] = 'General_Faq';
        $translationKeys[] = 'General_Download';
        $translationKeys[] = 'General_Downloads';
        $translationKeys[] = 'General_ErrorRequest';
        $translationKeys[] = 'General_Help';
        $translationKeys[] = 'General_Installed';
        $translationKeys[] = 'General_MoreDetails';
        $translationKeys[] = 'Mobile_NavigationBack';
        $translationKeys[] = 'General_Ok';
        $translationKeys[] = 'General_Plugin';
        $translationKeys[] = 'General_Plugins';
        $translationKeys[] = 'General_Source';
        $translationKeys[] = 'Login_ConfirmPasswordToContinue';
        $translationKeys[] = 'Marketplace_ActionInstall';
        $translationKeys[] = 'Marketplace_ActivateLicenseKey';
        $translationKeys[] = 'Marketplace_AllowedUploadFormats';
        $translationKeys[] = 'Marketplace_BackToMarketplace';
        $translationKeys[] = 'Marketplace_BestSelling';
        $translationKeys[] = 'Marketplace_BrowseMarketplace';
        $translationKeys[] = 'Marketplace_BundleUpToXUsers';
        $translationKeys[] = 'Marketplace_Bundles';
        $translationKeys[] = 'Marketplace_ByAuthor';
        $translationKeys[] = 'Marketplace_CannotUpdate';
        $translationKeys[] = 'Marketplace_CannotInstall';
        $translationKeys[] = 'Marketplace_Categories';
        $translationKeys[] = 'Marketplace_CategoryCustomisation';
        $translationKeys[] = 'Marketplace_CategoryDatabase';
        $translationKeys[] = 'Marketplace_CategoryDevelopment';
        $translationKeys[] = 'Marketplace_CategoryEcommerce';
        $translationKeys[] = 'Marketplace_CategoryInsights';
        $translationKeys[] = 'Marketplace_CategoryIntegration';
        $translationKeys[] = 'Marketplace_CategoryMatomo';
        $translationKeys[] = 'Marketplace_CategoryOther';
        $translationKeys[] = 'Marketplace_CategorySecurity';
        $translationKeys[] = 'Marketplace_CreateAccountErrorAPI';
        $translationKeys[] = 'Marketplace_CreateAccountErrorLicenseExists';
        $translationKeys[] = 'Marketplace_ConfirmRemoveLicense';
        $translationKeys[] = 'Marketplace_CurrentNumPiwikUsers';
        $translationKeys[] = 'Marketplace_Exceeded';
        $translationKeys[] = 'Marketplace_InstallAllPurchasedPlugins';
        $translationKeys[] = 'Marketplace_InstallAllPurchasedPluginsAction';
        $translationKeys[] = 'Marketplace_InstallPurchasedPlugins';
        $translationKeys[] = 'Marketplace_InstallThesePlugins';
        $translationKeys[] = 'Marketplace_IntroShort';
        $translationKeys[] = 'Marketplace_LicenseExceeded';
        $translationKeys[] = 'Marketplace_LicenseExceededPossibleCause';
        $translationKeys[] = 'Marketplace_LicenseKey';
        $translationKeys[] = 'Marketplace_LicenseKeyActivatedSuccess';
        $translationKeys[] = 'Marketplace_LicenseKeyDeletedSuccess';
        $translationKeys[] = 'Marketplace_LicenseKeyIsValidShort';
        $translationKeys[] = 'Marketplace_LicenseMissing';
        $translationKeys[] = 'Marketplace_LicenseRenewsNextPaymentDate';
        $translationKeys[] = 'Marketplace_ManageLicenseKeyIntro';
        $translationKeys[] = 'Marketplace_Marketplace';
        $translationKeys[] = 'Marketplace_MatomoMarketplace';
        $translationKeys[] = 'Marketplace_NoPluginsFound';
        $translationKeys[] = 'Marketplace_NoSubscriptionsFound';
        $translationKeys[] = 'Marketplace_NoValidSubscriptionNoUpdates';
        $translationKeys[] = 'Marketplace_NoticeRemoveMarketplaceFromReportingMenu';
        $translationKeys[] = 'Marketplace_OverviewPluginSubscriptions';
        $translationKeys[] = 'Marketplace_OverviewPluginSubscriptionsAllDetails';
        $translationKeys[] = 'Marketplace_OverviewPluginSubscriptionsMissingInfo';
        $translationKeys[] = 'Marketplace_OverviewPluginSubscriptionsMissingLicenseMessage';
        $translationKeys[] = 'Marketplace_PluginSubscriptionsList';
        $translationKeys[] = 'Marketplace_PluginUploadDisabled';
        $translationKeys[] = 'Marketplace_RemoveLicenseKey';
        $translationKeys[] = 'Marketplace_RequestTrial';
        $translationKeys[] = 'Marketplace_RequestInstall';
        $translationKeys[] = 'Marketplace_InstallRequested';
        $translationKeys[] = 'Marketplace_TrialApproved';
        $translationKeys[] = 'Marketplace_InstallApproved';
        $translationKeys[] = 'Marketplace_TrialDeclined';
        $translationKeys[] = 'Marketplace_InstallDeclined';
        $translationKeys[] = 'Marketplace_TrialEnded';
        $translationKeys[] = 'Marketplace_ViewRequest';
        $translationKeys[] = 'Marketplace_RequestTrialTitle';
        $translationKeys[] = 'Marketplace_RequestInstallTitle';
        $translationKeys[] = 'Marketplace_RequestTrialIntro';
        $translationKeys[] = 'Marketplace_RequestInstallIntro';
        $translationKeys[] = 'Marketplace_RequestMessageLabel';
        $translationKeys[] = 'Marketplace_RequestMessagePlaceholder';
        $translationKeys[] = 'Marketplace_SendRequest';
        $translationKeys[] = 'Marketplace_PluginRequestSent';
        $translationKeys[] = 'Marketplace_PluginRequestSendFailed';
        $translationKeys[] = 'Marketplace_PluginRequestNoteTooLong';
        $translationKeys[] = 'Marketplace_ManageRequests';
        $translationKeys[] = 'Marketplace_ManageRequestsIntro';
        $translationKeys[] = 'Marketplace_ManageRequestsSuperUserIntro';
        $translationKeys[] = 'Marketplace_RequestedOn';
        $translationKeys[] = 'Marketplace_YourNote';
        $translationKeys[] = 'Marketplace_SuperUserNote';
        $translationKeys[] = 'Marketplace_RequestStatusPending';
        $translationKeys[] = 'Marketplace_RequestStatusApproved';
        $translationKeys[] = 'Marketplace_RequestStatusDeclined';
        $translationKeys[] = 'Marketplace_NoPluginRequestsYet';
        $translationKeys[] = 'Marketplace_NoPluginRequestsYetHelp';
        $translationKeys[] = 'Marketplace_PendingRequestsTab';
        $translationKeys[] = 'Marketplace_Requests';
        $translationKeys[] = 'Marketplace_LastRequested';
        $translationKeys[] = 'Marketplace_PriceFrom';
        $translationKeys[] = 'Marketplace_ShowPluginRequesters';
        $translationKeys[] = 'Marketplace_RequestedBy';
        $translationKeys[] = 'Marketplace_Decision';
        $translationKeys[] = 'Marketplace_DecidedBy';
        $translationKeys[] = 'Marketplace_Decline';
        $translationKeys[] = 'Marketplace_StartTrial30Days';
        $translationKeys[] = 'Marketplace_ApproveAndInstall';
        $translationKeys[] = 'Marketplace_InstallAllFree';
        $translationKeys[] = 'Marketplace_ContactSales';
        $translationKeys[] = 'Marketplace_PaidPluginRequestsApproveHint';
        $translationKeys[] = 'Marketplace_ShopUserLimitExceeded';
        $translationKeys[] = 'Marketplace_PendingRequestsEmpty';
        $translationKeys[] = 'Marketplace_NoPluginRequestDecisions';
        $translationKeys[] = 'Marketplace_DeclineRequestTitle';
        $translationKeys[] = 'Marketplace_DeclineRequestTextOne';
        $translationKeys[] = 'Marketplace_DeclineRequestTextMany';
        $translationKeys[] = 'Marketplace_MessageToRequesters';
        $translationKeys[] = 'Marketplace_MessageToRequestersPlaceholder';
        $translationKeys[] = 'Marketplace_DeclineRequest';
        $translationKeys[] = 'Marketplace_DeclineRequestNoResponse';
        $translationKeys[] = 'Marketplace_RequestDeclinedOne';
        $translationKeys[] = 'Marketplace_PluginRequestAlreadyDecided';
        $translationKeys[] = 'Marketplace_NoPendingPluginRequests';
        $translationKeys[] = 'Marketplace_PluginAlreadyActiveRequestsApproved';
        $translationKeys[] = 'Marketplace_RequestDeclinedMany';
        $translationKeys[] = 'CorePluginsAdmin_History';
        $translationKeys[] = 'General_Action';
        $translationKeys[] = 'General_Price';
        $translationKeys[] = 'General_Note';
        $translationKeys[] = 'General_Date';
        $translationKeys[] = 'General_Cancel';
        $translationKeys[] = 'General_Next';
        $translationKeys[] = 'General_Previous';
        $translationKeys[] = 'General_Pagination';
        $translationKeys[] = 'General_Unknown';
        $translationKeys[] = 'Marketplace_ResetFilters';
        $translationKeys[] = 'Marketplace_OneResultFoundFor';
        $translationKeys[] = 'Marketplace_ResultsFoundFor';
        $translationKeys[] = 'Marketplace_RichMenuIntro';
        $translationKeys[] = 'Marketplace_SortBy';
        $translationKeys[] = 'Marketplace_SortByAlpha';
        $translationKeys[] = 'Marketplace_SortByLastUpdated';
        $translationKeys[] = 'Marketplace_SortByNewest';
        $translationKeys[] = 'Marketplace_SpecialOffer';
        $translationKeys[] = 'Marketplace_StartFreeTrial';
        $translationKeys[] = 'Marketplace_SubscriptionEndDate';
        $translationKeys[] = 'Marketplace_SubscriptionExpiresSoon';
        $translationKeys[] = 'Marketplace_SubscriptionInvalid';
        $translationKeys[] = 'Marketplace_SubscriptionNextPaymentDate';
        $translationKeys[] = 'Marketplace_SubscriptionStartDate';
        $translationKeys[] = 'Marketplace_SubscriptionType';
        $translationKeys[] = 'Marketplace_SupportMatomoThankYou';
        $translationKeys[] = 'Marketplace_TeaserExtendPiwikByUpload';
        $translationKeys[] = 'Marketplace_TrialHints';
        $translationKeys[] = 'Marketplace_TrialRequested';
        $translationKeys[] = 'Marketplace_TrialStartErrorSupport';
        $translationKeys[] = 'Marketplace_TrialStartErrorTitle';
        $translationKeys[] = 'Marketplace_TrialStartInProgressText';
        $translationKeys[] = 'Marketplace_TrialStartInProgressTitle';
        $translationKeys[] = 'Marketplace_TrialStartNoLicenseAddHere';
        $translationKeys[] = 'Marketplace_TrialStartNoLicenseCreateAccount';
        $translationKeys[] = 'Marketplace_TrialStartNoLicenseLegalHint';
        $translationKeys[] = 'Marketplace_TrialStartNoLicenseText';
        $translationKeys[] = 'Marketplace_TrialStartNoLicenseTitle';
        $translationKeys[] = 'Marketplace_UpdatedOn';
        $translationKeys[] = 'Marketplace_UpgradeSubscription';
        $translationKeys[] = 'Marketplace_UploadZipFile';
        $translationKeys[] = 'Marketplace_ViewSubscriptions';
        $translationKeys[] = 'Marketplace_AddToCart';
        $translationKeys[] = 'Marketplace_AutoUpdateDisabledWarning';
        $translationKeys[] = 'Marketplace_ClickToCompletePurchase';
        $translationKeys[] = 'Marketplace_Developer';
        $translationKeys[] = 'Marketplace_Featured';
        $translationKeys[] = 'Marketplace_FeaturedPlugin';
        $translationKeys[] = 'Marketplace_Home';
        $translationKeys[] = 'Marketplace_LastUpdated';
        $translationKeys[] = 'Marketplace_License';
        $translationKeys[] = 'Marketplace_MultiServerEnvironmentWarning';
        $translationKeys[] = 'Marketplace_Free';
        $translationKeys[] = 'Marketplace_NumDownloads';
        $translationKeys[] = 'Marketplace_NumDownloadsLatestVersion';
        $translationKeys[] = 'Marketplace_NumReviews';
        $translationKeys[] = 'Marketplace_PluginKeywords';
        $translationKeys[] = 'Marketplace_PluginLicenseExceededDescription';
        $translationKeys[] = 'Marketplace_PluginLicenseMissingDescription';
        $translationKeys[] = 'Marketplace_PluginDetailsNotAvailable';
        $translationKeys[] = 'Marketplace_PluginsNotAvailable';
        $translationKeys[] = 'Marketplace_PluginWebsite';
        $translationKeys[] = 'Marketplace_Reviews';
        $translationKeys[] = 'Marketplace_Screenshots';
        $translationKeys[] = 'Marketplace_SearchPlaceholder';
        $translationKeys[] = 'Marketplace_SearchPlaceholderWithCount';
        $translationKeys[] = 'Marketplace_SeeAll';
        $translationKeys[] = 'Marketplace_SeeAllInCategory';
        $translationKeys[] = 'Marketplace_ShowAllPlugins';
        $translationKeys[] = 'Marketplace_ShownPriceIsExclTax';
        $translationKeys[] = 'CorePluginsAdmin_Version';
        $translationKeys[] = 'CorePluginsAdmin_Websites';
        $translationKeys[] = 'Marketplace_PluginLicenseStatusPending';
        $translationKeys[] = 'Marketplace_PluginLicenseStatusCancelled';
        $translationKeys[] = 'Marketplace_PluginDownloadLinkMissingPremium';
        $translationKeys[] = 'Marketplace_PluginDownloadLinkMissingFree';
        $translationKeys[] = 'Marketplace_PluginDownloadLinkMissingDescription';
        $translationKeys[] = 'Marketplace_PayAnnually';
        $translationKeys[] = 'Marketplace_PayMonthly';
        $translationKeys[] = 'Marketplace_XMonthsFree';
        $translationKeys[] = 'Marketplace_OneMonthFree';
        $translationKeys[] = 'Marketplace_OneReview';
        $translationKeys[] = 'Marketplace_BillingPeriod';
        $translationKeys[] = 'Marketplace_PerMonthWithCurrency';
        $translationKeys[] = 'Marketplace_PerYearWithCurrency';
        $translationKeys[] = 'Marketplace_PricePerMonth';
        $translationKeys[] = 'Marketplace_PricePerYear';
        $translationKeys[] = 'Marketplace_BilledAnnually';
        $translationKeys[] = 'Marketplace_BilledAnnuallyWithSavings';
        $translationKeys[] = 'Marketplace_BilledMonthly';
        $translationKeys[] = 'Marketplace_BilledMonthlyWithSavings';
        $translationKeys[] = 'SitesManager_Currency';
        $translationKeys[] = 'Marketplace_AboutThisPlugin';
        $translationKeys[] = 'Marketplace_SwitchToCurrency';
        $translationKeys[] = 'Marketplace_SelectUsers';
        $translationKeys[] = 'Marketplace_UnlimitedWebsites';
        $translationKeys[] = 'Marketplace_StartFree30DayTrial';
        $translationKeys[] = 'Marketplace_OpenSourceLicense';
        $translationKeys[] = 'Marketplace_Requires';
        $translationKeys[] = 'Marketplace_RequiresMatomoVersion';
    }

    /**
     * @param WidgetsList $list
     */
    public function filterWidgets($list)
    {
        if (!SettingsPiwik::isInternetEnabled()) {
            $list->remove('Marketplace_Marketplace');
        }
    }

    public function dismissPluginTrialNotification(): void
    {
        try {
            $notificationId = Request::fromRequest()->getStringParameter('notificationId');

            StaticContainer::get(PluginTrialService::class)->dismissNotification($notificationId);
        } catch (\Exception $e) {
            // ignore any type of error
        }
    }

    public function createPluginTrialNotification(): void
    {
        try {
            StaticContainer::get(PluginTrialService::class)->createNotificationsIfNeeded();
        } catch (\Exception $e) {
            // ignore any type of error
        }
    }

    public function removePluginTrialRequest(string $pluginName): void
    {
        try {
            StaticContainer::get(PluginTrialService::class)->cancelRequest($pluginName);
        } catch (\Throwable $e) {
            // activating the plugin must still succeed
            StaticContainer::get(LoggerInterface::class)->warning(
                'Could not remove the requests for plugin {plugin}: {exception}',
                ['plugin' => $pluginName, 'exception' => $e]
            );
        }
    }

    public function anonymizePluginTrialRequests(string $userLogin): void
    {
        // each step catches its own failure, so one cannot skip the others, nor the UsersManager.deleteUser observers after this one
        $this->runTrialRequestCleanup(function () use ($userLogin) {
            StaticContainer::get(RequestHistory::class)->anonymizeLogin($userLogin);
        });
        $this->runTrialRequestCleanup(function () use ($userLogin) {
            DecisionNotifications::forgetLogin($userLogin);
        });
        $this->runTrialRequestCleanup(function () use ($userLogin) {
            foreach (Storage::getPluginsInStorage() as $pluginName) {
                $this->runTrialRequestCleanup(function () use ($userLogin, $pluginName) {
                    (new Storage($pluginName))->anonymizeLogin($userLogin);
                });
            }
        });
    }

    /**
     * Catches up on users deleted while Marketplace was deactivated, when UsersManager.deleteUser had no observer here.
     */
    public function activate()
    {
        $deletedLogins = [];
        $this->runTrialRequestCleanup(function () use (&$deletedLogins) {
            $deletedLogins = StaticContainer::get(RequestHistory::class)->getDeletedLogins();
        });
        $this->runTrialRequestCleanup(function () use (&$deletedLogins) {
            $usersModel = new UsersModel();
            foreach (Storage::getPluginsInStorage() as $pluginName) {
                foreach ((new Storage($pluginName))->getLogins() as $login) {
                    if (!$usersModel->userExists($login)) {
                        $deletedLogins[] = $login;
                    }
                }
            }
        });

        foreach (array_unique($deletedLogins) as $login) {
            $this->anonymizePluginTrialRequests($login);
        }
    }

    private function runTrialRequestCleanup(callable $cleanup): void
    {
        try {
            $cleanup();
        } catch (\Throwable $e) {
            StaticContainer::get(LoggerInterface::class)->error(
                'Could not anonymise a deleted user in plugin trial requests',
                ['exception' => $e]
            );
        }
    }

    public static function isMarketplaceEnabled()
    {
        return self::getPluginManager()->isPluginActivated('Marketplace');
    }

    /**
     * @return Plugin\Manager
     */
    private static function getPluginManager()
    {
        return Plugin\Manager::getInstance();
    }
}
