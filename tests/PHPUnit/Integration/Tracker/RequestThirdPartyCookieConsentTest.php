<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

declare(strict_types=1);

namespace Piwik\Tests\Integration\Tracker;

use Piwik\Config;
use Piwik\Cookie;
use Piwik\Plugins\PrivacyManager\Settings\ConsentAwareAnalytics;
use Piwik\Policy\CnilPolicy;
use Piwik\Policy\PolicyManager;
use Piwik\Tests\Framework\Fixture;
use Piwik\Tests\Framework\TestCase\IntegrationTestCase;
use Piwik\SettingsServer;
use Piwik\Tracker\Cache;
use Piwik\Tracker\Config\ThirdPartyCookies;
use Piwik\Tracker\Request;
use Piwik\Tracker\Visit;

/**
 * Consent does not lift a compliance policy's "third-party cookies disabled" requirement, unlike
 * the other restrictions consent-aware analytics relaxes.
 *
 * The cookie could not be read back to recognise a consenting visitor without their visitor ID
 * changing with the consent a request reports. Written but not read, its only effect would be to
 * link the visitor on the instance's other websites. So it stays off for every visitor of a
 * website whose policy keeps it off, whether or not they consented.
 *
 * @group Core
 * @group Tracker
 */
class RequestThirdPartyCookieConsentTest extends IntegrationTestCase
{
    private const FIRST_PARTY_ID = '1111111111111111';
    private const SHARED_COOKIE_ID = 'abcdefabcdefabcd';

    /** @var int */
    private $idSite;

    /** @var array<string, mixed> */
    private $trackerConfigBackup;

    public function setUp(): void
    {
        parent::setUp();

        $this->idSite = Fixture::createWebsite('2024-01-01 00:00:00', 0, 'Third-party cookie consent', 'http://example.com');
        $this->trackerConfigBackup = Config::getInstance()->Tracker;
        unset($_COOKIE['_pk_uid']);
    }

    public function tearDown(): void
    {
        PolicyManager::setPolicyActiveStatus(CnilPolicy::class, false, $this->idSite);
        Config::getInstance()->Tracker = $this->trackerConfigBackup;
        unset($_COOKIE['_pk_uid']);
        Cache::deleteTrackerCache();

        parent::tearDown();
    }

    /**
     * @dataProvider getWriteCases
     */
    public function testConsentDoesNotWriteTheCookieWhereAPolicyKeepsItOff(
        bool $policy,
        ?bool $optedInForTheInstance,
        array $consentParam,
        bool $expectWritten
    ): void {
        $this->prepare($policy, $optedInForTheInstance);

        $request = $this->buildCapturingRequest($consentParam);
        $this->trackWith($request);

        $this->assertSame($expectWritten ? [self::FIRST_PARTY_ID] : [], $request->savedCookieValues);
    }

    /**
     * @return iterable<string, array{bool, ?bool, array<string, string>, bool}>
     */
    public function getWriteCases(): iterable
    {
        $consent = ['consent' => '1'];

        // policy, consent-aware analytics (null: off, false: for the site, true: for the instance)
        yield 'policy, opted in for the site, consent' => [true, false, $consent, false];
        yield 'policy, opted in for the instance, consent' => [true, true, $consent, false];
        yield 'policy, opted in for the site, no consent' => [true, false, [], false];
        yield 'policy, not opted in, consent' => [true, null, $consent, false];
        // the admin's own value still applies wherever no policy keeps the cookie off
        yield 'no policy, opted in for the site, consent' => [false, false, $consent, true];
        yield 'no policy, not opted in, no consent' => [false, null, [], true];
    }

    /**
     * A visitor's identifier does not change with the consent a request reports, so a cookie the
     * visitor already has from another website is not used to recognise them here.
     */
    public function testConsentDoesNotRecogniseTheVisitorByTheCookieWhereAPolicyKeepsItOff(): void
    {
        $this->prepare(true, false);
        $this->setExistingThirdPartyCookie(self::SHARED_COOKIE_ID);

        $withConsent = $this->buildRequest(['consent' => '1']);
        $withoutConsent = $this->buildRequest([]);

        $this->assertTrue($withConsent->hasConsent());
        $this->assertSame(self::FIRST_PARTY_ID, bin2hex((string) $withConsent->getVisitorId()));
        $this->assertSame(self::FIRST_PARTY_ID, bin2hex((string) $withoutConsent->getVisitorId()));
    }

    /**
     * Positive control: without a policy, the shared cookie recognises the visitor as before.
     */
    public function testTheCookieStillRecognisesTheVisitorWhereNoPolicyKeepsItOff(): void
    {
        $this->prepare(false, false);
        $this->setExistingThirdPartyCookie(self::SHARED_COOKIE_ID);

        $request = $this->buildRequest(['consent' => '1']);

        $this->assertSame(self::SHARED_COOKIE_ID, bin2hex((string) $request->getVisitorId()));
    }

    /**
     * The compliance page stores an enforcement state for third-party cookies per website. A
     * tracking request reads it through the tracker-mode settings cache.
     *
     * @dataProvider getStoredEnforcementCases
     */
    public function testAStoredEnforcementStateDecidesWhetherTheCookieIsWritten(
        bool $policy,
        bool $enforced,
        bool $expectWritten
    ): void {
        $this->prepare($policy, null);
        ThirdPartyCookies::setEnforced($enforced, $this->idSite);
        Cache::deleteTrackerCache();

        $request = $this->buildCapturingRequest([]);
        SettingsServer::setIsTrackerApiRequest();
        try {
            $this->trackWith($request);
        } finally {
            SettingsServer::setIsNotTrackerApiRequest();
        }

        $this->assertSame($expectWritten ? [self::FIRST_PARTY_ID] : [], $request->savedCookieValues);
    }

    /**
     * @return iterable<string, array{bool, bool, bool}>
     */
    public function getStoredEnforcementCases(): iterable
    {
        // policy, enforcement state stored for the website, cookie written
        yield 'no policy, enforced for the website' => [false, true, false];
        yield 'policy, not enforced for the website' => [true, false, true];
    }

    /**
     * @param bool|null $optedInForTheInstance null: not opted in, false: for the site, true: for the instance
     */
    private function prepare(bool $policy, ?bool $optedInForTheInstance): void
    {
        $tracker = Config::getInstance()->Tracker;
        $tracker['use_third_party_id_cookie'] = 1;
        Config::getInstance()->Tracker = $tracker;

        PolicyManager::setPolicyActiveStatus(CnilPolicy::class, $policy, $this->idSite);

        if (null !== $optedInForTheInstance) {
            ConsentAwareAnalytics::setEnabled(true, $optedInForTheInstance ? null : $this->idSite);
        }

        Cache::deleteTrackerCache();
    }

    private function setExistingThirdPartyCookie(string $idVisitor): void
    {
        $cookie = new Cookie('_pk_uid');
        // the cookie is keyed by position, as Request::setThirdPartyCookie() writes it
        $cookie->set('0', $idVisitor);
        $_COOKIE['_pk_uid'] = $cookie->generateContentString();
    }

    /**
     * @param array<string, string> $params
     */
    private function buildRequest(array $params): Request
    {
        return new Request(array_merge($this->getBaseParams(), $params));
    }

    /**
     * @param array<string, string> $params
     */
    private function buildCapturingRequest(array $params): ThirdPartyCookieCapturingRequest
    {
        return new ThirdPartyCookieCapturingRequest(array_merge($this->getBaseParams(), $params));
    }

    /**
     * @return array<string, string>
     */
    private function getBaseParams(): array
    {
        return [
            'idsite' => (string) $this->idSite,
            'rec' => '1',
            'url' => 'http://example.com/landing',
            '_id' => self::FIRST_PARTY_ID,
        ];
    }

    private function trackWith(Request $request): void
    {
        $visit = new Visit();
        $visit->setRequest($request);
        $visit->handle();
    }
}

/**
 * Records the value each third-party cookie would be saved with, instead of sending it.
 */
class ThirdPartyCookieCapturingRequest extends Request
{
    /** @var list<string> */
    public $savedCookieValues = [];

    protected function makeThirdPartyCookieUID()
    {
        $request = $this;

        return new class ($this->getCookieName(), $this->getCookieExpire(), $this->getCookiePath(), $request) extends Cookie {
            /** @var ThirdPartyCookieCapturingRequest */
            private $request;

            public function __construct($name, $expire, $path, ThirdPartyCookieCapturingRequest $request)
            {
                parent::__construct($name, $expire, $path);
                $this->request = $request;
            }

            public function save($sameSite = null)
            {
                $this->request->savedCookieValues[] = (string) $this->get(0);
            }
        };
    }
}
