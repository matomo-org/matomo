<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\Feedback\Survey;

use Piwik\Common;
use Piwik\Concurrency\Lock;
use Piwik\Container\StaticContainer;
use Piwik\Date;
use Piwik\Http\BadRequestException;
use Piwik\Piwik;
use Piwik\Settings\Storage\UserScopedSettingsAccessManager;

/**
 * Decides which survey invitation, if any, the current user sees, and keeps what they did with it.
 *
 * The state lives in the user's own Feedback settings, next to the "Show me Matomo survey
 * invitations" preference, and is read with one query per request. Only {@link recordShown()} and
 * {@link dismiss()} change it.
 *
 * @internal
 */
class SurveyBanner
{
    public const COOLDOWN_SECONDS = 14 * 86400;

    /**
     * Keeps the per-user list bounded: beyond it, IDs of campaigns that are no longer stored are
     * dropped, oldest first.
     */
    public const MAX_DISMISSED_IDS = 50;

    /**
     * The {@link \Piwik\Plugins\Feedback\UserSettings} preference, stored with the Feedback plugin's settings.
     */
    public const SETTING_SHOW_INVITATIONS = 'showSurveyInvitations';

    private const PLUGIN_NAME = 'Feedback';

    /**
     * Kept apart from the Feedback plugin's settings, which a personal-settings save rewrites from
     * the copy it loaded at the start of its request.
     */
    private const STATE_STORE = 'FeedbackSurvey';

    /**
     * `{"id": string, "at": int}`: the campaign that started the current invitation interval.
     */
    private const SETTING_INVITED = 'surveyInvitation';
    private const SETTING_DISMISSED_AT = 'surveyDismissedAt';
    private const SETTING_DISMISSED_IDS = 'surveyDismissedCampaignIds';

    private CampaignSelector $selector;
    private CampaignStore $store;
    private UserScopedSettingsAccessManager $userSettings;

    /**
     * @var array<string, array<string, mixed>> the current user's values by store, loaded on first use
     */
    private array $loaded = [];

    private ?string $settingsLogin = null;

    /**
     * @var array<string, array<string, mixed>|null> by login and website
     */
    private array $decisions = [];

    public function __construct(CampaignSelector $selector, CampaignStore $store, UserScopedSettingsAccessManager $userSettings)
    {
        $this->selector = $selector;
        $this->store = $store;
        $this->userSettings = $userSettings;
    }

    /**
     * The campaign to show the current user on this page, or null.
     *
     * @return array<string, mixed>|null a campaign as {@link CampaignSelector::getEligibleCampaigns()} returns it
     */
    public function getCampaignToShow(?int $idSite): ?array
    {
        if ($this->isUserAnonymous()) {
            return null;
        }

        $key = $this->getCurrentLogin() . '#' . $idSite;
        if (!array_key_exists($key, $this->decisions)) {
            $this->decisions[$key] = $this->decide($idSite);
        }

        return $this->decisions[$key];
    }

    /**
     * Whether a survey banner is eligible for the current user or they are in the cooldown after
     * dismissing one, which is when other invitations and banners keep out of the way.
     */
    public function isActive(?int $idSite): bool
    {
        if ($this->isUserAnonymous()) {
            return false;
        }

        return $this->isInCooldown() || null !== $this->getCampaignToShow($idSite);
    }

    /**
     * Starts the invitation interval with this campaign, unless it already started it.
     *
     * @param array<string, mixed> $campaign
     */
    public function recordShown(array $campaign): void
    {
        $invitation = $this->getInvitation();
        if (null !== $invitation && $invitation['id'] === $campaign['id']) {
            return;
        }

        $this->saveSetting(self::SETTING_INVITED, ['id' => $campaign['id'], 'at' => Date::getNowTimestamp()]);
    }

    /**
     * The stored or invited campaign ID that an API parameter refers to. Matomo decodes entities in
     * a parameter before HTML-encoding it, so an ID that itself contains an entity cannot be decoded
     * back; it is matched by its encoded form instead.
     */
    public function resolveRequestedCampaignId(string $requestValue): string
    {
        $unsanitized = Common::unsanitizeInputValue($requestValue);
        $candidates = array_column($this->store->getCampaigns(), 'id');
        $invitation = $this->getInvitation();
        if (null !== $invitation) {
            $candidates[] = $invitation['id'];
        }

        if (in_array($unsanitized, $candidates, true)) {
            return $unsanitized;
        }

        foreach ($candidates as $id) {
            if (is_string($id) && Common::sanitizeInputValue($id) === $requestValue) {
                return $id;
            }
        }

        return $unsanitized;
    }

    /**
     * Dismisses a campaign for the current user, for good, and starts the cooldown. Taking the
     * survey dismisses it too: Matomo cannot tell whether the survey was completed.
     */
    public function dismiss(string $campaignId): void
    {
        $invitation = $this->getInvitation();
        $isInvitation = null !== $invitation && $invitation['id'] === $campaignId;
        $storedIds = array_column($this->store->getCampaigns(), 'id');
        if (!$isInvitation && !in_array($campaignId, $storedIds, true)) {
            throw new BadRequestException(Piwik::translate('Feedback_UnknownSurveyCampaign'));
        }

        $this->runExclusivelyForUser(function () use ($campaignId, $storedIds): void {
            // another request of this user may have dismissed a campaign since the state was read
            unset($this->loaded[self::STATE_STORE]);

            $dismissed = $this->getDismissedCampaignIds();
            if (!in_array($campaignId, $dismissed, true)) {
                $dismissed[] = $campaignId;
                $this->saveSetting(self::SETTING_DISMISSED_IDS, $this->pruneDismissedIds($dismissed, $storedIds));
            }

            $this->saveSetting(self::SETTING_DISMISSED_AT, Date::getNowTimestamp());
        });
    }

    /**
     * Drops the oldest IDs beyond the cap, but only of campaigns no longer stored: a stored
     * campaign that was dismissed must never come back.
     *
     * @param list<string> $dismissed oldest first
     * @param array<mixed> $storedIds
     * @return list<string>
     */
    private function pruneDismissedIds(array $dismissed, array $storedIds): array
    {
        $excess = count($dismissed) - self::MAX_DISMISSED_IDS;
        foreach ($dismissed as $index => $id) {
            if ($excess <= 0) {
                break;
            }
            if (!in_array($id, $storedIds, true)) {
                unset($dismissed[$index]);
                $excess--;
            }
        }

        return array_values($dismissed);
    }

    /**
     * What the banner displays, as plain text: the template and component escape it.
     *
     * @param array<string, mixed> $campaign
     * @return array{campaignId: string, bannerText: string, ctaText: string, surveyUrl: string}
     */
    public function getBannerViewData(array $campaign): array
    {
        $ctaText = is_string($campaign['ctaText'] ?? null) ? trim($campaign['ctaText']) : '';

        return [
            'campaignId' => $campaign['id'],
            'bannerText' => trim((string) $campaign['bannerText']),
            'ctaText' => '' === $ctaText ? Piwik::translate('Feedback_GoToSurvey') : $ctaText,
            'surveyUrl' => $campaign['surveyUrl'],
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function decide(?int $idSite): ?array
    {
        // read before the user's settings, so that without a campaign there is nothing more to read
        $campaigns = array_values(array_filter($this->selector->getEligibleCampaigns($idSite), [$this, 'hasBannerText']));
        if ([] === $campaigns || !$this->isInvitationsEnabled() || $this->isInCooldown()) {
            return null;
        }

        $dismissed = $this->getDismissedCampaignIds();
        $campaigns = array_values(array_filter($campaigns, function (array $campaign) use ($dismissed) {
            return !in_array($campaign['id'], $dismissed, true);
        }));

        $invitation = $this->getInvitation();
        if (null === $invitation) {
            return $campaigns[0] ?? null;
        }

        // the campaign that started the interval stays until it is dismissed or no longer eligible
        foreach ($campaigns as $campaign) {
            if ($campaign['id'] === $invitation['id']) {
                return $campaign;
            }
        }

        $intervalEnd = Date::factory($invitation['at'])->addMonth($this->store->getInvitationIntervalMonths())->getTimestamp();

        return Date::getNowTimestamp() >= $intervalEnd ? ($campaigns[0] ?? null) : null;
    }

    /**
     * @param array<string, mixed> $campaign
     */
    private function hasBannerText(array $campaign): bool
    {
        return is_string($campaign['bannerText'] ?? null) && '' !== trim($campaign['bannerText']);
    }

    private function isInvitationsEnabled(): bool
    {
        $value = $this->getStored(self::PLUGIN_NAME)[self::SETTING_SHOW_INVITATIONS] ?? true;

        // stored as 0 or 1 by the settings API
        return (bool) filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }

    private function isInCooldown(): bool
    {
        $dismissedAt = $this->getStored(self::STATE_STORE)[self::SETTING_DISMISSED_AT] ?? null;
        if (!is_numeric($dismissedAt)) {
            return false;
        }

        return Date::getNowTimestamp() < (int) $dismissedAt + self::COOLDOWN_SECONDS;
    }

    /**
     * @return array{id: string, at: int}|null
     */
    private function getInvitation(): ?array
    {
        $invitation = $this->getStored(self::STATE_STORE)[self::SETTING_INVITED] ?? null;
        if (!is_array($invitation) || !is_string($invitation['id'] ?? null) || !is_numeric($invitation['at'] ?? null)) {
            return null;
        }

        return ['id' => $invitation['id'], 'at' => (int) $invitation['at']];
    }

    /**
     * @return string[]
     */
    private function getDismissedCampaignIds(): array
    {
        $ids = $this->getStored(self::STATE_STORE)[self::SETTING_DISMISSED_IDS] ?? [];

        return is_array($ids) ? array_values(array_filter($ids, 'is_string')) : [];
    }

    /**
     * @return array<string, mixed>
     */
    private function getStored(string $store): array
    {
        $login = $this->getCurrentLogin();
        if ($this->settingsLogin !== $login) {
            $this->loaded = [];
            $this->settingsLogin = $login;
            $this->decisions = [];
        }

        if (!isset($this->loaded[$store])) {
            $this->loaded[$store] = $this->userSettings->getAll($store, $login);
        }

        return $this->loaded[$store];
    }

    /**
     * @param mixed $value
     */
    private function saveSetting(string $name, $value): void
    {
        $state = $this->getStored(self::STATE_STORE);
        $this->userSettings->set(self::STATE_STORE, $this->getCurrentLogin(), $name, $value);

        $state[$name] = $value;
        $this->loaded[self::STATE_STORE] = $state;
        $this->decisions = [];
    }

    /**
     * The methods below are separated so that a unit test can describe the user.
     */
    protected function isUserAnonymous(): bool
    {
        return Piwik::isUserIsAnonymous();
    }

    protected function getCurrentLogin(): string
    {
        return Piwik::getCurrentUserLogin();
    }

    protected function runExclusivelyForUser(callable $callback): void
    {
        // not PluginSettingsTable's namespace: each saveSetting() takes that lock itself
        $lock = StaticContainer::getContainer()->make(Lock::class, ['namespace' => 'FeedbackSurveyDismissal']);
        $lock->execute($this->getCurrentLogin(), $callback);
    }
}
