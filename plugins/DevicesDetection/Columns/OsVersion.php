<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\DevicesDetection\Columns;

use Piwik\Plugins\CoreHome\Columns\Consent;
use Piwik\Plugins\DevicesDetection\DevicesDetection;
use Piwik\Tracker\Request;
use Piwik\Tracker\Visitor;
use Piwik\Tracker\Action;

class OsVersion extends Base
{
    protected $columnName = 'config_os_version';
    protected $columnType = 'VARCHAR( 100 ) CHARACTER SET utf8 COLLATE utf8_general_ci NULL DEFAULT NULL';
    protected $nameSingular = 'DevicesDetection_ColumnOperatingSystemVersion';
    protected $namePlural = 'DevicesDetection_OperatingSystemVersions';
    protected $segmentName = 'operatingSystemVersion';
    protected $acceptValues = 'XP, 7, 2.3, 5.1, ...';
    protected $type = self::TYPE_TEXT;

    /**
     * @param Action|null $action
     * @return mixed
     */
    public function onNewVisit(Request $request, Visitor $visitor, $action)
    {
        return $this->detectOsVersion($request, Consent::visitHasConsent($request, $visitor));
    }

    /**
     * Replaces the major-only version stored for a visit measured without consent with the full
     * version detected from the request that brings the visitor's consent to it.
     *
     * @param Action|null $action
     * @return mixed
     */
    public function onExistingVisit(Request $request, Visitor $visitor, $action)
    {
        $idSite = $request->getIdSiteIfExists();

        if (
            !DevicesDetection::shouldOnlyStoreMajorVersions($idSite)
            || !$this->isWithheldDetectedFrom($request, $visitor, $action)
        ) {
            return false;
        }

        $osVersion = $this->detectOsVersion($request, true);

        // A user agent can report an older major version than the client hints the visit was
        // measured with (Windows 11 reports itself as 10), so without client hints of its own the
        // request does not replace a major version they revealed.
        if (
            empty($request->getClientHints())
            && explode('.', (string) $osVersion, 2)[0]
                !== explode('.', (string) $visitor->getImmutableVisitorColumn('config_os_version'), 2)[0]
        ) {
            return false;
        }

        return $osVersion;
    }

    /**
     * @return mixed
     */
    private function detectOsVersion(Request $request, bool $hasConsent)
    {
        $parser    = $this->getUAParser($request->getUserAgent(), $request->getClientHints());

        $osVersion = $parser->getOs('version');

        if (DevicesDetection::shouldOnlyStoreMajorVersions($request->getIdSiteIfExists(), $hasConsent)) {
            return explode('.', $osVersion, 2)[0];
        }
        return $osVersion;
    }
}
