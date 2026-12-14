<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\Feedback\tests\Fixtures;

use Piwik\Config;
use Piwik\CronArchive;
use Piwik\Date;
use Piwik\Tests\Framework\Fixture;
use Piwik\Tracker\Cache;

/**
 * Two websites with archived visits: website 1 has 3 visits of 2 page views on 2026-11-02, website 2
 * has 2 visits of one page view on 2026-11-03.
 */
class SurveyCampaignMetricsFixture extends Fixture
{
    public $dateTime = '2026-11-02 00:00:00';

    public function setUp(): void
    {
        parent::setUp();

        self::createSuperUser(true);
        $idSite1 = self::createWebsite('2026-01-01 00:00:00');
        $idSite2 = self::createWebsite('2026-01-01 00:00:00');
        Cache::deleteTrackerCache();

        for ($visit = 0; $visit < 3; $visit++) {
            $this->trackVisit($idSite1, '2026-11-02 1' . $visit . ':00:00', 2);
        }
        for ($visit = 0; $visit < 2; $visit++) {
            $this->trackVisit($idSite2, '2026-11-03 1' . $visit . ':00:00', 1);
        }

        $general = Config::getInstance()->General;
        $general['enable_browser_archiving_triggering'] = 0;
        $general['browser_archiving_disabled_enforce'] = 1;
        Config::getInstance()->General = $general;
        (new CronArchive())->main();
    }

    private function trackVisit(int $idSite, string $dateTime, int $pageViews): void
    {
        $tracker = self::getTracker($idSite, $dateTime, true, true);
        $tracker->setTokenAuth(self::getTokenAuth());
        $tracker->setNewVisitorId();

        for ($pageView = 0; $pageView < $pageViews; $pageView++) {
            $tracker->setForceVisitDateTime(Date::factory($dateTime)->addPeriod($pageView, 'minute')->getDatetime());
            $tracker->setUrl('https://example.org/page-' . $pageView);
            self::checkResponse($tracker->doTrackPageView('Page ' . $pageView));
        }
    }
}
