<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Tests\Integration;

use Piwik\Common;
use Piwik\Config;
use Piwik\Option;
use Piwik\SettingsPiwik;
use Piwik\Tests\Framework\TestCase\IntegrationTestCase;

/**
 * @group Core
 * @group SettingsPiwik
 * @group SettingsPiwikTest
 */
class SettingsPiwikTest extends IntegrationTestCase
{
    public function getRequestsForStoredUrl(): array
    {
        return [
            'canonical path' => ['/analytics/index.php?module=CoreHome', 'http://example.org/analytics/'],
            'double slash' => ['/analytics//index.php?module=CoreHome', 'http://example.org/analytics/'],
            'triple slash' => ['/analytics///index.php?module=CoreHome', 'https://stored.example.org/'],
            'non-canonical path' => ['/x//../index.php?module=CoreHome', 'https://stored.example.org/'],
            'invalid escape split by the cron path strip' => ['/x/%2/misc/crone/index.php', 'https://stored.example.org/'],
            'cron script' => ['/misc/cron/archive.php', 'http://example.org/'],
            'non-canonical path with nothing stored' => ['/x//../index.php?module=CoreHome', false, null],
        ];
    }

    /**
     * getPiwikUrl() only writes the option while core is dispatching a web request, which needs a
     * constant that cannot be undefined again.
     *
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     * @dataProvider getRequestsForStoredUrl
     */
    public function testGetPiwikUrlOnlyStoresTheUrlOfACanonicalRequestPath(
        string $requestUri,
        string|false $expectedStoredUrl,
        ?string $storedUrl = 'https://stored.example.org/'
    ): void {
        define('PIWIK_ENABLE_DISPATCH', true);
        Common::$isCliMode = false;
        Config::getInstance()->General['trusted_hosts'] = ['example.org'];
        $_SERVER['HTTP_HOST'] = 'example.org';
        $_SERVER['REQUEST_URI'] = $requestUri;
        if ($storedUrl === null) {
            Option::delete(SettingsPiwik::OPTION_PIWIK_URL);
        } else {
            Option::set(SettingsPiwik::OPTION_PIWIK_URL, $storedUrl);
        }

        SettingsPiwik::getPiwikUrl();

        Option::clearCache();
        $this->assertSame($expectedStoredUrl, Option::get(SettingsPiwik::OPTION_PIWIK_URL));
    }
}
