<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\CustomDimensions\tests\System;

use Piwik\Config;
use Piwik\Date;
use Piwik\Plugins\CustomDimensions\Dao\AutoSuggest;
use Piwik\Plugins\CustomDimensions\tests\Fixtures\TrackVisitsWithCustomDimensionsFixture;
use Piwik\Tests\Framework\TestCase\SystemTestCase;

/**
 * @group CustomDimensions
 * @group AutoSuggestTest
 * @group Plugins
 */
class AutoSuggestTest extends SystemTestCase
{
    /**
     * @var TrackVisitsWithCustomDimensionsFixture
     */
    public static $fixture = null; // initialized below class definition

    /**
     * @dataProvider getApiForTesting
     */
    public function testApi($api, $params)
    {
        $this->runApiTests($api, $params);
    }

    public function getApiForTesting()
    {
        $apiToTest[] = array(array('API.getSuggestedValuesForSegment'),
            array(
                'idSite' => 1,
                'date' => self::$fixture->dateTime,
                'periods' => array('year'),
                'otherRequestParameters' => array(
                    'segmentName' => 'dimension1',
                    'idSite' => self::$fixture->idSite,
                ),
                'testSuffix' => '_visitScope',
            ),
        );

        $apiToTest[] = array(array('API.getSuggestedValuesForSegment'),
            array(
                'idSite'  => 1,
                'date'    => self::$fixture->dateTime,
                'periods' => array('year'),
                'otherRequestParameters' => array(
                    'segmentName' => 'dimension3',
                    'idSite' => self::$fixture->idSite,
                ),
                'testSuffix' => '_actionScope',
            ),
        );

        return $apiToTest;
    }

    public function testGetMostUsedActionDimensionValuesShouldReturnMostUsedValues()
    {
        $autoSuggest = new AutoSuggest();
        $values = $autoSuggest->getMostUsedActionDimensionValues(array('idcustomdimension' => 3), $idSite = 1, $limit = 60);
        $this->assertEquals(array('en', 'value3', 'value5 3'), $values);
    }

    public function testGetMostUsedActionDimensionValuesShouldApplyLimit()
    {
        $autoSuggest = new AutoSuggest();
        $values = $autoSuggest->getMostUsedActionDimensionValues(array('idcustomdimension' => 3), $idSite = 1, $limit = 2);
        $this->assertEquals(array('en','value3'), $values);
    }

    public function testGetMostUsedActionDimensionValuesShouldApplyIdSite()
    {
        $autoSuggest = new AutoSuggest();
        $values = $autoSuggest->getMostUsedActionDimensionValues(array('idcustomdimension' => 1), $idSite = 2, $limit = 2);
        $this->assertEquals(array('site2 value1'), $values);
    }

    public function testGetMostUsedActionDimensionValuesShouldApplyIndex()
    {
        $autoSuggest = new AutoSuggest();
        $values = $autoSuggest->getMostUsedActionDimensionValues(array('idcustomdimension' => 5), $idSite = 1, $limit = 10);
        $this->assertEquals(array('en_US', '"><img src=x onerror="document.write(\'test\')">', 'value5', 'value5 5'), $values);
    }

    public function testGetMostUsedActionDimensionValuesShouldReturnMostUsedValuesWhenRangeIsDisabled()
    {
        $config = Config::getInstance();
        $enabledPeriods = $config->General['enabled_periods_API'];
        $config->General['enabled_periods_API'] = 'day,week,month,year';

        try {
            $autoSuggest = new AutoSuggest();
            $values = $autoSuggest->getMostUsedActionDimensionValues(array('idcustomdimension' => 3), $idSite = 1, $limit = 2);
            $this->assertEquals(array('en', 'value3'), $values);

            $values = $autoSuggest->getMostUsedActionDimensionValues(array('idcustomdimension' => 1), $idSite = 2, $limit = 2);
            $this->assertEquals(array('site2 value1'), $values);
        } finally {
            $config->General['enabled_periods_API'] = $enabledPeriods;
        }
    }

    public static function getOutputPrefix()
    {
        return '';
    }

    public static function getPathToTestDirectory()
    {
        return dirname(__FILE__);
    }
}

AutoSuggestTest::$fixture = new TrackVisitsWithCustomDimensionsFixture();
AutoSuggestTest::$fixture->dateTime = Date::yesterday()->subDay(30)->getDatetime();
