<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\PrivacyManager\tests\Integration\Tracker;

use Piwik\Common;
use Piwik\Option;
use Piwik\Plugins\PrivacyManager\Config;
use Piwik\Plugins\PrivacyManager\PrivacyManager;
use Piwik\Plugins\PrivacyManager\ReferrerAnonymizer;
use Piwik\Plugins\PrivacyManager\Settings\ConsentAwareAnalytics;
use Piwik\Plugins\PrivacyManager\Tracker\RequestProcessor;
use Piwik\Policy\CnilPolicy;
use Piwik\Policy\PolicyManager;
use Piwik\Tests\Framework\Fixture;
use Piwik\Tests\Framework\TestCase\IntegrationTestCase;
use Piwik\Tracker\Cache;
use Piwik\Tracker\Request;
use Piwik\Tracker\Visit\VisitProperties;

/**
 * @group PrivacyManager
 * @group RequestProcessorTest
 * @group RequestProcessor
 * @group Plugins
 */
class RequestProcessorTest extends IntegrationTestCase
{
    /**
     * @var Config
     */
    private $config;

    /**
     * @var RequestProcessor
     */
    private $requestProcessor;

    public function setUp(): void
    {
        parent::setUp();

        Option::set(PrivacyManager::OPTION_USERID_SALT, 'simpleuseridsalt1');
        Cache::clearCacheGeneral();

        $anonimiser = new ReferrerAnonymizer();

        $this->config = new Config();
        $this->requestProcessor = new RequestProcessor($this->config, $anonimiser);

        for ($i = 0; $i < 3; $i++) {
            Fixture::createWebsite('2014-01-01 02:03:04');
        }
    }

    public function testOnNewVisitAnonymiseReferrerByDefaultNothingAnonymised()
    {
        $visit = $this->makeReferrerVisitProperties(Common::REFERRER_TYPE_WEBSITE, 'https://www.foo.com/path/?bar=baz', 'foo.com', 'barbaz');
        $request = $this->makeRequest([]);
        $this->requestProcessor->onNewVisit($visit, $request);

        $this->assertVisitProperties($visit, Common::REFERRER_TYPE_WEBSITE, 'https://www.foo.com/path/?bar=baz', 'foo.com', 'barbaz');
    }

    public function testOnNewVisitAnonymiseReferrerByPath()
    {
        $this->config->anonymizeReferrer = ReferrerAnonymizer::EXCLUDE_PATH;
        $visit = $this->makeReferrerVisitProperties(Common::REFERRER_TYPE_WEBSITE, 'https://www.foo.com/path/?bar=baz', 'barbaz', 'foo.com');
        $request = $this->makeRequest([]);
        $this->requestProcessor->onNewVisit($visit, $request);

        $this->assertVisitProperties($visit, Common::REFERRER_TYPE_WEBSITE, 'https://www.foo.com/', '', 'foo.com');
    }

    public function testOnNewVisitAnonymiseReferrerWebsiteExcludeAll()
    {
        $this->config->anonymizeReferrer = ReferrerAnonymizer::EXCLUDE_ALL;
        $visit = $this->makeReferrerVisitProperties(Common::REFERRER_TYPE_WEBSITE, 'https://www.foo.com/path/?bar=baz', 'foo.com', 'barbaz');
        $request = $this->makeRequest([]);
        $this->requestProcessor->onNewVisit($visit, $request);

        $this->assertVisitProperties($visit, Common::REFERRER_TYPE_WEBSITE, '', '', '');
    }

    public function testOnNewVisitAnonymiseReferrerSearchExcludeAll()
    {
        $this->config->anonymizeReferrer = ReferrerAnonymizer::EXCLUDE_ALL;
        $visit = $this->makeReferrerVisitProperties(Common::REFERRER_TYPE_SEARCH_ENGINE, 'https://www.foo.com/path/?bar=baz', 'foo.com', 'barbaz');
        $request = $this->makeRequest([]);
        $this->requestProcessor->onNewVisit($visit, $request);

        $this->assertVisitProperties($visit, Common::REFERRER_TYPE_SEARCH_ENGINE, '', '', 'barbaz');
    }

    public function testOnExistingVisitAnonymiseReferrerByDefaultNothingAnonymised()
    {
        $this->config->anonymizeReferrer = ReferrerAnonymizer::EXCLUDE_NONE;
        $visit = $this->makeReferrerVisitProperties(Common::REFERRER_TYPE_WEBSITE, 'https://www.foo.com/path/?bar=baz', 'foo.com', 'barbaz');
        $request = $this->makeRequest([]);
        $update = $visit->getProperties();
        $this->requestProcessor->onExistingVisit($update, $visit, $request);

        $this->assertVisitProperties($update, Common::REFERRER_TYPE_WEBSITE, 'https://www.foo.com/path/?bar=baz', 'foo.com', 'barbaz');
    }

    public function testOnExistingVisitAnonymiseReferrerByPath()
    {
        $this->config->anonymizeReferrer = ReferrerAnonymizer::EXCLUDE_PATH;
        $visit = $this->makeReferrerVisitProperties(Common::REFERRER_TYPE_WEBSITE, 'https://www.foo.com/path/?bar=baz', 'barbaz', 'foo.com');
        $request = $this->makeRequest([]);
        $update = $visit->getProperties();
        $this->requestProcessor->onExistingVisit($update, $visit, $request);

        $this->assertVisitProperties($update, Common::REFERRER_TYPE_WEBSITE, 'https://www.foo.com/', '', 'foo.com');
    }

    public function testOnExistingVisitAnonymiseReferrerWebsiteExcludeAll()
    {
        $this->config->anonymizeReferrer = ReferrerAnonymizer::EXCLUDE_ALL;
        $visit = $this->makeReferrerVisitProperties(Common::REFERRER_TYPE_WEBSITE, 'https://www.foo.com/path/?bar=baz', 'foo.com', 'barbaz');
        $request = $this->makeRequest([]);
        $update = $visit->getProperties();
        $this->requestProcessor->onExistingVisit($update, $visit, $request);

        $this->assertVisitProperties($update, Common::REFERRER_TYPE_WEBSITE, '', '', '');
    }

    public function testOnExistingVisitAnonymiseReferrerSearchExcludeAll()
    {
        $this->config->anonymizeReferrer = ReferrerAnonymizer::EXCLUDE_ALL;
        $visit = $this->makeReferrerVisitProperties(Common::REFERRER_TYPE_SEARCH_ENGINE, 'https://www.foo.com/path/?bar=baz', 'foo.com', 'barbaz');
        $request = $this->makeRequest([]);
        $update = $visit->getProperties();
        $this->requestProcessor->onExistingVisit($update, $visit, $request);

        $this->assertVisitProperties($update, Common::REFERRER_TYPE_SEARCH_ENGINE, '', '', 'barbaz');
    }

    private function assertVisitProperties($visit, $expectedType, $expectedUrl, $expectedKeyword, $exectedName): void
    {
        if (is_array($visit)) {
            $visit = new VisitProperties($visit);
        }
        $this->assertEquals($expectedType, $visit->getProperty('referer_type'));
        $this->assertEquals($expectedUrl, $visit->getProperty('referer_url'));
        $this->assertEquals($expectedKeyword, $visit->getProperty('referer_keyword'));
        $this->assertEquals($exectedName, $visit->getProperty('referer_name'));
    }

    private function makeReferrerVisitProperties($type, $url, $keyword, $name)
    {
        $visit = new VisitProperties();
        $visit->setProperty('referer_type', $type);
        $visit->setProperty('referer_url', $url);
        $visit->setProperty('referer_keyword', $keyword);
        $visit->setProperty('referer_name', $name);
        return $visit;
    }

    public function testManipulateRequestEnabledButNoUserIdNorOrderIdSet()
    {
        $this->config->anonymizeUserId = true;
        $this->config->anonymizeOrderId = true;

        $request = $this->makeRequest(array('idsite' => '3'));
        $this->requestProcessor->manipulateRequest($request);

        $this->assertSame(array('idsite' => '3'), $request->getParams());
    }

    public function testManipulateRequestEnabledButEmptyValuesSet()
    {
        $this->config->anonymizeUserId = true;
        $this->config->anonymizeOrderId = true;

        $request = $this->makeRequest(array('idsite' => '3', 'uid' => '', 'ec_id' => ''));
        $this->requestProcessor->manipulateRequest($request);

        $this->assertSame(array('idsite' => '3', 'uid' => '', 'ec_id' => ''), $request->getParams());
    }

    public function testManipulateRequestAnonymizeUserIdOnly()
    {
        $this->config->anonymizeUserId = true;
        $this->config->anonymizeOrderId = false;

        $request = $this->makeRequest(array('idsite' => '3', 'uid' => 'foobar', 'ec_id' => 'baz'));
        $this->requestProcessor->manipulateRequest($request);

        $this->assertSame(array('idsite' => '3', 'uid' => '11d45007a54ea2dce76e57b9a1c2f0644b79687e', 'ec_id' => 'baz'), $request->getParams());
    }

    public function testManipulateRequestAnonymizeOrderIdOnly()
    {
        $this->config->anonymizeUserId = false;
        $this->config->anonymizeOrderId = true;

        $request = $this->makeRequest(array('idsite' => '3', 'uid' => 'foobar', 'ec_id' => 'baz'));
        $this->requestProcessor->manipulateRequest($request);

        $params = $request->getParams();
        $this->assertSame(40, strlen($params['ec_id']));
        $this->assertTrue(ctype_xdigit($params['ec_id']));
        unset($params['ec_id']);

        $this->assertSame(array('idsite' => '3', 'uid' => 'foobar'), $params);
    }

    public function testManipulateRequestAnonymizeOrderIdIsAlwaysDifferent()
    {
        $this->config->anonymizeUserId = false;
        $this->config->anonymizeOrderId = true;

        $request = $this->makeRequest(array('idsite' => '3', 'uid' => 'foobar', 'ec_id' => 'baz'));
        $this->requestProcessor->manipulateRequest($request);
        $params1 = $request->getParams();

        $request = $this->makeRequest(array('idsite' => '3', 'uid' => 'foobar', 'ec_id' => 'baz'));
        $this->requestProcessor->manipulateRequest($request);
        $params2 = $request->getParams();

        $this->assertNotSame($params1['ec_id'], $params2['ec_id']);
    }

    public function testManipulateRequestAnonymizeDisabled()
    {
        $this->config->anonymizeUserId = false;
        $this->config->anonymizeOrderId = false;

        $request = $this->makeRequest(array('idsite' => '3', 'uid' => 'foobar', 'ec_id' => 'baz'));
        $this->requestProcessor->manipulateRequest($request);

        $this->assertSame(array('idsite' => '3', 'uid' => 'foobar', 'ec_id' => 'baz'), $request->getParams());
    }

    /**
     * A request that never reaches afterRequestProcessed() - a bot request, or one aborted
     * before - keeps the order ID anonymised, consent or not.
     */
    public function testManipulateRequestAnonymisesTheOrderIdOfAConsentingRequestUnderAPolicy()
    {
        $this->enforcePolicyOnOptedInSite(3);

        $request = $this->makeRequest(['idsite' => '3', 'ec_id' => 'baz', 'consent' => '1']);
        $this->requestProcessor->manipulateRequest($request);

        $this->assertAnonymisedOrderId($request);
    }

    public function testAfterRequestProcessedRestoresTheOrderIdForAVisitThatConsented()
    {
        $this->enforcePolicyOnOptedInSite(3);

        $request = $this->makeRequest(['idsite' => '3', 'ec_id' => 'baz', 'consent' => '1']);
        $this->requestProcessor->manipulateRequest($request);
        $request->setMetadata('CoreHome', 'isNewVisit', true);

        $this->assertFalse($this->requestProcessor->afterRequestProcessed(new VisitProperties(), $request));

        $this->assertSame('baz', $request->getParam('ec_id'));
        $this->assertNull($request->getMetadata('PrivacyManager', 'originalOrderId'), 'the order ID should not be kept');
    }

    public function testAfterRequestProcessedKeepsTheOrderIdAnonymisedForAVisitWithoutConsent()
    {
        $this->enforcePolicyOnOptedInSite(3);

        $request = $this->makeRequest(['idsite' => '3', 'ec_id' => 'baz']);
        $this->requestProcessor->manipulateRequest($request);
        $request->setMetadata('CoreHome', 'isNewVisit', true);

        $this->assertFalse($this->requestProcessor->afterRequestProcessed(new VisitProperties(), $request));

        $this->assertAnonymisedOrderId($request);
        $this->assertNull($request->getMetadata('PrivacyManager', 'originalOrderId'), 'the order ID should not be kept');
    }

    /**
     * Only the anonymisation is undone: an order ID another processor changed after it is left as
     * that processor made it.
     */
    public function testAfterRequestProcessedLeavesAnOrderIdChangedSinceItWasAnonymised()
    {
        $this->enforcePolicyOnOptedInSite(3);

        $request = $this->makeRequest(['idsite' => '3', 'ec_id' => 'baz', 'consent' => '1']);
        $this->requestProcessor->manipulateRequest($request);
        $request->setParam('ec_id', 'changed by another processor');
        $request->setMetadata('CoreHome', 'isNewVisit', true);

        $this->requestProcessor->afterRequestProcessed(new VisitProperties(), $request);

        $this->assertSame('changed by another processor', $request->getParam('ec_id'));
    }

    /**
     * @dataProvider getOrderIdsThatAreNotKept
     */
    public function testManipulateRequestKeepsNoOrderIdThatIsNotRecordedAsSent(array $orderParams, array $expectedParams)
    {
        $this->enforcePolicyOnOptedInSite(3);

        $request = $this->makeRequest(['idsite' => '3', 'consent' => '1'] + $orderParams);
        $this->requestProcessor->manipulateRequest($request);
        $request->setMetadata('CoreHome', 'isNewVisit', true);
        $this->requestProcessor->afterRequestProcessed(new VisitProperties(), $request);

        $params = $request->getParams();
        if (isset($expectedParams['ec_id']) && 'hashed' === $expectedParams['ec_id']) {
            $this->assertAnonymisedOrderId($request);
            unset($params['ec_id'], $expectedParams['ec_id']);
        }

        $this->assertSame(['idsite' => '3', 'consent' => '1'] + $expectedParams, $params);
    }

    public function getOrderIdsThatAreNotKept(): iterable
    {
        yield 'no order ID' => [[], []];
        yield 'empty order ID' => [['ec_id' => ''], ['ec_id' => '']];
        // anonymised as it always was, and not restored to an ID that is not recorded as an order
        yield 'order ID 0' => [['ec_id' => '0'], ['ec_id' => 'hashed']];
    }

    public function testAnOrderIdAnonymisedTwiceIsStillRestoredAsSent()
    {
        $this->enforcePolicyOnOptedInSite(3);

        $request = $this->makeRequest(['idsite' => '3', 'ec_id' => 'baz', 'consent' => '1']);
        $this->requestProcessor->manipulateRequest($request);
        // QueuedTracking tracks the same Request again after a rolled back transaction
        $this->requestProcessor->manipulateRequest($request);
        $request->setMetadata('CoreHome', 'isNewVisit', true);

        $this->requestProcessor->afterRequestProcessed(new VisitProperties(), $request);

        $this->assertSame('baz', $request->getParam('ec_id'));
    }

    /**
     * A request tracked again once the first pass completed was already restored, so each pass
     * restores the order ID sent.
     */
    public function testAnOrderIdIsRestoredOnEachPassWhenTheWholeRequestIsTrackedAgain()
    {
        $this->enforcePolicyOnOptedInSite(3);
        $request = $this->makeRequest(['idsite' => '3', 'ec_id' => 'baz', 'consent' => '1']);

        foreach ([1, 2] as $pass) {
            $this->requestProcessor->manipulateRequest($request);
            $request->setMetadata('CoreHome', 'isNewVisit', true);
            $this->requestProcessor->afterRequestProcessed(new VisitProperties(), $request);

            $this->assertSame('baz', $request->getParam('ec_id'), 'pass ' . $pass);
        }
    }

    private function enforcePolicyOnOptedInSite(int $idSite): void
    {
        PolicyManager::setPolicyActiveStatus(CnilPolicy::class, true, $idSite);

        $measurable = ConsentAwareAnalytics::getMeasurableSetting($idSite);
        $measurable->setValue(true);
        $measurable->save();

        Cache::deleteTrackerCache();
    }

    private function assertAnonymisedOrderId(Request $request): void
    {
        $this->assertMatchesRegularExpression('/^[0-9a-f]{40}$/', $request->getParam('ec_id'));
    }

    private function makeRequest($request)
    {
        return new Request($request);
    }
}
