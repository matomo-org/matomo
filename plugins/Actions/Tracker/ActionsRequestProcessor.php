<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\Actions\Tracker;

use Piwik\Common;
use Piwik\Container\StaticContainer;
use Piwik\Log\LoggerInterface;
use Piwik\Plugins\CoreHome\Columns\Consent;
use Piwik\Tracker;
use Piwik\Tracker\Action;
use Piwik\Tracker\Request;
use Piwik\Tracker\RequestProcessor;
use Piwik\Tracker\Visit\VisitProperties;
use Piwik\Tracker\Visitor;

/**
 * Handles actions detection and recording during tracker requests.
 *
 * ## Request Metadata
 *
 * This RequestProcessor exposes the following metadata for the **Actions** plugin:
 *
 * **action**: Contains the `Action` instance that represents the action being tracked for
 *             the current tracking request.
 *
 *             Set in `processRequestParams()`.
 *
 *             Other RequestProcessors can unset this value to skip actions recording or
 *             change the value to change how they are recorded.
 *
 * **idReferrerActionUrl**: The idaction of the URL action that is the referrer for the action
 *                          being tracked.
 *
 *                          Set in `processRequestParams()`.
 *
 *                          Can be changed/unset to change the current action's referrer action.
 *
 * **idReferrerActionName**: The idaction of the name action that is the referrer for the action
 *                           being tracked.
 *
 *                           Set in `processRequestParams()`.
 *
 *                           Can be changed/unset to change the current action's referrer action.
 */
class ActionsRequestProcessor extends RequestProcessor
{
    public function processRequestParams(VisitProperties $visitProperties, Request $request)
    {
        // normal page view, potentially triggering a URL matching goal
        $action = Action::factory($request);
        $action->writeDebugInfo();

        $request->setMetadata('Actions', 'action', $action);

        // save the exit actions of the last action in this visit as the referrer actions for the action being tracked.
        // when the visit is updated, these columns will be changed, so we have to do this before recordLogs
        $request->setMetadata(
            'Actions',
            'idReferrerActionUrl',
            $visitProperties->getProperty('visit_exit_idaction_url')
        );
        $request->setMetadata(
            'Actions',
            'idReferrerActionName',
            $visitProperties->getProperty('visit_exit_idaction_name')
        );

        return false;
    }

    public function afterRequestProcessed(VisitProperties $visitProperties, Request $request)
    {
        /** @var Action $action */
        $action = $request->getMetadata('Actions', 'action');

        if (!empty($action)) { // other plugins can unset the action if they want
            // the URL was cleaned for the consent the request reports, before its visit was known.
            // Consent only counts on a site measuring consent-aware analytics, so every other site
            // skips the question without building a visitor for it, as VisitRequestProcessor does
            if ($request->measuresConsentAwareAnalytics()) {
                $visitor = Visitor::makeFromVisitProperties($visitProperties, $request);
                $action->cleanActionUrlForConsent(Consent::visitConsentApplies($request, $visitor, $action));
            }

            $action->loadIdsFromLogActionTable();
        }

        return false;
    }

    public function recordLogs(VisitProperties $visitProperties, Request $request)
    {
        /** @var Action $action */
        $action = $request->getMetadata('Actions', 'action');

        if (
            $action !== null
            && !$request->getMetadata('CoreHome', 'visitorNotFoundInDb')
        ) {
            $idReferrerActionUrl = 0;
            $idReferrerActionName = 0;

            if (!$request->getMetadata('CoreHome', 'isNewVisit')) {
                $idReferrerActionUrl = $request->getMetadata('Actions', 'idReferrerActionUrl');
                $idReferrerActionName = $request->getMetadata('Actions', 'idReferrerActionName');
            }

            $visitor = Visitor::makeFromVisitProperties($visitProperties, $request);
            $action->record($visitor, $idReferrerActionUrl, $idReferrerActionName);
        }

        if (
            !$request->getMetadata('CoreHome', 'visitorNotFoundInDb')
            && PageViewTimeWriter::isEnabled($request->getIdSiteIfExists())
        ) {
            try {
                // Also runs when $action is null (pings), so the active row keeps accumulating.
                (new PageViewTimeWriter())->write($action, $visitProperties, $request);
            } catch (\Throwable $e) {
                // Inside a bulk / queued-tracking transaction the error may have rolled back
                // everything written so far (e.g. a deadlock), so carrying on would save the rest
                // of the batch on its own. Let the handler fail the batch whole instead.
                if (Tracker::getDatabase()->isInTransaction()) {
                    throw $e;
                }

                // Best-effort: a missing row falls back to the legacy path at archive time, so
                // a failure here must never abort the visit update or the later processors.
                // Reached e.g. when core:update has not yet created the table after a deploy.
                StaticContainer::get(LoggerInterface::class)->warning(
                    'Failed to record accurate page view time: {exception}',
                    ['exception' => $e]
                );
                Common::printDebug('PageViewTimeWriter failed: ' . $e->getMessage());
            }
        }
    }
}
