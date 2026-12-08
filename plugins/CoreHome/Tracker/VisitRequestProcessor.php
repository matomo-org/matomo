<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\CoreHome\Tracker;

use Piwik\Common;
use Piwik\Date;
use Piwik\EventDispatcher;
use Piwik\Exception\UnexpectedWebsiteFoundException;
use Piwik\Tracker\Cache;
use Piwik\Tracker\Request;
use Piwik\Tracker\RequestProcessor;
use Piwik\Tracker\Settings;
use Piwik\Tracker\TrackerConfig;
use Piwik\Tracker\Visit\VisitProperties;
use Piwik\Tracker\Visitor;
use Piwik\Tracker\VisitExcluded;
use Piwik\Tracker\VisitorRecognizer;
use Piwik\Plugins\PrivacyManager\Config as PrivacyManagerConfig;
use Piwik\Plugins\PrivacyManager\IPAnonymizer;
use Piwik\Plugins\CoreHome\Columns\Consent;
use Piwik\Plugins\CoreHome\Columns\VisitIp;

/**
 * Encapsulates core tracking logic related to visits.
 *
 * ## Request Metadata
 *
 * This RequestProcessor exposes the following metadata for the **CoreHome** plugin:
 *
 * * **visitorId**: A hash that identifies the current visitor being tracked. This value is
 *                  calculated using the Piwik\Tracker\Settings::getConfigId() method.
 *
 *                  Set in `processRequestParams()`.
 *
 * * **isVisitorKnown**: True if the current visitor has visited the site before. False if
 *                       otherwise.
 *
 *                       Set in `processRequestParams()`.
 *
 * * **isNewVisit**: True if the current action is the start of a new visit, false if it
 *                   is part of an ongoing visit.
 *
 *                   Set in `processRequestParams()`. Other RequestProcessors can override
 *                   this value to force a new visit or stop a new visit.
 *
 * * **visitorNotFoundInDb**: True if the current visit could not be updated.
 *
 *                            Set by the Visit object.
 */
class VisitRequestProcessor extends RequestProcessor
{
    // TODO: much of the logic in this class should be moved to new service class

    private EventDispatcher $eventDispatcher;

    private VisitorRecognizer $visitorRecognizer;

    private Settings $userSettings;

    /**
     * @var int
     */
    private $visitStandardLength;

    /**
     * Forces all requests to result in new visits. For debugging only.
     *
     * @var int
     */
    private $trackerAlwaysNewVisitor;

    public function __construct(
        EventDispatcher $eventDispatcher,
        VisitorRecognizer $visitorRecognizer,
        Settings $userSettings,
        $visitStandardLength,
        $trackerAlwaysNewVisitor
    ) {
        $this->eventDispatcher = $eventDispatcher;
        $this->visitorRecognizer = $visitorRecognizer;
        $this->userSettings = $userSettings;
        $this->visitStandardLength = $visitStandardLength;
        $this->trackerAlwaysNewVisitor = $trackerAlwaysNewVisitor;
    }

    public function processRequestParams(VisitProperties $visitProperties, Request $request)
    {
        // the IP is needed by isExcluded() and GoalManager->recordGoals()
        $visitProperties->setProperty('location_ip', $request->getIp());

        $excluded = new VisitExcluded($request);
        $isExcluded = $excluded->isExcluded();
        $request->setMetadata('CoreHome', 'isVisitExcluded', $isExcluded);

        if ($isExcluded) {
            return true;
        }

        $privacyConfig = new PrivacyManagerConfig($request->getIdSiteIfExists());

        if ($privacyConfig->randomizeConfigId) {
            // always new visit when randomising config id
            $request->setMetadata('CoreHome', 'visitorId', $this->userSettings->getRandomConfigId());
            $request->setMetadata('CoreHome', 'isVisitorKnown', false);
            $request->setMetadata('CoreHome', 'isNewVisit', true);
            $request->setMetadata('CoreHome', 'lastKnownVisit', false);

            return false;
        }

        $ip = $request->getIpString();
        if ($privacyConfig->useAnonymizedIpForVisitEnrichment) {
            $ip = $visitProperties->getProperty('location_ip');
        }

        // visitor recognition
        $visitorId = $this->userSettings->getConfigId($request, $ip);
        $request->setMetadata('CoreHome', 'visitorId', $visitorId);

        $isKnown = $this->visitorRecognizer->findKnownVisitor($visitorId, $visitProperties, $request);
        $request->setMetadata('CoreHome', 'isVisitorKnown', $isKnown);

        // set before isVisitNew() runs: deciding whether a request names the same person needs
        // the consent the recognised visit holds, and it is read back from here
        $request->setMetadata('CoreHome', 'lastKnownVisit', $this->visitorRecognizer->getLastKnownVisit());

        $isNewVisit = $this->isVisitNew($visitProperties, $request, $this->visitorRecognizer->getLastKnownVisit());
        $request->setMetadata('CoreHome', 'isNewVisit', $isNewVisit);

        if (!$isNewVisit) { // only copy over known visitor's information, if this is for an ongoing visit
            $this->visitorRecognizer->updateVisitPropertiesFromLastVisitRow($visitProperties);
        }

        return false;
    }

    public function afterRequestProcessed(VisitProperties $visitProperties, Request $request)
    {
        $ip = $visitProperties->getProperty('location_ip');

        // consent only counts on a site measuring consent-aware analytics, so every other site
        // skips the question without building a visitor for it
        $hasConsent = false;

        if ($request->measuresConsentAwareAnalytics()) {
            $visitor = Visitor::makeFromVisitProperties($visitProperties, $request);
            $action = $request->getMetadata('Actions', 'action');
            $hasConsent = Consent::visitConsentApplies($request, $visitor, $action);

            $idSite = (int) $request->getIdSiteIfExists();

            // Where consent lifts a policy's anonymisation of the IP, start from this request's IP
            // rather than the one stored on the visit, see VisitIp::onExistingVisit()
            if (
                $hasConsent
                && VisitIp::isAnonymisationLiftedByConsent($idSite)
                && (
                    $request->getMetadata('CoreHome', 'isNewVisit')
                    || Consent::isBroughtIntoVisitBy($request, $visitor, $action)
                )
                && $this->isFromTheStoredAddress($request->getIp(), $ip, $idSite)
            ) {
                $ip = $request->getIp();
                // a new visit is measured from it anyway; an existing one has it written again
                $request->setMetadata('CoreHome', VisitIp::TAKEN_AGAIN_METADATA, !$request->getMetadata('CoreHome', 'isNewVisit'));
            }
        }

        /**
         * Triggered after visits are tested for exclusion so plugins can modify the IP address
         * persisted with a visit.
         *
         * This event is primarily used by the **PrivacyManager** plugin to anonymize IP addresses.
         *
         * @param string &$ip The visitor's IP address.
         * @param int $idSite The site ID we're tracking the visit for.
         * @param bool $hasConsent Whether the visit has the visitor's consent, on a site that
         *                         measures consent-aware analytics.
         */
        $this->eventDispatcher->postEvent(
            'Tracker.setVisitorIp',
            [&$ip, (int) $request->getIdSiteIfExists(), $hasConsent]
        );

        $visitProperties->setProperty('location_ip', $ip);

        return false;
    }

    /**
     * Whether this request comes from the address the visit's IP was stored from. The stored IP
     * was masked as the policy requires, so this request's IP is masked the same way to compare
     * them.
     *
     * A request from another address - one a server sends on the visitor's behalf without `cip`,
     * say - does not replace the visitor's address with its own. A visitor whose own address
     * changed during the visit keeps the masked one.
     *
     * Where the mask covers the whole address, no request can be told apart from another one, so
     * none matches: the visit keeps the masked address, consent or not, unless the request's IP is
     * the stored one exactly, as for a visitor seen for the first time.
     *
     * @param string $requestIp binary
     * @param mixed $storedIp binary
     */
    private function isFromTheStoredAddress(string $requestIp, $storedIp, int $idSite): bool
    {
        if ($requestIp === $storedIp) {
            return true;
        }

        // A mask covering the whole address leaves nothing to compare, and every address would
        // match. Decided from the setting the IP is masked with, as the masked bytes alone do not
        // tell: an IPv4 address mapped into IPv6 keeps its ::ffff: prefix.
        $privacyConfig = new PrivacyManagerConfig($idSite);
        if ($privacyConfig->ipAnonymizerEnabled && (int) $privacyConfig->ipAddressMaskLength >= 4) {
            return false;
        }

        $maskedIp = $requestIp;
        (new IPAnonymizer())->setVisitorIpAddress($maskedIp, $idSite);

        return $maskedIp === $storedIp;
    }

    /**
     * Determines if the current action should be treated as the start of a new visit or
     * an action in an existing visit.
     *
     * Note: public only for tests.
     *
     * @param VisitProperties $visitProperties The current visit/visitor information.
     * @return bool
     */
    public function isVisitNew(VisitProperties $visitProperties, Request $request, $lastKnownVisit)
    {
        $isKnown = $request->getMetadata('CoreHome', 'isVisitorKnown');
        if (!$isKnown) {
            return true;
        }

        $isNewVisitForced = $request->getParam('new_visit');
        $isNewVisitForced = !empty($isNewVisitForced);
        if ($isNewVisitForced) {
            Common::printDebug("-> New visit forced: &new_visit=1 in request");
            return true;
        }

        if ($this->trackerAlwaysNewVisitor) {
            Common::printDebug("-> New visit forced: Debug.tracker_always_new_visitor = 1 in config.ini.php");
            return true;
        }

        $isLastActionInTheSameVisit = $this->isLastActionInTheSameVisit($visitProperties, $request, $lastKnownVisit);
        if (!$isLastActionInTheSameVisit) {
            Common::printDebug("Visitor detected, but last action was more than 30 minutes ago...");

            return true;
        }

        $wasLastActionYesterday = $this->wasLastActionNotToday($visitProperties, $request, $lastKnownVisit);
        $forceNewVisitAtMidnight = TrackerConfig::getBoolConfigValue('create_new_visit_after_midnight', false, $request->getIdSiteIfExists());

        if ($wasLastActionYesterday && $forceNewVisitAtMidnight) {
            Common::printDebug("Visitor detected, but last action was yesterday...");

            return true;
        }

        if (!$this->lastUserIdWasSetAndDoesMatch($visitProperties, $request)) {
            Common::printDebug("Visitor detected, but last user_id does not match...");
            return true;
        }

        return false;
    }

    /**
     * Returns true if the last action was done within the standard visit length.
     * @return bool
     */
    protected function isLastActionInTheSameVisit(VisitProperties $visitProperties, Request $request, $lastKnownVisit)
    {
        $lastActionTime = $this->getLastKnownActionTime($visitProperties, $lastKnownVisit);

        return isset($lastActionTime)
            && false !== $lastActionTime
            && ($lastActionTime > ($request->getCurrentTimestamp() - $this->visitStandardLength));
    }

    /**
     * Returns true if the last action was not today.
     * @return bool
     */
    private function wasLastActionNotToday(VisitProperties $visitProperties, Request $request, $lastKnownVisit)
    {
        $lastActionTime = $this->getLastKnownActionTime($visitProperties, $lastKnownVisit);

        if (empty($lastActionTime)) {
            return false;
        }

        $idSite = $request->getIdSite();
        $timezone = $this->getTimezoneForSite($idSite);

        if (empty($timezone)) {
            throw new UnexpectedWebsiteFoundException('An unexpected website was found, check idSite in the request');
        }

        $date = Date::factory((int)$lastActionTime, $timezone);
        $now = $request->getCurrentTimestamp();
        $now = Date::factory((int)$now, $timezone);

        return $date->toString() !== $now->toString();
    }

    private function getTimezoneForSite($idSite) // TODO: duplicate function in Visit
    {
        try {
            $site = Cache::getCacheWebsiteAttributes($idSite);
        } catch (UnexpectedWebsiteFoundException $e) {
            return null;
        }

        if (!empty($site['timezone'])) {
            return $site['timezone'];
        }

        return null;
    }

    /**
     * Returns the last action time for the last recorded visit of this visitor, or if the visitor is new,
     * the current request's timestamp.
     *
     * @param $lastKnownVisit
     * @return false|int|mixed
     */
    private function getLastKnownActionTime(VisitProperties $visitProperties, $lastKnownVisit)
    {
        if (isset($lastKnownVisit['visit_last_action_time'])) {
            return strtotime($lastKnownVisit['visit_last_action_time']);
        }

        return $visitProperties->getProperty('visit_last_action_time');
    }

    /**
     * Returns true if the last user_id did not change.
     * @return bool
     */
    protected function lastUserIdWasSetAndDoesMatch(VisitProperties $visitProperties, Request $request)
    {
        $lastUserId = $visitProperties->getProperty('user_id');

        if (empty($lastUserId)) {
            return true;
        }

        // Read against the consent the visit holds, which is the same answer that decides
        // whether the User ID is recorded. Judging it on this request's own flag instead would
        // withhold the User ID here while the dimension went on to store it, so a request
        // naming a different person would be taken for the same one and relabel their visit.
        //
        // It is read from the row the recognizer found rather than from the visit properties:
        // only idvisitor and user_id have been copied into those by this point, the rest
        // arriving later with updateVisitPropertiesFromLastVisitRow(). That row is taken from
        // the request metadata rather than a parameter of its own, so this method keeps the
        // signature a plugin replacing this processor may already be overriding.
        $lastKnownVisit = $request->getMetadata('CoreHome', 'lastKnownVisit');
        $lastVisitConsent = is_array($lastKnownVisit) ? ($lastKnownVisit['consent'] ?? 0) : 0;

        $visitHasConsent = $request->hasConsent()
            || (
                $request->measuresConsentAwareAnalytics()
                && Consent::CONSENT_GIVEN === (int) $lastVisitConsent
            );

        $currentUserId = $request->getForcedUserIdForConsent($visitHasConsent);

        if (empty($currentUserId)) {
            return true;
        }

        return $lastUserId === $currentUserId;
    }
}
