<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Tests\Unit\API;

use Exception;
use Piwik\API\ResponseBuilder;
use Piwik\Common;
use Piwik\Config;
use Piwik\Context;
use Piwik\DataTable;
use Piwik\Plugin\Manager;

/**
 * @group Core
 */
class ResponseBuilderTest extends \PHPUnit\Framework\TestCase
{
    public function setUp(): void
    {
        Manager::getInstance()->loadPlugins(array('API'));

        // set explicitly, as the policy is asserted below and another test may have disabled it
        Config::getInstance()->General['csp_enabled'] = 1;

        Common::$headersSentInTests = [];
    }

    public function tearDown(): void
    {
        $_GET = [];
        Common::$headersSentInTests = [];

        parent::tearDown();
    }

    public function testGetResponseExceptionShouldFormatExceptionDependingOnFormatAndAddDebugHelp()
    {
        $builder = new ResponseBuilder('xml', array());
        $response = $builder->getResponseException(new Exception('My Message'));

        $this->assertEquals('<?xml version="1.0" encoding="utf-8" ?>
<result>
	<error message="My Message
 
 --&gt; To temporarily debug this error further, set const PIWIK_PRINT_ERROR_BACKTRACE=true; in index.php" />
</result>', $response);
    }

    public function testGetResponseSendsDataResponseHeadersForAnApiHttpRequest()
    {
        $_GET = ['module' => 'API'];

        (new ResponseBuilder('xml', array()))->getResponse(null);

        $this->assertSame('nosniff', trim(Common::$headersSentInTests['X-Content-Type-Options'] ?? ''));
        $this->assertArrayHasKey('Content-Security-Policy', Common::$headersSentInTests);
    }

    /**
     * A programmatic API call overlays `module=API` onto the request parameters while it runs, which
     * must not make the response of the page that issued it look like API output.
     */
    public function testGetResponseSendsNoDataResponseHeadersForACallMadeWhileRenderingAPage()
    {
        $_GET = ['module' => 'CoreHome', 'action' => 'index'];

        $builder = new ResponseBuilder('xml', array());

        Context::executeWithQueryParameters(['module' => 'API'], function () use ($builder) {
            $builder->getResponse(null);
        });

        $this->assertArrayNotHasKey('X-Content-Type-Options', Common::$headersSentInTests);
        $this->assertArrayNotHasKey('X-Frame-Options', Common::$headersSentInTests);
        $this->assertArrayNotHasKey('Content-Security-Policy', Common::$headersSentInTests);
    }

    /**
     * Whatever ends up in an output buffer during the request, such as a displayed PHP notice or a
     * response an API method streamed itself, must not cost the response its headers.
     */
    public function testGetResponseStillSendsDataResponseHeadersWhenOutputWasAlreadyWritten()
    {
        $_GET = ['module' => 'API'];

        ob_start();
        echo 'output written before the response was built';

        try {
            (new ResponseBuilder('xml', array()))->getResponse(null);
        } finally {
            ob_end_clean();
        }

        $this->assertSame('nosniff', trim(Common::$headersSentInTests['X-Content-Type-Options'] ?? ''));
        $this->assertArrayHasKey('Content-Security-Policy', Common::$headersSentInTests);
        // no content type was sent for that output, so the renderer's own still has to be
        $this->assertSame('text/xml; charset=utf-8', trim(Common::$headersSentInTests['Content-Type'] ?? ''));
    }

    /**
     * An API method that streams its own response sends the content type for the body it wrote, so
     * the renderer must not replace it with the one for the requested format.
     */
    public function testGetResponseKeepsAContentTypeAnApiMethodStreamedItsResponseWith()
    {
        $_GET = ['module' => 'API'];
        Common::sendHeader('Content-Type: application/pdf');

        ob_start();
        echo 'the report the api method streamed';

        try {
            (new ResponseBuilder('xml', array()))->getResponse(null);
        } finally {
            ob_end_clean();
        }

        $this->assertSame('application/pdf', trim(Common::$headersSentInTests['Content-Type']));
        // the data response headers are still sent for it
        $this->assertSame('nosniff', trim(Common::$headersSentInTests['X-Content-Type-Options'] ?? ''));
    }

    /**
     * A content type set for a response whose body is still to be rendered is not one an API method
     * streamed, so the renderer of the requested format has to replace it.
     */
    public function testGetResponseReplacesAContentTypeSetBeforeTheBodyWasRendered()
    {
        $_GET = ['module' => 'API'];
        Common::sendHeader('Content-Type: text/html; charset=utf-8');

        (new ResponseBuilder('xml', array()))->getResponse(null);

        $this->assertSame('text/xml; charset=utf-8', trim(Common::$headersSentInTests['Content-Type']));
    }

    public function testGetResponseShouldTreatAsSuccessIfNoValue()
    {
        $builder = new ResponseBuilder('xml', array());
        $response = $builder->getResponse(null);

        $this->assertEquals('<?xml version="1.0" encoding="utf-8" ?>
<result>
	<success message="ok" />
</result>', $response);
    }

    public function testGetResponseShouldNotReturnAnythingIfContentWasOutput()
    {
        echo 5;
        $builder = new ResponseBuilder('xml', array());
        $response = $builder->getResponse(null);

        $this->assertNull($response);
        ob_clean();
    }

    public function testGetResponseShouldHandleScalar()
    {
        $builder = new ResponseBuilder('xml', array());

        $response = $builder->getResponse(true);
        $this->assertEquals('<?xml version="1.0" encoding="utf-8" ?>
<result>1</result>', $response);

        $response = $builder->getResponse(5);
        $this->assertEquals('<?xml version="1.0" encoding="utf-8" ?>
<result>5</result>', $response);

        $response = $builder->getResponse('string');
        $this->assertEquals('<?xml version="1.0" encoding="utf-8" ?>
<result>string</result>', $response);
    }

    public function testGetResponseShouldHandleDataTable()
    {
        $builder = new ResponseBuilder('xml', array());

        $dataTable = new DataTable();
        $dataTable->addRowFromSimpleArray(array('nb_visits' => 5, 'nb_random' => 10));

        $response = $builder->getResponse($dataTable);
        $this->assertEquals('<?xml version="1.0" encoding="utf-8" ?>
<result>
	<row>
		<nb_visits>5</nb_visits>
		<nb_random>10</nb_random>
	</row>
</result>', $response);
    }

    public function testGetResponseShouldHandleObject()
    {
        $object   = new \stdClass();

        $builder  = new ResponseBuilder('xml', array());
        $response = $builder->getResponse($object);
        $this->assertSame('<?xml version="1.0" encoding="utf-8" ?>
<result>
	<error message="The API cannot handle this data structure." />
</result>', $response);

        $builder  = new ResponseBuilder('original', array());
        $response = $builder->getResponse($object);
        $this->assertSame($object, $response);
    }

    public function testGetResponseShouldHandleResource()
    {
        $resource = curl_init();

        $builder  = new ResponseBuilder('xml', array());
        $response = $builder->getResponse($resource);
        $this->assertSame('<?xml version="1.0" encoding="utf-8" ?>
<result>
	<error message="The API cannot handle this data structure." />
</result>', $response);

        $builder  = new ResponseBuilder('original', array());
        $response = $builder->getResponse($resource);
        $this->assertSame($resource, $response);
    }

    public function testGetResponseShouldHandleArray()
    {
        $builder  = new ResponseBuilder('xml', array());
        $response = $builder->getResponse(array(1, 2, 3, 'string', 10));
        $this->assertSame('<?xml version="1.0" encoding="utf-8" ?>
<result>
	<row>1</row>
	<row>2</row>
	<row>3</row>
	<row>string</row>
	<row>10</row>
</result>', $response);
    }

    public function testGetResponseShouldHandleAssociativeArray()
    {
        $builder = new ResponseBuilder('xml', array());
        $response = $builder->getResponse(array('test' => 'two', 'test2' => 'three'));
        $this->assertSame('<?xml version="1.0" encoding="utf-8" ?>
<result>
	<row>
		<test>two</test>
		<test2>three</test2>
	</row>
</result>', $response);
    }

    public function testGetResponseShouldHandleIndexedAssociativeArray()
    {
        $builder  = new ResponseBuilder('xml', array());
        $response = $builder->getResponse(array(array('test' => 'two', 'test2' => 'three')));
        $this->assertSame('<?xml version="1.0" encoding="utf-8" ?>
<result>
	<row>
		<test>two</test>
		<test2>three</test2>
	</row>
</result>', $response);
    }

    public function testGetResponseShouldBeAbleToApplyFilterOnIndexedAssociativeArray()
    {
        $input = array();
        for ($i = 0; $i < 10; $i++) {
            $input[] = array('test' => 'two' . $i, 'test2' => 'three');
        }

        $builder  = new ResponseBuilder('original', array('serialize' => 0));
        $response = $builder->getResponse($input);

        $this->assertEquals($input, $response);
        $this->assertCount(10, $response);

        $builder  = new ResponseBuilder('original', array('serialize' => 0, 'showColumns' => 'test'));
        $response = $builder->getResponse($input);

        $this->assertEquals(array('test' => 'two0'), array_shift($response));
    }

    public function testGetResponseShouldApplyFilterLimitOnIndexedArray()
    {
        $input    = range(0, 100);
        $expected = range(0, 14);
        $this->assertLimitedResponseEquals($expected, $input, $limit = 15, $offset = null);
    }

    public function testGetResponseShouldReturnEmptyArrayOnIndexedArrayIfOffsetIsTooHigh()
    {
        $input = range(0, 100);
        $this->assertLimitedResponseEquals(array(), $input, $limit = 15, $offset = 200);
    }

    public function testGetResponseShouldReturnAllOnIndexedArrayIfLimitIsTooHigh()
    {
        $input = range(0, 100);
        $this->assertLimitedResponseEquals($input, $input, $limit = 200, $offset = null);
    }

    public function testGetResponseShouldNotApplyFilterLimitOnIndexedArrayIfParamNotSet()
    {
        $input = range(0, 100);
        $this->assertLimitedResponseEquals($input, $input, $limit = null, $offset = null);
    }

    public function testGetResponseShouldApplyLimitOnIndexedArrayIfLimitIsDefaultFilterLimitValue()
    {
        $limit    = Config::getInstance()->General['API_datatable_default_limit'];
        $input    = range(0, 2000);
        $expected = range(0, $limit - 1);
        $this->assertLimitedResponseEquals($expected, $input, $limit, $offset = 0);
    }

    private function assertLimitedResponseEquals($expectedResponse, $input, $limit, $offset = 0): void
    {
        $params = array('serialize' => 0);

        if (!is_null($limit)) {
            $params['filter_limit'] = $limit;
        }

        if (!is_null($offset)) {
            $params['filter_offset'] = $offset;
        }

        $builder  = new ResponseBuilder('json', $params);
        $response = json_decode($builder->getResponse($input), true);

        $this->assertEquals($expectedResponse, $response);
    }

    public function testGetResponseShouldAlwaysApplyDefaultFilterLimitEvenWhenResponseIsAnArray()
    {
        $input = range(0, 200);
        $limit = Config::getInstance()->General['API_datatable_default_limit'];

        $builder  = new ResponseBuilder('json', array(
            'serialize' => 0,
            'api_datatable_default_limit' => $limit,
            'filter_limit' => $limit,
            'filter_offset' => 0));
        $response = $builder->getResponse($input);

        $this->assertEquals(range(0, 99), json_decode($response, true));
    }

    public function testGetResponseShouldApplyLimitIfLimitIsSetBySystemButDifferentToDefaultLimit()
    {
        $input = range(0, 200);
        $defaultLimit = Config::getInstance()->General['API_datatable_default_limit'];
        $limit = $defaultLimit - 1;

        $builder  = new ResponseBuilder('json', array(
            'serialize' => 0,
            'api_datatable_default_limit' => $defaultLimit,
            'filter_limit' => $limit,
            'filter_offset' => 0));
        $response = $builder->getResponse($input);

        $this->assertEquals(range(0, $limit - 1), json_decode($response, true));
    }

    public function testGetResponseShouldApplyFilterOffsetOnIndexedArrayIfFilterLimitIsGiven()
    {
        $input    = range(0, 100);
        $expected = range(30, 44);
        $this->assertLimitedResponseEquals($expected, $input, $limit = 15, $offset = 30);
    }

    public function testGetResponseShouldApplyFilterOffsetOnIndexedArrayIfNoFilterLimitIsSetButOffset()
    {
        $input = range(0, 100);
        $expected = range(30, 100);
        $this->assertLimitedResponseEquals($expected, $input, $limit = null, $offset = 30);
    }

    public function testGetResponseShouldReturnEmptyArrayOnIndexedArrayIfFilterLimitIsZero()
    {
        $input = range(0, 100);
        $this->assertLimitedResponseEquals($expected = array(), $input, $limit = 0, $offset = 30);
    }

    public function testGetResponseShouldApplyFilterOffsetOnIndexedArrayIfFilterLimitIsMinusOne()
    {
        $input = range(0, 100);
        $expected = range(30, 100);
        $this->assertLimitedResponseEquals($expected, $input, $limit = -1, $offset = 30);
    }

    public function testGetResponseShouldReturnAllOnIndexedArrayIfFilterLimitIsMinusOne()
    {
        $input = range(0, 100);
        $this->assertLimitedResponseEquals($input, $input, $limit = -1, $offset = null);
    }

    public function testGetResponseShouldApplyPatternIfFilterColumnAndPatternIsGiven()
    {
        $input = array(
            0 => array('name' => 'google', 'url' => 'www.google.com'),
            1 => array('name' => 'ask', 'url' => 'www.ask.com'),
            2 => array('name' => 'piwik', 'url' => 'piwik.org'),
            3 => array('url' => 'nz.yahoo.com'),
            4 => array('name' => 'amazon', 'url' => 'amazon.com'),
            5 => array('url' => 'nz.piwik.org'),
        );

        $builder  = new ResponseBuilder('json', array(
            'serialize' => 0,
            'filter_limit' => -1,
            'filter_column' => array('name', 'url'),
            'filter_pattern' => 'piwik',
        ));
        $response = $builder->getResponse($input);

        $expected = array(
            2 => array('name' => 'piwik', 'url' => 'piwik.org'),
            5 => array('url' => 'nz.piwik.org'),
        );
        $this->assertEquals($expected, json_decode($response, true));
    }

    public function testGetResponseShouldBeAbleToApplyColumFilterAndLimitFilterOnIndexedAssociativeArray()
    {
        $input = array();
        for ($i = 0; $i < 10; $i++) {
            $input[] = array('test' => 'two' . $i, 'test2' => 'three');
        }

        $limit = 3;

        $builder  = new ResponseBuilder('json', array(
            'serialize' => 0,
            'filter_limit' => $limit,
            'filter_offset' => 3,
            'showColumns' => 'test',
        ));
        $response = $builder->getResponse($input);

        $this->assertEquals(array(
            0 => array('test' => 'two3'),
            1 => array('test' => 'two4'),
            2 => array('test' => 'two5'),
        ), json_decode($response, true));
    }
}
