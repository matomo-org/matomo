<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\Marketplace;

use Exception;
use Piwik\Exception\ThingNotFoundException;
use Piwik\Log\LoggerInterface;
use Piwik\Http\BadRequestException;
use Piwik\Piwik;
use Piwik\Plugins\Marketplace\Plugins as MarketplacePlugins;
use Piwik\Plugin\Manager as PluginManager;
use Piwik\Plugins\CorePluginsAdmin\CorePluginsAdmin;
use Piwik\Plugins\Marketplace\Api\Client;
use Piwik\Plugins\Marketplace\Api\Service;
use Piwik\Plugins\Marketplace\Plugins\InvalidLicenses;
use Piwik\Plugins\Marketplace\PluginTrial\RequestHistory;
use Piwik\Plugins\Marketplace\PluginTrial\Service as PluginTrialService;
use Piwik\Plugins\UsersManager\SystemSettings;
use Piwik\Plugins\UsersManager\Validators\AllowedEmailDomain;
use Piwik\Plugins\UsersManager\Validators\Email;
use Piwik\Validators\CharacterLength;
use Piwik\Validators\Exception as ValidatorException;
use Piwik\Validators\NotEmpty;

/**
 * The Marketplace API lets you manage your license key so you can download & install in one-click <a target="_blank" rel="noreferrer" href="https://matomo.org/recommends/premium-plugins/">paid premium plugins</a> you have subscribed to.
 *
 * @method static \Piwik\Plugins\Marketplace\API getInstance()
 */
class API extends \Piwik\Plugin\API
{
    private const MAX_NOTE_LENGTH = 1000;

    /**
     * @internal plans for more users are set up by the sales team, and the Marketplace gives no limit of its own
     */
    public const SHOP_USER_LIMIT = 50;

    private Client $marketplaceClient;

    private Service $marketplaceService;

    private InvalidLicenses $expired;

    private PluginManager $pluginManager;

    private Environment $environment;

    private PluginTrialService $pluginTrialService;

    private RequestHistory $requestHistory;

    private MarketplacePlugins $marketplacePlugins;

    private LoggerInterface $logger;

    public function __construct(
        Service $service,
        Client $client,
        InvalidLicenses $expired,
        PluginManager $pluginManager,
        Environment $environment,
        PluginTrialService $pluginTrialService,
        RequestHistory $requestHistory,
        MarketplacePlugins $marketplacePlugins,
        LoggerInterface $logger
    ) {
        $this->marketplaceService = $service;
        $this->marketplaceClient  = $client;
        $this->expired = $expired;
        $this->pluginManager = $pluginManager;
        $this->environment = $environment;
        $this->pluginTrialService = $pluginTrialService;
        $this->requestHistory = $requestHistory;
        $this->marketplacePlugins = $marketplacePlugins;
        $this->logger = $logger;
    }

    /**
     * @internal
     */
    public function createAccount(string $email): bool
    {
        Piwik::checkUserHasSuperUserAccess();

        $licenseKey = (new LicenseKey())->get();

        if (!empty($licenseKey)) {
            // not translated to allow special handling in frontend
            throw new Exception('Marketplace_CreateAccountErrorLicenseExists');
        }

        $notEmptyValidator = new NotEmpty();
        $notEmptyValidator->validate($email);

        try {
            $emailValidator = new Email();
            $emailValidator->validate($email);
        } catch (ValidatorException $e) {
            // rethrow with changed message
            throw new ValidatorException(
                Piwik::translate('Marketplace_CreateAccountErrorEmailInvalid', $email)
            );
        }

        // Ensure the provided email uses a domain that is allowed (if configured)
        $systemSettings = new SystemSettings();
        $allowedDomainsValidator = new AllowedEmailDomain($systemSettings);
        $allowedDomainsValidator->validate($email);

        try {
            /** @var array $result */
            $result = $this->marketplaceService->fetch(
                'createAccount',
                [],
                [
                    'email' => $email,
                ],
                true,
                false
            );
        } catch (Service\Exception $e) {
            // not translated to allow special handling in frontend
            throw new Exception('Marketplace_CreateAccountErrorAPI');
        }

        $this->marketplaceClient->clearAllCacheEntries();
        $this->expired->clearCache();

        $licenseKey = trim($result['data']['license_key'] ?? '');
        $status = $result['status'];

        if (200 !== $status || empty($licenseKey)) {
            switch ($status) {
                case 400:
                    $message = Piwik::translate('Marketplace_CreateAccountErrorAPIEmailInvalid');
                    break;

                case 409:
                    $message = Piwik::translate('Marketplace_CreateAccountErrorAPIEmailExists', $email);
                    break;

                default:
                    // not translated to allow special handling in frontend
                    $message = 'Marketplace_CreateAccountErrorAPI';
                    break;
            }

            throw new Exception($message);
        }

        $this->setLicenseKey($licenseKey);

        return true;
    }

    /**
     * Deletes an existing license key if one is set.
     *
     * @return bool `true` after the stored license key has been removed.
     */
    public function deleteLicenseKey(): bool
    {
        Piwik::checkUserHasSuperUserAccess();

        $this->setLicenseKey(null);
        return true;
    }

    /**
     * Asks the superusers to start a trial of a paid plugin.
     *
     * @param string $message an optional note for the superusers, at most 1000 characters once trimmed
     * @unsanitized
     * @internal
     */
    public function requestTrial(string $pluginName, string $message = ''): bool
    {
        Piwik::checkUserIsNotAnonymous();
        $this->pluginTrialService->checkIsEnabled();

        if (Piwik::hasUserSuperUserAccess()) {
            throw new BadRequestException(Piwik::translate('Marketplace_SuperUserCannotRequestTrial'));
        }

        $message = $this->checkNote($message);
        $pluginInfo = $this->getRequestablePluginInfo($pluginName);

        // a request no superuser could approve, as only a paid plugin has a trial to start
        if (!empty($pluginInfo['isFree'])) {
            throw new BadRequestException(Piwik::translate('Marketplace_FreePluginHasNoTrial'));
        }

        // activating a plugin approves its pending requests, so this one would be approved unseen
        if ($this->pluginManager->isPluginActivated($pluginInfo['name'])) {
            throw new BadRequestException(Piwik::translate('Marketplace_RequestedPluginAlreadyActive', $pluginInfo['name']));
        }

        $this->checkNotRequestedByCurrentUser($pluginInfo['name']);

        $this->pluginTrialService->request(
            $pluginInfo['name'],
            $pluginInfo['displayName'] ?: $pluginInfo['name'],
            RequestHistory::REQUEST_TYPE_TRIAL,
            $message
        );

        return true;
    }

    /**
     * Asks the superusers to install a free plugin.
     *
     * @param string $message an optional note for the superusers, at most 1000 characters once trimmed
     * @unsanitized
     * @internal
     */
    public function requestInstall(string $pluginName, string $message = ''): bool
    {
        Piwik::checkUserIsNotAnonymous();
        $this->pluginTrialService->checkIsEnabled();

        if (Piwik::hasUserSuperUserAccess()) {
            throw new BadRequestException(Piwik::translate('Marketplace_SuperUserCannotRequestInstall'));
        }

        if (!CorePluginsAdmin::isPluginsAdminEnabled()) {
            throw new BadRequestException(Piwik::translate('Marketplace_PluginInstallsDisabledCannotRequest'));
        }

        $message = $this->checkNote($message);
        // with what the superuser's Install button needs, so the plugin is asked about once
        $pluginInfo = $this->getRequestablePluginInfo($pluginName, true);

        if (empty($pluginInfo['isFree'])) {
            throw new BadRequestException(Piwik::translate('Marketplace_OnlyFreePluginsCanBeRequestedForInstall', $pluginInfo['name']));
        }

        // approving a request activates the plugin, which would change the theme for every user
        if (!empty($pluginInfo['isTheme'])) {
            throw new BadRequestException(Piwik::translate('Marketplace_ThemesCannotBeRequestedForInstall', $pluginInfo['name']));
        }

        if ($this->pluginManager->isPluginInstalled($pluginInfo['name'], true)) {
            throw new BadRequestException(Piwik::translate('Marketplace_RequestedPluginAlreadyInstalled', $pluginInfo['name']));
        }

        // a superuser is shown such a plugin as "Cannot install", so could not approve the request
        if (!MarketplacePlugins::canBeInstalledFromMarketplace($pluginInfo)) {
            throw new BadRequestException(Piwik::translate('Marketplace_RequestedPluginCannotBeInstalled', $pluginInfo['name']));
        }

        $this->checkNotRequestedByCurrentUser($pluginInfo['name']);

        $this->pluginTrialService->request(
            $pluginInfo['name'],
            $pluginInfo['displayName'] ?: $pluginInfo['name'],
            RequestHistory::REQUEST_TYPE_INSTALL,
            $message
        );

        return true;
    }

    /**
     * Declines all pending requests for a plugin.
     *
     * @param string $note an optional message shown to the requesters, at most 1000 characters once trimmed
     * @unsanitized
     * @internal
     * @return int the number of requests declined
     */
    public function declinePluginRequest(string $pluginName, string $note = ''): int
    {
        Piwik::checkUserHasSuperUserAccess();
        $this->pluginTrialService->checkIsEnabled();

        $note = $this->checkNote($note);
        $this->checkHasPendingRequests($pluginName);

        return $this->pluginTrialService->decide($pluginName, RequestHistory::DECISION_DECLINED, $note);
    }

    /**
     * Returns the current user's plugin requests, newest first.
     *
     * @internal
     * @return list<array{pluginName: string, displayName: string, requestType: string, requestedAt: string,
     *                    message: string|null, status: string, decisionNote: string|null}>
     *         requestedAt in UTC as `Y-m-d H:i:s`; status `pending`, `approved` or `declined`; decisionNote is the
     *         superuser's note, only for a declined request
     */
    public function getMyPluginRequests(): array
    {
        Piwik::checkUserIsNotAnonymous();
        $this->pluginTrialService->checkIsEnabled();

        $requests = $this->requestHistory->getRequestsOfLogin(Piwik::getCurrentUserLogin());
        // a user requests few plugins, and the cached lists expire, or are not kept at all in development mode
        $displayNames = $this->getDisplayNames(array_column($requests, 'plugin_name'), true);

        return array_map(fn (array $request) => [
            'pluginName' => $request['plugin_name'],
            'displayName' => $displayNames[$request['plugin_name']],
            'requestType' => $request['request_type'],
            'requestedAt' => $request['ts_requested'],
            'message' => $request['message'],
            'status' => $request['decision'] ?? 'pending',
            'decisionNote' => $request['decision'] === RequestHistory::DECISION_DECLINED ? $request['note'] : null,
        ], $requests);
    }

    /**
     * Returns the pending plugin requests, one entry per plugin with the most recently requested first. Requests of a
     * plugin that is already active are approved instead of listed.
     *
     * @internal
     * @return list<array{pluginName: string, displayName: string, isFree: bool|null, priceFrom: array<string, mixed>|null,
     *                    cartUrl: string|null, offersFreeTrial: bool, canBeInstalled: bool, requestType: string,
     *                    numRequests: int, lastRequestedAt: string,
     *                    requesters: list<array{login: string|null, email: string|null, requestedAt: string, message: string|null}>}>
     *         isFree and priceFrom are null when the Marketplace cannot be reached or does not list the plugin;
     *         priceFrom is the shop variation the plugin is sold from; cartUrl adds a paid plugin to the cart for this
     *         Matomo's number of users, and offersFreeTrial is whether that starts a free trial; canBeInstalled is whether a free plugin can be
     *         installed and activated from Manage Requests; requestType is that of the latest request; a
     *         deleted requester has no login or email; dates in UTC as `Y-m-d H:i:s`
     */
    public function getPendingPluginRequests(): array
    {
        Piwik::checkUserHasSuperUserAccess();
        $this->pluginTrialService->checkIsEnabled();

        $plugins = [];
        $activated = [];
        foreach ($this->requestHistory->getPendingRequests() as $request) {
            $pluginName = $request['plugin_name'];
            $activated[$pluginName] ??= $this->pluginManager->isPluginActivated($pluginName);

            // newest first, so the first request seen of a plugin is its latest
            $plugins[$pluginName] ??= [
                'pluginName' => $pluginName,
                'requestType' => $request['request_type'],
                'lastRequestedAt' => $request['ts_requested'],
                'requesters' => [],
            ];
            $plugins[$pluginName]['requesters'][] = [
                'login' => $request['login'],
                'email' => $request['email'],
                'requestedAt' => $request['ts_requested'],
                'message' => $request['message'],
            ];
        }

        // activation approves a plugin's requests, but they stay pending when that failed or the update had not read them yet
        foreach (array_keys(array_filter($activated)) as $pluginName) {
            try {
                $this->pluginTrialService->cancelRequest($pluginName);
            } catch (\Throwable $e) {
                // must not hide the other plugins' requests
                $this->logger->warning(
                    'Could not approve, or finish announcing the approval of, the requests for plugin {plugin}: {exception}',
                    ['plugin' => $pluginName, 'exception' => $e]
                );

                // an approval that was not saved stays listed, and is retried on the next listing
                if ($this->mayStillBePending($pluginName)) {
                    continue;
                }
            }

            unset($plugins[$pluginName]);
        }

        $pluginInfos = $this->marketplaceClient->getInfoOfPlugins(array_keys($plugins), true);
        $displayNames = $this->requestHistory->getDisplayNames(array_keys($plugins), $pluginInfos);

        $pending = [];
        foreach ($plugins as $pluginName => $plugin) {
            $pluginInfo = $pluginInfos[$pluginName] ?? null;
            $cartLink = $pluginInfo !== null && empty($pluginInfo['isFree'])
                ? $this->marketplacePlugins->getCartLinkForUsers($pluginInfo)
                : ['url' => null, 'offersFreeTrial' => false];

            $pending[] = [
                'pluginName' => $pluginName,
                'displayName' => $displayNames[$pluginName],
                'isFree' => $pluginInfo === null ? null : !empty($pluginInfo['isFree']),
                'priceFrom' => $pluginInfo === null ? null : $this->marketplacePlugins->getPriceFromWithCampaignParameters($pluginInfo),
                'cartUrl' => $cartLink['url'],
                'offersFreeTrial' => $cartLink['offersFreeTrial'],
                'canBeInstalled' => $pluginInfo !== null && $this->marketplacePlugins->canRequestedPluginBeInstalled($pluginInfo),
                'requestType' => $plugin['requestType'],
                'numRequests' => count($plugin['requesters']),
                'lastRequestedAt' => $plugin['lastRequestedAt'],
                'requesters' => $plugin['requesters'],
            ];
        }

        usort($pending, fn (array $a, array $b) => strcmp($b['lastRequestedAt'], $a['lastRequestedAt']));

        return $pending;
    }

    private function mayStillBePending(string $pluginName): bool
    {
        try {
            return $this->requestHistory->hasPendingRequests($pluginName);
        } catch (\Throwable $e) {
            // keep listing what cannot be confirmed as approved, rather than failing the whole listing
            return true;
        }
    }

    /**
     * Returns all decisions on plugin requests, newest first
     *
     * @internal
     * @return list<array{pluginName: string, displayName: string, numRequests: int, decision: string,
     *                    decidedBy: string|null, note: string|null, decidedAt: string}>
     *         decidedBy is null for a decision Matomo made when the plugin was activated, or by a deleted user;
     *         decidedAt in UTC as `Y-m-d H:i:s`
     */
    public function getPluginRequestHistory(): array
    {
        Piwik::checkUserHasSuperUserAccess();
        $this->pluginTrialService->checkIsEnabled();

        $decisions = $this->requestHistory->getDecisions();
        $displayNames = $this->getDisplayNames(array_column($decisions, 'plugin_name'));

        return array_map(fn (array $decision) => [
            'pluginName' => $decision['plugin_name'],
            'displayName' => $displayNames[$decision['plugin_name']],
            'numRequests' => (int) $decision['num_requests'],
            'decision' => $decision['decision'],
            'decidedBy' => $decision['decided_by'],
            'note' => $decision['note'],
            'decidedAt' => $decision['ts_decided'],
        ], $decisions);
    }

    /**
     * @param string[] $pluginNames
     * @param bool $fetchMissing also asks the Marketplace about plugins its cached lists do not hold, which a list of
     *                           many plugins must not, as that is one request per plugin
     * @return array<string, string> keyed by plugin name
     */
    private function getDisplayNames(array $pluginNames, bool $fetchMissing = false): array
    {
        return $this->requestHistory->getDisplayNames(
            $pluginNames,
            $this->marketplaceClient->getInfoOfPlugins($pluginNames, $fetchMissing)
        );
    }

    private function checkValidPluginName(string $pluginName): void
    {
        if (!$this->pluginManager->isValidPluginName($pluginName)) {
            throw new BadRequestException('Invalid plugin name given ' . $pluginName);
        }
    }

    private function checkHasPendingRequests(string $pluginName): void
    {
        $this->checkValidPluginName($pluginName);

        // requests Matomo did not approve on activation, eg as Matomo before 6.2 still served it, are approved now,
        // which the superuser deciding on them is told rather than that there were none. Over HTTP the Request.dispatch
        // handler usually approved them before this runs, so any request of the plugin counts, not only a pending one.
        if ($this->pluginManager->isPluginActivated($pluginName)) {
            $this->pluginTrialService->cancelRequest($pluginName);

            if ($this->pluginTrialService->hasRequests($pluginName)) {
                throw new BadRequestException(Piwik::translate('Marketplace_PluginAlreadyActiveRequestsApproved'));
            }
        }

        if (!$this->pluginTrialService->hasPendingRequests($pluginName)) {
            throw new BadRequestException(Piwik::translate('Marketplace_NoPendingPluginRequests'));
        }
    }

    /**
     * A user requests each plugin once, also after their request was declined, unless a free plugin was installed for them
     * and removed since
     */
    private function checkNotRequestedByCurrentUser(string $pluginName): void
    {
        if ($this->pluginTrialService->wasRequested($pluginName)) {
            throw new BadRequestException(Piwik::translate('Marketplace_PluginAlreadyRequested'));
        }
    }

    /**
     * @param bool $enriched also with what Matomo derives from it, eg whether it can be installed here
     * @return array<string, mixed>
     */
    private function getRequestablePluginInfo(string $pluginName, bool $enriched = false): array
    {
        $this->checkValidPluginName($pluginName);

        $pluginInfo = $enriched
            ? $this->marketplacePlugins->getPluginInfo($pluginName)
            : $this->marketplaceClient->getPluginInfo($pluginName);

        if (empty($pluginInfo['name'])) {
            throw new ThingNotFoundException('Unable to find plugin with given name: ' . $pluginName);
        }

        return $pluginInfo;
    }

    /**
     * @return string|null null for an empty note
     */
    private function checkNote(string $note): ?string
    {
        $note = trim($note);
        (new CharacterLength(null, self::MAX_NOTE_LENGTH))->validate($note);

        return $note === '' ? null : $note;
    }

    /**
     * @internal
     */
    public function startFreeTrial(string $pluginName): bool
    {
        Piwik::checkUserHasSuperUserAccess();

        if (!$this->pluginManager->isValidPluginName($pluginName)) {
            throw new Exception('Invalid plugin name given');
        }

        $licenseKey = (new LicenseKey())->get();

        $this->marketplaceService->authenticate($licenseKey);

        /** @var array $result */
        $result = $this->marketplaceService->fetch(
            'plugins/' . $pluginName . '/freeTrial',
            [
                'num_users' => $this->environment->getNumUsers(),
                'num_websites' => $this->environment->getNumWebsites(),
            ],
            [],
            true,
            false
        );

        $this->marketplaceClient->clearAllCacheEntries();
        $this->expired->clearCache();

        if (
            201 !== $result['status']
            || !is_string($result['data'])
            || '' !== trim($result['data'])
        ) {
            // We expect an exact empty 201 response from this API
            // Anything different should be an error
            throw new Exception(Piwik::translate('Marketplace_TrialStartErrorAPI'));
        }

        return true;
    }

    /**
     * Saves the given license key in case the key is actually valid (exists on the Matomo Marketplace and is not
     * yet expired).
     *
     * @param string $licenseKey Marketplace license key to validate and store.
     * @return bool `true` after the license key has been validated and saved.
     */
    public function saveLicenseKey(string $licenseKey): bool
    {
        Piwik::checkUserHasSuperUserAccess();

        $licenseKey = trim($licenseKey);

        // we are currently using the Marketplace service directly to 1) change LicenseKey and 2) not use any cache
        $this->marketplaceService->authenticate($licenseKey);

        try {
            /** @var array $consumer */
            $consumer = $this->marketplaceService->fetch('consumer/validate', array());
        } catch (Api\Service\Exception $e) {
            if ($e->getCode() === Api\Service\Exception::HTTP_ERROR) {
                throw $e;
            }

            $consumer = [];
        }

        if (empty($consumer['isValid'])) {
            throw new Exception(Piwik::translate('Marketplace_ExceptionLinceseKeyIsNotValid'));
        }

        $this->setLicenseKey($licenseKey);

        return true;
    }

    private function setLicenseKey(?string $licenseKey): void
    {
        $key = new LicenseKey();
        $key->set($licenseKey);

        $this->marketplaceClient->clearAllCacheEntries();
        $this->expired->clearCache();
    }
}
