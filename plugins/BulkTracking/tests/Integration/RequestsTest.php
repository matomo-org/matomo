<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\BulkTracking\tests\Integration;

use Piwik\Container\StaticContainer;
use Piwik\NoAccessException;
use Piwik\Plugins\BulkTracking\Tracker\Requests;
use Piwik\Plugins\UsersManager\Model;
use Piwik\Tests\Framework\Fixture;
use Piwik\Tests\Framework\TestCase\IntegrationTestCase;
use Piwik\Tracker\Request;
use Piwik\Tracker\TrackerConfig;

/**
 * @group BulkTracking
 * @group RequestsTest
 * @group Plugins
 * @group Tracker
 */
class RequestsTest extends IntegrationTestCase
{
    /**
     * @var Requests
     */
    private $requests;

    public function setUp(): void
    {
        parent::setUp();

        Fixture::createWebsite('2014-01-02 03:04:05');

        $this->requests = new Requests();
    }

    public function tearDown(): void
    {
        // clean up your test here if needed

        parent::tearDown();
    }

    public function testRequiresAuthenticationShouldReturnTrueIfEnabled()
    {
        $oldConfig = TrackerConfig::getConfigValue('bulk_requests_require_authentication');
        TrackerConfig::setConfigValue('bulk_requests_require_authentication', 1);

        $this->assertTrue($this->requests->requiresAuthentication());

        TrackerConfig::setConfigValue('bulk_requests_require_authentication', $oldConfig);
    }

    public function testRequiresAuthenticationShouldReturnFalseIfDisabled()
    {
        $oldConfig = TrackerConfig::getConfigValue('bulk_requests_require_authentication');
        TrackerConfig::setConfigValue('bulk_requests_require_authentication', 0);

        $this->assertFalse($this->requests->requiresAuthentication());

        TrackerConfig::setConfigValue('bulk_requests_require_authentication', $oldConfig);
    }

    public function testAuthenticateRequestsShouldThrowAnExceptionIfTokenAuthIsEmpty()
    {
        $this->expectException(NoAccessException::class);
        $this->expectExceptionCode(401);
        $this->expectExceptionMessage('token_auth must be specified when using Bulk Tracking Import');

        $requests = array($this->buildDummyRequest());
        $this->requests->authenticateRequests($requests);
    }

    public function testAuthenticateRequestsShouldThrowAnExceptionIfAnyTokenAuthIsEmpty()
    {
        $this->expectException(NoAccessException::class);
        $this->expectExceptionCode(401);
        $this->expectExceptionMessage('token_auth must be specified when using Bulk Tracking Import');

        $requests = array($this->buildDummyRequest($this->getSuperUserToken()), $this->buildDummyRequest());
        $this->requests->authenticateRequests($requests);
    }

    public function testAuthenticateRequestsShouldThrowAnExceptionIfTokenIsNotValid()
    {
        $this->expectException(NoAccessException::class);
        $this->expectExceptionCode(403);
        $this->expectExceptionMessage('token_auth specified does not have Admin permission for idsite=1');

        $dummyToken = StaticContainer::get(Model::class)->generateRandomTokenAuth();
        $superUserToken = $this->getSuperUserToken();

        $requests = array($this->buildDummyRequest($superUserToken), $this->buildDummyRequest($dummyToken));
        $this->requests->authenticateRequests($requests);
    }

    public function testAuthenticateRequestsShouldNotFailIfAllTokensAreValid()
    {
        self::expectNotToPerformAssertions();

        $superUserToken = $this->getSuperUserToken();

        $requests = array($this->buildDummyRequest($superUserToken), $this->buildDummyRequest($superUserToken));
        $this->requests->authenticateRequests($requests);
    }

    public function testAuthenticateRequestsShouldNotFailIfEmptyRequestSetGiven()
    {
        self::expectNotToPerformAssertions();

        $this->requests->authenticateRequests(array());
    }

    public function testInitRequestsAndTokenAuthShouldAuthenticateRequestsWithTokenOfHttpRequestIfBodyHasNoToken()
    {
        $_POST['token_auth'] = $this->getSuperUserToken();

        try {
            $rawData = json_encode(array('requests' => array(array('idsite' => '1'), array('idsite' => '1'))));
            list($requests) = $this->requests->initRequestsAndTokenAuth($rawData);

            $this->assertCount(2, $requests);
            $this->assertTrue($requests[0]->isAuthenticated());
            $this->assertTrue($requests[1]->isAuthenticated());
        } finally {
            unset($_POST['token_auth']);
        }
    }

    private function getSuperUserToken()
    {
        Fixture::createSuperUser(false);
        return Fixture::getTokenAuth();
    }

    private function buildDummyRequest($token = false)
    {
        return new Request(array('idsite' => '1'), $token);
    }
}
