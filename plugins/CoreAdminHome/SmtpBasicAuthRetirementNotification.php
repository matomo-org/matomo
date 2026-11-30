<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\CoreAdminHome;

use Piwik\Config;
use Piwik\Container\StaticContainer;
use Piwik\Date;
use Piwik\Mail\OAuth\SmtpTokenProvider;
use Piwik\Notification;
use Piwik\Notification\Manager as NotificationManager;
use Piwik\Piwik;
use Piwik\Plugin\Manager as PluginManager;
use Piwik\Request\AuthenticationToken;
use Piwik\Session;
use Piwik\Session\SessionNamespace;
use Piwik\Url;

/**
 * Microsoft 365 turns off password logins for SMTP by default from the end of December 2026. The warning goes
 * to every super user who sends with a password login, as the host alone can't tell reliably whether the server
 * is a Microsoft one. Where the email settings can't be changed in the UI, it points to the config file instead.
 *
 * @internal temporary warning, to remove after December 2026
 */
class SmtpBasicAuthRetirementNotification
{
    public const NOTIFICATION_ID = 'SmtpBasicAuthRetirementMicrosoft';

    /**
     * The warning is shown until the end of December 2026, when Microsoft makes the change.
     */
    private const EXPIRY_DATE = '2027-01-01';

    public static function notifyIfNeeded(): void
    {
        // a token_auth request is likely an embedded page shown to the public, not a signed-in user
        if (Piwik::isUserIsAnonymous() || StaticContainer::get(AuthenticationToken::class)->getAuthToken() !== '') {
            return;
        }

        if (
            !Piwik::hasUserSuperUserAccess()
            || !Date::now()->isEarlier(Date::factory(self::EXPIRY_DATE))
            || NotificationManager::isDisabled(self::NOTIFICATION_ID)
            // Matomo Cloud doesn't send through the [mail] settings
            || PluginManager::getInstance()->isPluginActivated('Cloud')
            || !self::appliesTo(Config::getInstance()->mail)
        ) {
            // persistent notifications stay in the session, so drop it once the settings no longer match
            self::cancel();
            return;
        }

        // posted once per session, so a warning the user closed stays closed until they sign out
        $session = self::getSession();
        if ($session !== null && !empty($session->shown)) {
            return;
        }

        $announcementLink = Url::getExternalLinkTag(
            'https://techcommunity.microsoft.com/blog/exchange/updated-exchange-online-smtp-auth-basic-authentication-deprecation-timeline/4489835'
        );

        if (CoreAdminHome::areMailSettingsShownInUi()) {
            $settingsUrl = 'index.php' . Url::getCurrentQueryStringWithParametersModified([
                'module' => 'CoreAdminHome',
                'action' => 'generalSettings',
            ]) . '#/mailSettings';

            $message = Piwik::translate('CoreAdminHome_SmtpBasicAuthRetirementMicrosoft', [
                // the rest of the query string comes from the request and the message is not escaped
                '<a href="' . htmlspecialchars($settingsUrl, ENT_QUOTES) . '">',
                '</a>',
                $announcementLink,
                '</a>',
            ]);
        } else {
            $message = Piwik::translate('CoreAdminHome_SmtpBasicAuthRetirementMicrosoftConfigFile', [
                '[mail]',
                'config/config.ini.php',
                $announcementLink,
                '</a>',
            ]);
        }

        $notification = new Notification($message);
        $notification->raw = true;
        $notification->title = Piwik::translate('CoreAdminHome_SmtpBasicAuthRetirementMicrosoftTitle');
        $notification->priority = Notification::PRIORITY_HIGH;
        $notification->context = Notification::CONTEXT_WARNING;
        // persistent, so the reporting UI doesn't clear it before the user closes it
        $notification->type = Notification::TYPE_PERSISTENT;
        $notification->flags = Notification::FLAG_CLEAR;
        // for the copy that is already in the session when the warning expires
        $notification->expiresAt = Date::factory(self::EXPIRY_DATE)->getTimestamp();
        NotificationManager::notify(self::NOTIFICATION_ID, $notification);

        if ($session !== null) {
            $session->shown = true;
        }
    }

    /**
     * Whether the given `[mail]` config section sends through SMTP with a password login. Matches
     * Transport::initSmtpTransport(), except that blank values count as unset.
     *
     * @param array<string, mixed> $mail
     */
    public static function appliesTo(array $mail): bool
    {
        if (($mail['transport'] ?? '') !== 'smtp' || trim((string) ($mail['host'] ?? '')) === '') {
            return false;
        }

        $type = trim((string) ($mail['type'] ?? ''));

        return $type !== '' && !SmtpTokenProvider::isOAuthType($type);
    }

    /**
     * Removes the warning because it no longer applies. Unlike closing it, this lets it show again in the same
     * session once it applies again.
     */
    public static function cancel(): void
    {
        NotificationManager::cancel(self::NOTIFICATION_ID);

        $session = self::getSession();
        // unsetting a missing key raises a notice on PHP 7 when there is no $_SESSION yet
        if ($session !== null && isset($session->shown)) {
            unset($session->shown);
        }
    }

    /**
     * Null when there is no session, as creating the namespace would start one.
     */
    private static function getSession(): ?SessionNamespace
    {
        return Session::isWritable() && Session::isReadable()
            ? new SessionNamespace(self::NOTIFICATION_ID)
            : null;
    }
}
