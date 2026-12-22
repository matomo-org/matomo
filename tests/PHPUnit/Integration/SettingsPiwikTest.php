<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Tests\Integration;

use Piwik\Access;
use Piwik\Auth;
use Piwik\AuthResult;
use Piwik\Common;
use Piwik\Config;
use Piwik\Container\StaticContainer;
use Piwik\Option;
use Piwik\SettingsPiwik;
use Piwik\Tests\Framework\TestCase\IntegrationTestCase;

/**
 * getPiwikUrl() only writes the option while core is dispatching a web request, which needs a
 * constant that cannot be undefined again, so every test runs in its own process.
 *
 * @group Core
 * @group SettingsPiwik
 * @group SettingsPiwikTest
 */
class SettingsPiwikTest extends IntegrationTestCase
{
    private const STORED_URL = 'https://stored.example.org/';

    public function getRequestsForStoredUrl(): array
    {
        return [
            'canonical path' => ['/analytics/index.php?module=CoreHome', 'http://example.org/analytics/'],
            'double slash' => ['/analytics//index.php?module=CoreHome', 'http://example.org/analytics/'],
            'triple slash' => ['/analytics///index.php?module=CoreHome', self::STORED_URL],
            'non-canonical path' => ['/x//../index.php?module=CoreHome', self::STORED_URL],
            'invalid escape split by the cron path strip' => ['/x/%2/misc/crone/index.php', self::STORED_URL],
            'cron script' => ['/misc/cron/archive.php', 'http://example.org/'],
            'non-canonical path with nothing stored' => ['/x//../index.php?module=CoreHome', false, null],
        ];
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     * @dataProvider getRequestsForStoredUrl
     */
    public function testGetPiwikUrlOnlyStoresTheUrlOfACanonicalRequestPath(
        string $requestUri,
        string|false $expectedStoredUrl,
        ?string $storedUrl = self::STORED_URL
    ): void {
        $this->setUpWebRequest($requestUri, $storedUrl);
        $this->authenticate(new AuthResult(AuthResult::SUCCESS_SUPERUSER_AUTH_CODE, 'superUserLogin', 'token'));

        SettingsPiwik::getPiwikUrl();

        $this->assertStoredUrl($expectedStoredUrl);
    }

    public function getUsersForStoredUrl(): array
    {
        return [
            'superuser' => [
                new AuthResult(AuthResult::SUCCESS_SUPERUSER_AUTH_CODE, 'superUserLogin', 'token'),
                false,
                'http://example.org/analytics/',
            ],
            'superuser with a token limited to view access' => [
                new AuthResult(AuthResult::SUCCESS_SUPERUSER_AUTH_CODE, 'superUserLogin', 'token', ['token_access_level' => 'view']),
                false,
                self::STORED_URL,
            ],
            'user without superuser access' => [
                new AuthResult(AuthResult::SUCCESS, 'someUser', 'token'),
                false,
                self::STORED_URL,
            ],
            'anonymous' => [
                new AuthResult(AuthResult::SUCCESS, 'anonymous', 'anonymous'),
                false,
                self::STORED_URL,
            ],
            'anonymous with superuser access granted by code' => [
                new AuthResult(AuthResult::SUCCESS, 'anonymous', 'anonymous'),
                true,
                self::STORED_URL,
            ],
        ];
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     * @dataProvider getUsersForStoredUrl
     */
    public function testGetPiwikUrlOnlyStoresTheUrlForAnAuthenticatedSuperUser(
        AuthResult $authResult,
        bool $runAsSuperUser,
        string $expectedStoredUrl
    ): void {
        $this->setUpWebRequest('/analytics/index.php?module=CoreHome', self::STORED_URL);
        $this->authenticate($authResult);

        $url = $runAsSuperUser
            ? Access::doAsSuperUser(fn() => SettingsPiwik::getPiwikUrl())
            : SettingsPiwik::getPiwikUrl();

        $this->assertSame('http://example.org/analytics/', $url);
        $this->assertStoredUrl($expectedStoredUrl);
    }

    private function setUpWebRequest(string $requestUri, ?string $storedUrl): void
    {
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
    }

    private function authenticate(AuthResult $authResult): void
    {
        $auth = $this->createMock(Auth::class);
        $auth->method('authenticate')->willReturn($authResult);

        $access = new Access(new Access\RolesProvider(), new Access\CapabilitiesProvider());
        StaticContainer::getContainer()->set(Access::class, $access);
        $this->assertTrue($access->reloadAccess($auth));
    }

    private function assertStoredUrl(string|false $expectedStoredUrl): void
    {
        Option::clearCache();
        $this->assertSame($expectedStoredUrl, Option::get(SettingsPiwik::OPTION_PIWIK_URL));
    }
}
