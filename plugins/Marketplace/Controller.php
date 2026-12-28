<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\Marketplace;

use Exception;
use Piwik\Common;
use Piwik\Config\GeneralConfig;
use Piwik\API\Request as ApiRequest;
use Piwik\Container\StaticContainer;
use Piwik\Exception\NoPrivilegesException;
use Piwik\Exception\PluginNotFoundException;
use Piwik\Http\BadRequestException;
use Piwik\Http\JsonResponse;
use Piwik\Date;
use Piwik\Filesystem;
use Piwik\Log;
use Piwik\Nonce;
use Piwik\Notification;
use Piwik\Piwik;
use Piwik\Plugin;
use Piwik\Plugins\CorePluginsAdmin\Controller as PluginsController;
use Piwik\Plugins\CorePluginsAdmin\CorePluginsAdmin;
use Piwik\Plugins\CorePluginsAdmin\PluginInstaller;
use Piwik\Plugins\CorePluginsAdmin\PluginInstallResults;
use Piwik\Plugins\Login\PasswordVerifier;
use Piwik\Plugins\Marketplace\Api\Service\Exception as ServiceException;
use Piwik\Plugins\Marketplace\Input\PluginName;
use Piwik\Plugins\Marketplace\Input\PurchaseType;
use Piwik\Plugins\Marketplace\Input\Sort;
use Piwik\Plugins\Marketplace\Plugins\InvalidLicenses;
use Piwik\Plugins\Marketplace\PluginTrial\DecisionNotifications;
use Piwik\Plugins\Marketplace\PluginTrial\RequestHistory;
use Piwik\Plugins\Marketplace\PluginTrial\RequestsNotification;
use Piwik\Plugins\Marketplace\PluginTrial\Service as PluginTrialService;
use Piwik\Plugins\Marketplace\PluginTrial\Storage;
use Piwik\Plugins\Marketplace\PluginTrial\UnsubscribeToken;
use Piwik\ProxyHttp;
use Piwik\Request;
use Piwik\SettingsPiwik;
use Piwik\SettingsServer;
use Piwik\Settings\Storage\UserScopedSettingsAccessManager;
use Piwik\Url;
use Piwik\View;

class Controller extends \Piwik\Plugin\ControllerAdmin
{
    public const UPDATE_NONCE = 'Marketplace.updatePlugin';
    public const INSTALL_NONCE = 'Marketplace.installPlugin';
    public const DOWNLOAD_NONCE_PREFIX = 'Marketplace.downloadPlugin.';
    public const UNSUBSCRIBE_TRIAL_REQUEST_EMAILS_NONCE = 'Marketplace.unsubscribeTrialRequestEmails';
    public const INSTALL_REQUESTED_NONCE = 'Marketplace.installRequestedPlugins';

    private const FAILURE_SUMMARY_NOTIFICATION_ID = 'Marketplace_PluginsCouldNotBeUpdated';

    private const REQUESTED_PLUGIN_ACTIVATED = 'activated';
    private const REQUESTED_PLUGIN_DEFERRED = 'deferred';
    private const REQUESTED_PLUGIN_FAILED = 'failed';
    private const REQUESTED_PLUGIN_SKIPPED = 'skipped';

    private LicenseKey $licenseKey;
    private Plugins $plugins;

    private Api\Client $marketplaceApi;

    private Consumer $consumer;

    private PluginInstaller $pluginInstaller;

    /**
     * @var Plugin\Manager
     */
    private $pluginManager;

    private Environment $environment;

    private PasswordVerifier $passwordVerify;

    private InvalidLicenses $expired;

    /**
     * @var array<int, array<string, mixed>>|null
     */
    private $paidPlugins;

    public function __construct(
        LicenseKey $licenseKey,
        Plugins $plugins,
        Api\Client $marketplaceApi,
        Consumer $consumer,
        PluginInstaller $pluginInstaller,
        Environment $environment,
        PasswordVerifier $passwordVerify,
        InvalidLicenses $expired
    ) {
        $this->licenseKey = $licenseKey;
        $this->plugins = $plugins;
        $this->marketplaceApi = $marketplaceApi;
        $this->consumer = $consumer;
        $this->pluginInstaller = $pluginInstaller;
        $this->pluginManager = Plugin\Manager::getInstance();
        $this->environment = $environment;
        $this->passwordVerify = $passwordVerify;
        $this->expired = $expired;
        $this->paidPlugins = null;

        parent::__construct();
    }

    public function subscriptionOverview()
    {
        Piwik::checkUserHasSuperUserAccess();

        // we want to make sure to fetch the latest results, eg in case user has purchased a subscription meanwhile
        // this is also like a self-repair to clear the caches :)
        $this->marketplaceApi->clearAllCacheEntries();
        $this->consumer->clearCache();
        $this->expired->clearCache();
        // invalidate cache for plugin/manager
        Plugin\Manager::getLicenseCache()->flushAll();

        $hasLicenseKey = $this->licenseKey->has();

        $consumer = $this->consumer->getConsumer();

        $subscriptions = array();
        $loginUrl = '';

        if (!empty($consumer['loginUrl'])) {
            $loginUrl = $consumer['loginUrl'];
        }

        if (!empty($consumer['licenses'])) {
            foreach ($consumer['licenses'] as $subscription) {
                $subscription['start'] = $this->getPrettyLongDate($subscription['startDate']);
                $subscription['end'] = $this->getPrettyLongDate($subscription['endDate']);
                $subscription['nextPayment'] = $this->getPrettyLongDate($subscription['nextPaymentDate']);
                $subscriptions[] = $subscription;
            }
        }

        return $this->renderTemplate('@Marketplace/subscription-overview', array(
            'hasLicenseKey' => $hasLicenseKey,
            'subscriptions' => $subscriptions,
            'loginUrl' => $loginUrl,
            'numUsers' => $this->environment->getNumUsers(),
        ));
    }


    public function manageLicenseKey()
    {
        Piwik::checkUserHasSuperUserAccess();

        return $this->renderTemplate('@Marketplace/manageLicenseKey', array(
            'hasValidLicenseKey' => $this->licenseKey->has() && $this->consumer->isValidConsumer(),
        ));
    }

    /**
     * Lists the plugins the current user requested, and what became of each request. A superuser gets the pending
     * requests of all users to decide on, and the decisions made so far.
     */
    public function manageRequests(): string
    {
        Piwik::checkUserIsNotAnonymous();
        $this->getPluginTrialService()->checkIsEnabled();

        if (Piwik::hasUserSuperUserAccess()) {
            return $this->renderManageRequests('@Marketplace/manageRequestsSuperUser', [
                'pendingRequests' => $this->getPendingPluginRequests(),
                'history' => $this->getFormattedPluginRequestHistory(),
                'installRequestedNonce' => Nonce::getNonce(static::INSTALL_REQUESTED_NONCE),
                'numUsers' => $this->environment->getNumUsers(),
                'shopUserLimit' => API::SHOP_USER_LIMIT,
            ]);
        }

        $requests = ApiRequest::processRequest('Marketplace.getMyPluginRequests', [], []);
        foreach ($requests as &$request) {
            $request['requestedAtPretty'] = $this->getIsoDate($request['requestedAt']);
        }

        return $this->renderManageRequests('@Marketplace/manageRequests', [
            'requests' => $requests,
        ]);
    }

    private function renderManageRequests(string $template, array $variables): string
    {
        $view = new View($template);
        $this->setBasicVariablesViewAs($view, 'admin');
        // filtered only once core has raised its own page notices into the view: the notices of new requests and of
        // decisions tell what this page shows, so they are left out here without being dismissed
        $view->notifications = array_filter(
            $view->notifications,
            fn ($id) => !RequestsNotification::isOwnId((string) $id) && !DecisionNotifications::isOwnId((string) $id),
            ARRAY_FILTER_USE_KEY
        );
        foreach ($variables as $key => $value) {
            $view->$key = $value;
        }
        // as renderTemplateAs() does
        if (isset($view->siteName)) {
            $view->siteNameDecoded = Common::unsanitizeInputValue($view->siteName);
        }

        return $view->render();
    }

    /**
     * Returns every decision on plugin requests, to refresh the History tab of a superuser's Manage Requests page
     */
    #[JsonResponse]
    public function getPluginRequestHistory(): string
    {
        Piwik::checkUserHasSuperUserAccess();
        $this->getPluginTrialService()->checkIsEnabled();

        return json_encode($this->getFormattedPluginRequestHistory());
    }

    /**
     * @return list<array<string, mixed>> the rows of API::getPendingPluginRequests(), with their dates formatted
     */
    private function getPendingPluginRequests(): array
    {
        $plugins = ApiRequest::processRequest('Marketplace.getPendingPluginRequests', [], []);
        foreach ($plugins as &$plugin) {
            $plugin['lastRequestedAtPretty'] = $this->getIsoDate($plugin['lastRequestedAt']);
            foreach ($plugin['requesters'] as &$requester) {
                $requester['requestedAtPretty'] = $this->getIsoDate($requester['requestedAt']);
            }
        }

        return $plugins;
    }

    /**
     * @return list<array<string, mixed>> the rows of API::getPluginRequestHistory(), with their dates formatted
     */
    private function getFormattedPluginRequestHistory(): array
    {
        $decisions = ApiRequest::processRequest('Marketplace.getPluginRequestHistory', [], []);
        foreach ($decisions as &$decision) {
            $decision['decidedAtPretty'] = $this->getIsoDate($decision['decidedAt']);
        }

        return $decisions;
    }

    /**
     * Returns the current user's request of each plugin, or null while users cannot request plugins
     *
     * @return array<string, array{request_type: string, decision: string|null, ...}>|null keyed by plugin name: the
     *         rows of RequestHistory::getRequestsOfLogin(), or before the update only these two keys
     */
    private function getPluginRequestsOfCurrentUser(): ?array
    {
        if (Piwik::hasUserSuperUserAccess() || !$this->getPluginTrialService()->isEnabled()) {
            return null;
        }

        $history = StaticContainer::get(RequestHistory::class);
        $requests = array_column($history->getRequestsOfLogin(Piwik::getCurrentUserLogin()), null, 'plugin_name');
        if ($requests !== [] || $history->getLastDecisionId() !== null) {
            return $requests;
        }

        // until the 6.2.0-b1 update the history cannot be read with its decisions: a pending request is in the plugin's
        // option, and an earlier one only in the history's plugin names, as a trial, the only type there was. Neither records a
        // decision, so until the update runs a request that was already decided is shown as pending
        foreach (Storage::getAllInStorage() as $pluginName => $storage) {
            if ($storage->wasRequestedByCurrentUser()) {
                $requests[$pluginName] = ['request_type' => $storage->getRequestType(), 'decision' => null];
            }
        }

        foreach ($history->getRequestedPlugins(Piwik::getCurrentUserLogin()) ?? [] as $pluginName) {
            $requests[$pluginName] ??= ['request_type' => RequestHistory::REQUEST_TYPE_TRIAL, 'decision' => null];
        }

        return $requests;
    }

    private function getPluginTrialService(): PluginTrialService
    {
        return StaticContainer::get(PluginTrialService::class);
    }

    #[JsonResponse]
    public function getPaidPluginsToInstallAtOnceParams(): string
    {
        Piwik::checkUserHasSuperUserAccess();

        if (!$this->isInstallAllPaidPluginsVisible()) {
            return json_encode([]);
        }

        return json_encode([
            'paidPluginsToInstallAtOnce' => $this->getAllPaidPluginsToInstallAtOnce(),
            'installAllPluginsNonce' => Nonce::getNonce(self::INSTALL_NONCE),
        ], JSON_HEX_APOS);
    }

    private function getPrettyLongDate($date)
    {
        if (empty($date)) {
            return '';
        }

        return Date::factory($date)->getLocalized(Date::DATE_FORMAT_LONG);
    }

    private function getIsoDate(?string $date): string
    {
        if (empty($date)) {
            return '';
        }

        return Date::factory($date)->toString();
    }

    public function pluginDetails()
    {
        $view = $this->configureViewAndCheckPermission('@Marketplace/plugin-details');

        $pluginName = new PluginName();
        $pluginName = $pluginName->getPluginName();

        $activeTab  = Common::getRequestVar('activeTab', '', 'string');
        if ('changelog' !== $activeTab) {
            $activeTab = '';
        }

        try {
            $plugin = $this->plugins->getPluginInfo($pluginName);

            if (empty($plugin['name'])) {
                throw new Exception('Plugin does not exist');
            }
        } catch (Exception $e) {
            $plugin = null;
            $view->errorMessage = $e->getMessage();
        }

        $view->plugin       = $plugin;
        $view->isSuperUser  = Piwik::hasUserSuperUserAccess();
        $view->installNonce = Nonce::getNonce(static::INSTALL_NONCE);
        $view->updateNonce  = Nonce::getNonce(static::UPDATE_NONCE);
        $view->activeTab    = $activeTab;
        $view->isAutoUpdatePossible = SettingsPiwik::isAutoUpdatePossible();
        $view->isAutoUpdateEnabled = SettingsPiwik::isAutoUpdateEnabled();

        return $view->render();
    }

    public function download()
    {
        Piwik::checkUserHasSuperUserAccess();

        $this->dieIfPluginsAdminIsDisabled();

        $pluginName = new PluginName();
        $pluginName = $pluginName->getPluginName();

        Nonce::checkNonce(static::DOWNLOAD_NONCE_PREFIX . $pluginName);

        $filename = $pluginName . '.zip';

        try {
            $pathToPlugin = $this->marketplaceApi->download($pluginName);
            ProxyHttp::serverStaticFile($pathToPlugin, 'application/zip', $expire = 0, $start = false, $end = false, $filename);
        } catch (Exception $e) {
            Common::sendResponseCode(500);
            Log::warning('Could not download file . ' . $e->getMessage());
        }

        if (!empty($pathToPlugin)) {
            Filesystem::deleteFileIfExists($pathToPlugin);
        }
    }

    private function getPaidPluginsToInstallAtOnceData(array $paidPlugins): array
    {
        $paidPluginsToInstallAtOnce = [];
        if (SettingsPiwik::isAutoUpdatePossible()) {
            foreach ($paidPlugins as $paidPlugin) {
                if (
                    $this->canPluginBeInstalled($paidPlugin)
                    || ($this->pluginManager->isPluginInstalled($paidPlugin['name'], true)
                        && !$this->pluginManager->isPluginActivated($paidPlugin['name']))
                ) {
                    $paidPluginsToInstallAtOnce[] = $paidPlugin['displayName'];
                }
            }
        }

        return $paidPluginsToInstallAtOnce;
    }

    public function overview()
    {
        $view = $this->configureViewAndCheckPermission('@Marketplace/overview');

        $view->isValidConsumer = $this->consumer->isValidConsumer();
        $view->defaultSort = Sort::DEFAULT_SORT;
        $view->installNonce = Nonce::getNonce(static::INSTALL_NONCE);
        $view->updateNonce = Nonce::getNonce(static::UPDATE_NONCE);
        $view->deactivateNonce = Nonce::getNonce(PluginsController::DEACTIVATE_NONCE);
        $view->activateNonce = Nonce::getNonce(PluginsController::ACTIVATE_NONCE);
        $view->currentUserEmail = Piwik::getCurrentUserEmail();
        $view->isSuperUser = Piwik::hasUserSuperUserAccess();
        $view->isPluginsAdminEnabled = CorePluginsAdmin::isPluginsAdminEnabled();
        $view->isAutoUpdatePossible = SettingsPiwik::isAutoUpdatePossible();
        $view->isAutoUpdateEnabled = SettingsPiwik::isAutoUpdateEnabled();
        $view->isPluginUploadEnabled = CorePluginsAdmin::isPluginUploadEnabled();
        $view->uploadLimit = SettingsServer::getPostMaxUploadSize();
        $view->inReportingMenu = (bool) Common::getRequestVar('embed', 0, 'int');
        $view->numUsers = $this->environment->getNumUsers();
        $view->arePluginRequestsActive = !$view->isSuperUser && $this->getPluginTrialService()->isEnabled();

        return $view->render();
    }

    #[JsonResponse]
    public function updateOverview(): string
    {
        Piwik::checkUserIsNotAnonymous();

        $updateData = [
            'isValidConsumer' => $this->consumer->isValidConsumer(),
        ];

        return json_encode($updateData);
    }

    #[JsonResponse]
    public function searchPlugins(): string
    {
        Piwik::checkUserIsNotAnonymous();

        $request = Request::fromRequest();

        $query = $request->getStringParameter('query', '');
        $themesOnly = $request->getBoolParameter('themesOnly', false);
        $purchaseType = $request->getStringParameter('purchaseType', '');
        $sort = $request->getStringParameter('sort', '');

        $purchaseType = (new PurchaseType())->getPurchaseType($purchaseType);
        $sort = (new Sort())->getSort($sort);

        // the overview's Vue app is the only caller, so its links are rendered on the overview
        // page and not on this endpoint - see Plugins::CAMPAIGN_MEDIUM_OVERVIEW
        $plugins = $this->plugins->searchPlugins(
            $query,
            $sort,
            $themesOnly,
            $purchaseType,
            Plugins::CAMPAIGN_MEDIUM_OVERVIEW
        );

        $requestsOfUser = $this->getPluginRequestsOfCurrentUser();

        foreach ($plugins as &$plugin) {
            if ($plugin['isDownloadable']) {
                $plugin['downloadNonce'] = Nonce::getNonce(static::DOWNLOAD_NONCE_PREFIX . $plugin['name']);
            }

            $plugin['canTrialBeRequested'] = false;

            if ($plugin['isEligibleForFreeTrial']) {
                $plugin['canTrialBeRequested'] = GeneralConfig::getIntegerConfigValue('plugin_trial_request_expiration_in_days', 0) !== -1;
            }

            if ($requestsOfUser !== null) {
                $request = $requestsOfUser[$plugin['name']] ?? null;
                if (
                    empty($plugin['isInstalled'])
                    && ($request['decision'] ?? null) === RequestHistory::DECISION_APPROVED
                    && $request['request_type'] === RequestHistory::REQUEST_TYPE_INSTALL
                ) {
                    // removed since it was installed, so it can be requested again
                    $request = null;
                }
                $plugin['requestType'] = $request['request_type'] ?? null;
                $plugin['requestStatus'] = $request === null ? null : ($request['decision'] ?? 'pending');
                // as Marketplace.requestInstall accepts it
                $plugin['canInstallBeRequested'] = $request === null
                    && !empty($plugin['isFree'])
                    && empty($plugin['isTheme'])
                    && empty($plugin['isInstalled'])
                    && Plugins::canBeInstalledFromMarketplace($plugin);
            }

            $plugin = $this->keepPluginCardFields($plugin);
        }

        return json_encode($plugins);
    }

    /**
     * Returns everything a plugin's details page renders for a single plugin.
     *
     * The plugin list deliberately omits these fields, see {@link keepPluginCardFields()}.
     */
    #[JsonResponse]
    public function getPluginDetails(): string
    {
        Piwik::checkUserIsNotAnonymous();

        // Every failure path below answers with a JSON error rather than throwing: this is not an
        // API request, so an exception would render the HTML error page with a 500 and log a stack
        // trace at ERROR, and AjaxHelper would replace the message with its own literal. A
        // result=error body reaches the page as an ApiResponseError with this text intact.
        // Validation is inside the guard too, so a malformed request is answered the same way.
        $pluginName = '';

        try {
            $pluginName = (new PluginName())->getPluginName();

            $plugin = $this->plugins->getPluginInfoPreferringList(
                $pluginName,
                Plugins::CAMPAIGN_MEDIUM_OVERVIEW
            );
        } catch (Exception $e) {
            // the Marketplace being unreachable is this action's most likely failure, not an
            // exceptional one, since it is requested every time a details page is opened
            return $this->sendPluginDetailsError(
                Piwik::translate('Marketplace_PluginDetailsNotAvailable', $pluginName)
            );
        }

        if (empty($plugin['name'])) {
            // reachable in normal use, because the list this name came from is cached and the plugin
            // may have been delisted since
            return $this->sendPluginDetailsError(
                Piwik::translate('Marketplace_PluginNotFoundOnMarketplace', $pluginName)
            );
        }

        if (!empty($plugin['versions'])) {
            // only the latest version is rendered, and each version carries its full readme HTML
            $plugin['versions'] = [end($plugin['versions'])];
        }

        return json_encode($plugin);
    }

    private function sendPluginDetailsError(string $message): string
    {
        // #[JsonResponse] on the action sends the header, so this only has to shape the body
        return json_encode(['result' => 'error', 'message' => $message]);
    }

    /**
     * Reduces a plugin to the fields the cards in the plugin list render.
     *
     * The Marketplace returns every version of every plugin, each with its own rendered readme and
     * FAQ HTML, which no card reads and which dominates the response: against plugins.matomo.org
     * this trims the list from 1.6 MB to 121 KB. Anything the details page needs on top of this is
     * fetched per plugin by {@link getPluginDetails()} when the page opens.
     *
     * This is an allow list so that fields added to the Marketplace API cannot silently grow the
     * list response again. A new field rendered on a card has to be added here too.
     *
     * @param array<string, mixed> $plugin
     * @return array<string, mixed>
     */
    private function keepPluginCardFields(array $plugin): array
    {
        $cardFields = [
            'name',
            'displayName',
            'description',
            'owner',
            'coverImage',
            'isFree',
            'isPaid',
            'isInstalled',
            'isActivated',
            'isInvalid',
            'isDownloadable',
            'canBeUpdated',
            'hasDownloadLink',
            'hasExceededLicense',
            'isMissingLicense',
            'isEligibleForFreeTrial',
            'isNewBundle',
            'canTrialBeRequested',
            'canInstallBeRequested',
            'requestType',
            'requestStatus',
            'missingRequirements',
            'numDownloads',
            'numDownloadsPretty',
            'priceFrom',
            'downloadNonce',
            'consumer',
            'categories',
            'promotions',
            'keywords',
            'isTheme',
            'lastUpdated',
            'lastUpdatedRaw',
            'createdDateTime',
            'bundleSeats',
            // not rendered on a card, but the details page falls back to the card row when its own request
            // fails, and without these a bundle renders there as an ordinary plugin
            'isBundle',
            'licenseStatus',
        ];

        return array_intersect_key($plugin, array_flip($cardFields));
    }

    /**
     * Linked from the trial request email, so it works without logging in: the token authorises the login.
     */
    public function unsubscribeTrialRequestEmails(): string
    {
        $view = new View('@Marketplace/unsubscribeTrialRequestEmails');
        $this->setBasicVariablesNoneAdminView($view);
        $view->linkTitle = Piwik::getRandomTitle();

        $request = Request::fromRequest();
        $login = $request->getStringParameter('login', '');
        $token = $request->getStringParameter('token', '');

        if (!StaticContainer::get(UnsubscribeToken::class)->isValid($login, $token)) {
            $view->error = Piwik::translate('Marketplace_RequestTrialUnsubscribeInvalidLink');
            return $view->render();
        }

        $settings = StaticContainer::get(UserScopedSettingsAccessManager::class);
        $wasOn = (bool) $settings->get('Marketplace', $login, UserSettings::NOTIFY_ON_PLUGIN_REQUEST, true);

        if ($request->getStringParameter('confirm', '') !== '') {
            $nonce = $request->getStringParameter('nonce', '');
            $nonceError = Nonce::verifyNonceWithErrorMessage(self::UNSUBSCRIBE_TRIAL_REQUEST_EMAILS_NONCE, $nonce);

            // as Nonce::checkNonce() does, so a request without a nonce cannot expire a form open in another tab
            if (!empty($nonce)) {
                Nonce::discardNonce(self::UNSUBSCRIBE_TRIAL_REQUEST_EMAILS_NONCE);
            }

            if ($nonceError !== '') {
                // a refresh or a second open tab resubmits a nonce the first confirm consumed, so show the outcome
                // when there is one; the token already authorised $login
                if (!$wasOn) {
                    $view->success = true;
                } else {
                    $view->nonceError = $nonceError;
                    $view->nonce = Nonce::getNonce(self::UNSUBSCRIBE_TRIAL_REQUEST_EMAILS_NONCE);
                }

                return $view->render();
            }

            $settings->set('Marketplace', $login, UserSettings::NOTIFY_ON_PLUGIN_REQUEST, false);

            if ($wasOn) {
                /**
                 * Triggered after a user has turned off plugin trial request emails from the link in one of those
                 * emails, so an audit trail can record it. Not posted when they were already off. The current user may
                 * be anonymous or someone other than `$login`, so use `$login`.
                 *
                 * **Example**
                 *
                 *     Piwik::addAction('Marketplace.trialRequestEmailsUnsubscribed', function ($login) {
                 *         $this->logActivity($login, 'unsubscribed from plugin trial request emails');
                 *     });
                 *
                 * @param string $login The login of the user who unsubscribed.
                 */
                Piwik::postEvent('Marketplace.trialRequestEmailsUnsubscribed', [$login]);
            }

            $view->success = true;
        } elseif (!$wasOn) {
            // already off, by this link or in their settings, so there is nothing left to confirm
            $view->success = true;
        } else {
            $view->nonce = Nonce::getNonce(self::UNSUBSCRIBE_TRIAL_REQUEST_EMAILS_NONCE);
        }

        return $view->render();
    }

    public function installAllPaidPlugins()
    {
        Piwik::checkUserHasSuperUserAccess();

        $this->dieIfPluginsAdminIsDisabled();
        Plugin\ControllerAdmin::displayWarningIfConfigFileNotWritable();

        $params = array(
            'module' => 'Marketplace',
            'action' => 'installAllPaidPlugins',
            'nonce' => Common::getRequestVar('nonce'),
        );
        if ($this->passwordVerify->requirePasswordVerifiedRecently($params)) {
            Nonce::checkNonce(static::INSTALL_NONCE);

            $paidPlugins = $this->getPaidPlugins();

            $hasErrors = false;
            foreach ($paidPlugins as $paidPlugin) {
                if (!$this->canPluginBeInstalled($paidPlugin)) {
                    continue;
                }

                $pluginName = $paidPlugin['name'];

                try {
                    $this->pluginInstaller->installOrUpdatePluginFromMarketplace($pluginName);
                } catch (\Exception $e) {
                    $notification          = new Notification($e->getMessage());
                    $notification->context = Notification::CONTEXT_ERROR;
                    if (method_exists($e, 'isHtmlMessage') && $e->isHtmlMessage()) {
                        $notification->raw = true;
                    }
                    Notification\Manager::notify('Marketplace_Install' . $pluginName, $notification);

                    $hasErrors = true;
                }
            }

            if ($hasErrors) {
                Url::redirectToReferrer();
                return;
            }

            $dependency = new Plugin\Dependency();

            for ($i = 0; $i <= 10; $i++) {
                foreach ($paidPlugins as $index => $paidPlugin) {
                    if (empty($paidPlugin)) {
                        continue;
                    }

                    $pluginName = $paidPlugin['name'];

                    if ($this->pluginManager->isPluginActivated($pluginName)) {
                        // we do not use unset since it might skip a plugin afterwards when removing index
                        $paidPlugins[$index] = null;
                        continue;
                    }

                    if (!$this->pluginManager->isPluginInFilesystem($pluginName)) {
                        $paidPlugins[$index] = null;
                        continue;
                    }

                    if (
                        empty($paidPlugin['require'])
                        || !$dependency->hasDependencyToDisabledPlugin($paidPlugin['require'])
                    ) {
                        $paidPlugins[$index] = null;

                        try {
                            $this->pluginManager->activatePlugin($pluginName);
                        } catch (Exception $e) {
                            $hasErrors             = true;
                            $notification          = new Notification($e->getMessage());
                            $notification->context = Notification::CONTEXT_ERROR;
                            Notification\Manager::notify('Marketplace_Install' . $pluginName, $notification);
                        }
                    }
                }

                $paidPlugins = array_filter($paidPlugins);
            }

            if ($hasErrors) {
                $notification          = new Notification(Piwik::translate('Marketplace_OnlySomePaidPluginsInstalledAndActivated'));
                $notification->context = Notification::CONTEXT_INFO;
            } else {
                $notification          = new Notification(Piwik::translate('Marketplace_AllPaidPluginsInstalledAndActivated'));
                $notification->context = Notification::CONTEXT_SUCCESS;
            }

            Notification\Manager::notify('Marketplace_InstallAll', $notification);

            Url::redirectToUrl(Url::getCurrentUrlWithoutQueryString() . Url::getCurrentQueryStringWithParametersModified([
                    'action' => 'overview',
                    'nonce' => null,
                ]));
        }
    }

    /**
     * Installs and activates the requested free plugin given, or every requested free plugin when none is given, and
     * approves the requests of each plugin that ends up active
     */
    public function installRequestedPlugins(): void
    {
        Piwik::checkUserHasSuperUserAccess();
        $this->getPluginTrialService()->checkIsEnabled();
        $this->dieIfPluginsAdminIsDisabled();

        $pluginName = Request::fromRequest()->getStringParameter('pluginName', '');
        if ($pluginName !== '' && !$this->pluginManager->isValidPluginName($pluginName)) {
            throw new BadRequestException('Invalid plugin name given');
        }

        $params = [
            'module' => 'Marketplace',
            'action' => 'installRequestedPlugins',
            'pluginName' => $pluginName,
            'nonce' => Request::fromRequest()->getStringParameter('nonce', ''),
        ];
        if (!$this->passwordVerify->requirePasswordVerifiedRecently($params)) {
            return;
        }

        Nonce::checkNonce(static::INSTALL_REQUESTED_NONCE);
        $this->displayWarningIfConfigFileNotWritable();

        $pendingPluginNames = array_unique(array_column(
            StaticContainer::get(RequestHistory::class)->getPendingRequests(),
            'plugin_name'
        ));

        if ($pluginName !== '') {
            if (!in_array($pluginName, $pendingPluginNames, true)) {
                // eg another superuser decided on them in the meantime
                $this->notifyAboutFailedInstallOrUpdate(
                    $pluginName,
                    [],
                    new Exception(Piwik::translate('Marketplace_NoPendingRequestsForPlugin', $pluginName))
                );
                $this->redirectToManageRequests();
                return;
            }

            $pendingPluginNames = [$pluginName];
        }

        $notifiedFailures = [];
        // a plugin can require another requested plugin, so the ones waiting on one are retried while a pass activates
        // others; a retry needs an activation in the pass before it, so this ends
        $canDefer = $pluginName === '';
        while ($pendingPluginNames !== []) {
            $deferred = [];
            $numActivated = 0;
            foreach ($pendingPluginNames as $name) {
                $outcome = $this->installRequestedPlugin($name, $pluginName !== '', $canDefer, $notifiedFailures);
                if ($outcome === self::REQUESTED_PLUGIN_DEFERRED) {
                    $deferred[] = $name;
                } elseif ($outcome === self::REQUESTED_PLUGIN_ACTIVATED) {
                    $numActivated++;
                }
            }

            // once a pass activates nothing more, the plugins still waiting are reported as they are
            $canDefer = $numActivated > 0;
            $pendingPluginNames = $deferred;
        }

        $this->redirectToManageRequests();
    }

    /**
     * @param bool $wasChosen false when installing all of them, which skips a plugin that is not free, or that the
     *                        Marketplace does not offer, rather than failing
     * @param bool $canDefer true returns REQUESTED_PLUGIN_DEFERRED for a plugin whose requirements are not met yet
     * @param string[] $notifiedFailures the failures already shown, so a Marketplace outage is reported once
     * @return string one of the REQUESTED_PLUGIN_* constants
     */
    private function installRequestedPlugin(
        string $pluginName,
        bool $wasChosen,
        bool $canDefer,
        array &$notifiedFailures
    ): string {
        $pluginInfo = [];
        // set before each failure worded here, which names the plugin already
        $namesPlugin = false;
        $failureKey = 'Marketplace_RequestedPluginInstallFailed';

        try {
            $pluginInfo = $this->plugins->getPluginInfoPreferringList($pluginName);
            $displayName = ($pluginInfo['displayName'] ?? '') ?: $pluginName;

            if (empty($pluginInfo['isFree'])) {
                if ($wasChosen) {
                    $namesPlugin = true;
                    throw new Exception(Piwik::translate('Marketplace_RequestedPluginCannotBeInstalled', $displayName));
                }

                return self::REQUESTED_PLUGIN_SKIPPED;
            }

            if (!$this->plugins->canRequestedPluginBeInstalled($pluginInfo)) {
                if ($canDefer && !empty($pluginInfo['missingRequirements'])) {
                    return self::REQUESTED_PLUGIN_DEFERRED;
                }

                $namesPlugin = true;
                throw new Exception(Piwik::translate('Marketplace_RequestedPluginCannotBeInstalled', $displayName));
            }

            if (!$this->pluginManager->isPluginInFilesystem($pluginName)) {
                $this->pluginInstaller->installOrUpdatePluginFromMarketplace($pluginName);
            }

            // another superuser may have declined them while the plugin was looked up or downloaded
            if (!$this->getPluginTrialService()->hasPendingRequests($pluginName)) {
                $namesPlugin = true;
                throw new Exception(Piwik::translate('Marketplace_NoPendingRequestsForPlugin', $displayName));
            }

            // a failure from here on may come after the plugin is active, so it is not called an install failure
            $failureKey = 'Marketplace_RequestedPluginActivationFailed';
            $numNotified = $this->getPluginTrialService()->activateAndApprove($pluginName);
        } catch (\Throwable $e) {
            $isMarketplaceAnswer = $pluginInfo === [] && $e->getCode() === ServiceException::API_ERROR;
            if (!$wasChosen && $isMarketplaceAnswer) {
                // eg a delisted plugin, which the page offers no install for either
                return self::REQUESTED_PLUGIN_SKIPPED;
            }

            // an outage hits every plugin alike, while the Marketplace's own answer or a later error is about the one plugin
            $isOutage = $pluginInfo === [] && !$isMarketplaceAnswer;
            if (!$isOutage || !in_array($e->getMessage(), $notifiedFailures, true)) {
                $notifiedFailures[] = $e->getMessage();
                $failureSubject = $isOutage || $namesPlugin ? '' : (($pluginInfo['displayName'] ?? '') ?: $pluginName);
                $this->notifyAboutFailedInstallOrUpdate($pluginName, $pluginInfo, $e, $failureSubject, $failureKey);
            }
            return self::REQUESTED_PLUGIN_FAILED;
        }

        if ($numNotified === null) {
            $notification = new Notification(Piwik::translate('Marketplace_RequestedPluginActivatedAlreadyDecided', $displayName));
            $notification->context = Notification::CONTEXT_WARNING;
            Notification\Manager::notify('Marketplace_RequestedPluginInstalled' . $pluginName, $notification);
            return self::REQUESTED_PLUGIN_ACTIVATED;
        }

        $notification = new Notification(Piwik::translate(
            $numNotified === 1 ? 'Marketplace_RequestedPluginInstalledOneUserNotified' : 'Marketplace_RequestedPluginInstalled',
            [$displayName, $numNotified]
        ));
        $notification->context = Notification::CONTEXT_SUCCESS;
        Notification\Manager::notify('Marketplace_RequestedPluginInstalled' . $pluginName, $notification);

        return self::REQUESTED_PLUGIN_ACTIVATED;
    }

    private function redirectToManageRequests(): void
    {
        Piwik::redirectToModule('Marketplace', 'manageRequests', ['pluginName' => null, 'nonce' => null]);
    }

    public function updatePlugin()
    {
        $this->installOrUpdateAndRedirect('updatePluginResult', static::UPDATE_NONCE);
    }

    public function updatePluginResult()
    {
        $view = $this->createUpdateOrInstallResultView('updatePlugin');
        if ($view === null) {
            Piwik::redirectToModule('Marketplace', 'overview', [PluginInstallResults::TOKEN_PARAMETER => null]);
            return;
        }

        return $view->render();
    }

    public function installPlugin()
    {
        $params = array(
            'module' => 'Marketplace',
            'action' => 'installPlugin',
            'mode' => 'admin',
            'pluginName' => Common::getRequestVar('pluginName'),
            'nonce' => Common::getRequestVar('nonce'),
            'referrer' => urlencode($this->getMarketplaceUrlToReturnTo()),
        );
        if ($this->passwordVerify->requirePasswordVerifiedRecently($params)) {
            $this->installOrUpdateAndRedirect('installPluginResult', static::INSTALL_NONCE);
        }
    }

    public function installPluginResult()
    {
        $view = $this->createUpdateOrInstallResultView('installPlugin');
        if ($view === null) {
            Piwik::redirectToModule('Marketplace', 'overview', [PluginInstallResults::TOKEN_PARAMETER => null]);
            return;
        }

        $view->nonce = Nonce::getNonce(PluginsController::ACTIVATE_NONCE);
        return $view->render();
    }

    /**
     * Replaces the plugin files, then redirects to the result page instead of rendering it (see PluginInstallResults).
     */
    private function installOrUpdateAndRedirect(string $resultAction, string $nonceName): void
    {
        Piwik::checkUserHasSuperUserAccess();
        $this->dieIfPluginsAdminIsDisabled();

        $plugins = $this->getPluginNameIfNonceValid($nonceName);

        if ($nonceName === static::UPDATE_NONCE) {
            foreach ($plugins as $pluginName) {
                if (!$this->pluginManager->isPluginInFilesystem($pluginName)) {
                    throw new PluginNotFoundException($pluginName);
                }
            }
        }

        Notification\Manager::cancel(self::FAILURE_SUMMARY_NOTIFICATION_ID);

        $installedPlugins = [];
        $failedPlugins = [];
        $notifiedMessages = [];
        foreach ($plugins as $pluginName) {
            $currentPluginInfo = [];

            try {
                // inside the try as well, as it fails for a plugin the license key no longer covers
                $currentPluginInfo = $this->plugins->getPluginInfo($pluginName);
                $this->pluginInstaller->installOrUpdatePluginFromMarketplace($pluginName);
                $installedPlugins[] = $pluginName;
            } catch (\Exception $e) {
                // one plugin that cannot be updated - an expired or missing license being the common
                // case - must not keep the remaining selected ones on their old version
                $failedPlugins[] = $pluginName;

                // a Marketplace or network error fails every plugin with the same message
                if (!in_array($e->getMessage(), $notifiedMessages, true)) {
                    $notifiedMessages[] = $e->getMessage();
                    $this->notifyAboutFailedInstallOrUpdate($pluginName, $currentPluginInfo, $e);
                }
            }
        }

        if (empty($installedPlugins)) {
            Url::redirectToReferrer();
            return;
        }

        if (!empty($failedPlugins)) {
            $notification = new Notification(Piwik::translate('Marketplace_PluginsCouldNotBeUpdated', implode(', ', $failedPlugins)));
            $notification->context = Notification::CONTEXT_INFO;
            $notification->type = Notification::TYPE_PERSISTENT;
            Notification\Manager::notify(self::FAILURE_SUMMARY_NOTIFICATION_ID, $notification);
        }

        $isUpdate = $nonceName === static::UPDATE_NONCE;
        $summary = [];
        foreach (PluginInstallResults::getInstalledPluginInfos($installedPlugins) as $pluginInfo) {
            if ($pluginInfo['isTheme']) {
                $translationKey = $isUpdate ? 'Marketplace_StepThemeSuccessfullyUpdated' : 'Marketplace_StepThemeSuccessfullyInstalled';
            } else {
                $translationKey = $isUpdate ? 'Marketplace_StepPluginSuccessfullyUpdated' : 'Marketplace_StepPluginSuccessfullyInstalled';
            }
            $summary[] = Piwik::translate($translationKey, [$pluginInfo['name'], $pluginInfo['latestVersion']]);
        }

        $token = PluginInstallResults::store([
            'plugins' => $installedPlugins,
            'marketplaceUrl' => $this->getMarketplaceUrlToReturnTo(),
        ], implode(' ', $summary));

        Piwik::redirectToModule('Marketplace', $resultAction, [
            'pluginName' => null,
            'nonce' => null,
            'mode' => null,
            'referrer' => null,
            PluginInstallResults::TOKEN_PARAMETER => $token,
        ]);
    }

    /**
     * @return View|null null when there is no result to show, eg because it expired or was recorded in another session
     */
    private function createUpdateOrInstallResultView(string $template): ?View
    {
        Piwik::checkUserHasSuperUserAccess();
        $this->dieIfPluginsAdminIsDisabled();
        $this->displayWarningIfConfigFileNotWritable();

        $token = Request::fromRequest()->getStringParameter(PluginInstallResults::TOKEN_PARAMETER, '');
        $result = PluginInstallResults::get($token);

        $pluginInfos = PluginInstallResults::getInstalledPluginInfos($result['plugins'] ?? []);
        if (empty($pluginInfos)) {
            return null;
        }

        PluginInstallResults::cancelSummary();

        $view = new View('@Marketplace/' . $template);
        $this->setBasicVariablesView($view);
        // the view now holds it, so it is shown this once rather than on every page until dismissed
        Notification\Manager::cancel(self::FAILURE_SUMMARY_NOTIFICATION_ID);
        $view->errorMessage = '';
        $view->plugins = $pluginInfos;
        $view->marketplaceUrl = $result['marketplaceUrl'] ?? '';

        return $view;
    }

    /**
     * The Marketplace page the install or update was started from, fragment included, so leaving
     * this page returns the reader to the tab, search or plugin they were on. The Referer header
     * cannot stand in for it: it never carries the fragment the Marketplace keeps that state in.
     * Empty when the request names no page, or one outside this Matomo.
     */
    private function getMarketplaceUrlToReturnTo(): string
    {
        $referrer = Common::unsanitizeInputValue(Common::getRequestVar('referrer', '', 'string'));

        return $referrer !== '' && Url::isLocalUrl($referrer) ? $referrer : '';
    }

    /**
     * @param string $failureSubject when given, the message is prefixed with it by $failureKey, unless it is the
     *                               download notice, which names the plugin
     * @param string $failureKey the translation key that prefixes the message, needed with a subject
     */
    private function notifyAboutFailedInstallOrUpdate(
        $pluginName,
        array $currentPluginInfo,
        \Throwable $e,
        string $failureSubject = '',
        string $failureKey = ''
    ): void {
        $message = $e->getMessage();
        $isRaw = false;
        if (stripos($message, 'PCLZIP_ERR_BAD_FORMAT') !== false) {
            $failureSubject = '';
            $faqLink = Url::addCampaignParametersToMatomoLink('https://matomo.org/faq/plugins/faq_21/');
            if (!empty($currentPluginInfo['isPaid'])) {
                $downloadLink = Url::addCampaignParametersToMatomoLink('https://shop.matomo.org/my-account/downloads');
                $translateKey = 'Marketplace_PluginDownloadLinkMissingPremium';
            } else {
                $downloadLink = Url::addCampaignParametersToMatomoLink('https://plugins.matomo.org/' . $pluginName);
                $translateKey = 'Marketplace_PluginDownloadLinkMissingFree';
            }
            $message = Piwik::translate($translateKey, [$pluginName, Url::getExternalLinkTag($downloadLink), '</a>', Url::getExternalLinkTag($faqLink), '</a>']);
            $isRaw = true;
        }
        $isRaw = $isRaw || (method_exists($e, 'isHtmlMessage') && $e->isHtmlMessage());
        if ($failureSubject !== '') {
            $message = Piwik::translate($failureKey, [
                $isRaw ? Common::sanitizeInputValue($failureSubject) : $failureSubject,
                $message,
            ]);
        }
        $notification = new Notification($message);
        $notification->context = Notification::CONTEXT_ERROR;
        $notification->type = Notification::TYPE_PERSISTENT;
        $notification->flags = Notification::FLAG_CLEAR;
        $notification->raw = $isRaw;
        Notification\Manager::notify('CorePluginsAdmin_InstallPlugin' . $pluginName, $notification);
    }

    private function getPluginNameIfNonceValid($nonceName)
    {
        Nonce::checkNonce($nonceName);

        $pluginName = Common::getRequestVar('pluginName', null, 'string');

        $plugins = explode(',', $pluginName);
        $plugins = array_map('trim', $plugins);
        foreach ($plugins as $name) {
            if (!$this->pluginManager->isValidPluginName($name)) {
                throw new Exception('Invalid plugin name: ' . $name);
            }
        }
        return $plugins;
    }

    private function dieIfPluginsAdminIsDisabled()
    {
        if (!CorePluginsAdmin::isPluginsAdminEnabled()) {
            throw new NoPrivilegesException('Enabling, disabling and uninstalling plugins has been disabled by Matomo admins.
            Please contact your Matomo admins with your request so they can assist you.', 403);
        }
    }

    private function canPluginBeInstalled($plugin)
    {
        if (empty($plugin['isDownloadable'])) {
            return false;
        }

        $pluginName = $plugin['name'];

        $isAlreadyInstalled = $this->pluginManager->isPluginInstalled($pluginName, true)
            || $this->pluginManager->isPluginLoaded($pluginName)
            || $this->pluginManager->isPluginActivated($pluginName);

        return !$isAlreadyInstalled && $plugin['hasDownloadLink'];
    }

    protected function configureViewAndCheckPermission($template)
    {
        Piwik::checkUserIsNotAnonymous();

        $view = new View($template);
        $this->setBasicVariablesView($view);
        $this->displayWarningIfConfigFileNotWritable();

        $this->securityPolicy->addPolicy('img-src', '*.matomo.org');
        $this->securityPolicy->addPolicy('default-src', '*.matomo.org');

        $view->errorMessage = '';

        return $view;
    }

    private function isInstallAllPaidPluginsVisible(): bool
    {
        return (
            $this->consumer->isValidConsumer() &&
            Piwik::hasUserSuperUserAccess() &&
            SettingsPiwik::isAutoUpdatePossible() &&
            CorePluginsAdmin::isPluginsAdminEnabled() &&
            count($this->getAllPaidPluginsToInstallAtOnce()) > 0
        );
    }

    private function getAllPaidPluginsToInstallAtOnce()
    {
        $paidPlugins = $this->getPaidPlugins();

        return $this->getPaidPluginsToInstallAtOnceData($paidPlugins);
    }


    /**
     * @return array<int, array<string, mixed>>
     */
    private function getPaidPlugins(): array
    {
        if ($this->paidPlugins === null) {
            $this->paidPlugins = $this->plugins->getAllPaidPlugins();
        }

        return $this->paidPlugins;
    }
}
