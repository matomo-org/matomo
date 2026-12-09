<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\Dashboard\tests\Integration;

use Piwik\Plugins\Dashboard\Dashboard;
use Piwik\Tests\Framework\Fixture;
use Piwik\Tests\Framework\Mock\FakeAccess;
use Piwik\Tests\Framework\TestCase\IntegrationTestCase;
use Piwik\Widget\WidgetsList;

/**
 * @group Dashboard
 * @group Plugins
 */
class DashboardTest extends IntegrationTestCase
{
    /**
     * @var Dashboard
     */
    private $dashboard;

    public function setUp(): void
    {
        parent::setUp();

        $this->dashboard = new Dashboard();
    }

    public function testDecodeLayoutKeepsValidWidgetUniqueIds()
    {
        $layout = '[[{"uniqueId":"widgetLivewidget","parameters":{"module":"Live","action":"widget"}}]]';

        $decoded = $this->dashboard->decodeLayout($layout);

        $this->assertSame('widgetLivewidget', $decoded[0][0]->uniqueId);
    }

    /**
     * The allowed character set matches the output of WidgetsList::getWidgetUniqueId().
     */
    public function testDecodeLayoutKeepsAllValidUniqueIdCharacters()
    {
        $uniqueId = 'widgetVisitsSummaryget.forceView-1_viewDataTable+sparklines';
        $layout = '[[{"uniqueId":"' . $uniqueId . '","parameters":{"module":"VisitsSummary","action":"get"}}]]';

        $decoded = $this->dashboard->decodeLayout($layout);

        $this->assertSame($uniqueId, $decoded[0][0]->uniqueId);
    }

    /**
     * @dataProvider getLayoutsWithUnexpectedUniqueIdCharacters
     */
    public function testDecodeLayoutStripsUnexpectedCharactersFromUniqueIds(string $layout, string $expected)
    {
        $decoded = $this->dashboard->decodeLayout($layout);

        $this->assertSame($expected, $decoded[0][0]->uniqueId);
    }

    public function getLayoutsWithUnexpectedUniqueIdCharacters(): array
    {
        return [
            // entity encoded characters are restored while decoding and then removed
            ['[[{"uniqueId":"widget&lt;a&gt;b","parameters":{"module":"Live","action":"widget"}}]]', 'widgetab'],
            // unicode escaped characters are resolved by json_decode and then removed
            ['[[{"uniqueId":"widget\\u0022x","parameters":{"module":"Live","action":"widget"}}]]', 'widgetx'],
            // spaces, brackets and other punctuation are removed
            ['[[{"uniqueId":"widget [a] b#c","parameters":{"module":"Live","action":"widget"}}]]', 'widgetabc'],
        ];
    }

    public function testDecodeLayoutSanitizesEveryColumnAndWidget()
    {
        $layout = '[[{"uniqueId":"a [1]","parameters":{"module":"Live","action":"widget"}},'
            . '{"uniqueId":"b [2]","parameters":{"module":"Live","action":"widget"}}],'
            . '[{"uniqueId":"c [3]","parameters":{"module":"Live","action":"widget"}}]]';

        $decoded = $this->dashboard->decodeLayout($layout);

        $this->assertSame('a1', $decoded[0][0]->uniqueId);
        $this->assertSame('b2', $decoded[0][1]->uniqueId);
        $this->assertSame('c3', $decoded[1][0]->uniqueId);
    }

    public function testDecodeLayoutSanitizesUniqueIdsWithinColumnsObject()
    {
        $layout = '{"config":{"layout":"100"},'
            . '"columns":[[{"uniqueId":"widget [x]","parameters":{"module":"Live","action":"widget"}}]]}';

        $decoded = $this->dashboard->decodeLayout($layout);

        $this->assertSame('widgetx', $decoded->columns[0][0]->uniqueId);
    }

    public function testDecodeLayoutSanitizesColumnsEncodedAsObject()
    {
        // columns encoded as an object rather than an array must not skip sanitization
        $layout = '{"config":{"layout":"100"},'
            . '"columns":{"0":[{"uniqueId":"widget [x]","parameters":{"module":"Live","action":"widget"}}]}}';

        $decoded = $this->dashboard->decodeLayout($layout);

        $columns = (array) $decoded->columns;
        $this->assertSame('widgetx', $columns[0][0]->uniqueId);
    }

    public function testDecodeLayoutReducesNonStringUniqueIdToEmptyString()
    {
        $layout = '[[{"uniqueId":["a","[x]"],"parameters":{"module":"Live","action":"widget"}}]]';

        $decoded = $this->dashboard->decodeLayout($layout);

        $this->assertSame('', $decoded[0][0]->uniqueId);
    }

    /**
     * @dataProvider getLayoutsWithReservedUniqueIds
     */
    public function testDecodeLayoutDropsReservedWidgetUniqueIds(string $uniqueId)
    {
        $layout = '[[{"uniqueId":"' . $uniqueId . '","parameters":{"module":"Live","action":"widget"}}]]';

        $decoded = $this->dashboard->decodeLayout($layout);

        $this->assertSame('', $decoded[0][0]->uniqueId);
    }

    public function getLayoutsWithReservedUniqueIds(): array
    {
        return [
            ['__proto__'],
            ['constructor'],
            ['prototype'],
            ['hasOwnProperty'],
            ['toString'],
            ['valueOf'],
            // character sanitization runs first, so a surrounded reserved name still collides
            ['__proto__ '],
            // the match is case-insensitive
            ['__PROTO__'],
            ['ToString'],
        ];
    }

    public function testDecodeLayoutKeepsUniqueIdsThatMerelyResembleReservedNames()
    {
        // a legitimate widget id that contains, but does not equal, a reserved name is kept
        $uniqueId = 'widget__proto__Live';
        $layout = '[[{"uniqueId":"' . $uniqueId . '","parameters":{"module":"Live","action":"widget"}}]]';

        $decoded = $this->dashboard->decodeLayout($layout);

        $this->assertSame($uniqueId, $decoded[0][0]->uniqueId);
    }

    public function testDecodeLayoutKeepsWidgetsThatRenderAReport()
    {
        $layout = '[[{"uniqueId":"widgetLivewidget","parameters":{"module":"Live","action":"widget"}},'
            . '{"uniqueId":"widgetVisitsSummaryget","parameters":{"module":"VisitsSummary","action":"get"}}]]';

        $decoded = $this->dashboard->decodeLayout($layout);

        $this->assertCount(1, $decoded);
        $this->assertCount(2, $decoded[0]);
        $this->assertSame('Live', $decoded[0][0]->parameters->module);
        $this->assertSame('VisitsSummary', $decoded[0][1]->parameters->module);
    }

    public function testDecodeLayoutDropsWidgetsThatDoNotRenderAReport()
    {
        // Only widgets served by a plugin render in a dashboard; an entry pointing at the API
        // module is not a widget and is dropped, while real widgets around it are kept.
        $layout = '[[{"uniqueId":"widgetApiindex","parameters":{"module":"API","action":"index"}},'
            . '{"uniqueId":"widgetLivewidget","parameters":{"module":"Live","action":"widget"}}]]';

        $decoded = $this->dashboard->decodeLayout($layout);

        $this->assertCount(1, $decoded[0]);
        $this->assertSame('widgetLivewidget', $decoded[0][0]->uniqueId);
    }

    public function testDecodeLayoutDropsNonReportWidgetsRegardlessOfModuleCase()
    {
        $layout = '[[{"uniqueId":"widgetApiindex","parameters":{"module":"api","action":"index"}},'
            . '{"uniqueId":"widgetLivewidget","parameters":{"module":"Live","action":"widget"}}]]';

        $decoded = $this->dashboard->decodeLayout($layout);

        $this->assertCount(1, $decoded[0]);
        $this->assertSame('widgetLivewidget', $decoded[0][0]->uniqueId);
    }

    public function testDecodeLayoutDropsNonReportWidgetsWithinColumnsObject()
    {
        // columns encoded as an object rather than an array must be filtered too
        $layout = '{"config":{"layout":"100"},'
            . '"columns":{"0":[{"uniqueId":"widgetApiindex","parameters":{"module":"API","action":"index"}},'
            . '{"uniqueId":"widgetLivewidget","parameters":{"module":"Live","action":"widget"}}]}}';

        $decoded = $this->dashboard->decodeLayout($layout);

        $columns = (array) $decoded->columns;
        $this->assertCount(1, $columns[0]);
        $this->assertSame('widgetLivewidget', $columns[0][0]->uniqueId);
    }

    public function testDecodeLayoutKeepsTheColumnLayoutWhenDroppingNonReportWidgets()
    {
        $layout = '[[{"uniqueId":"widgetApiindex","parameters":{"module":"API","action":"index"}}],'
            . '[{"uniqueId":"widgetLivewidget","parameters":{"module":"Live","action":"widget"}}]]';

        $decoded = $this->dashboard->decodeLayout($layout);

        $this->assertCount(2, $decoded);
        $this->assertCount(0, $decoded[0]);
        $this->assertCount(1, $decoded[1]);
        $this->assertSame('widgetLivewidget', $decoded[1][0]->uniqueId);
    }

    public function testRemoveWidgetsNotAvailableToUserKeepsAnAvailableWidget()
    {
        $layout = '[[{"uniqueId":"widgetLivewidget","parameters":{"module":"Live","action":"widget"}}]]';

        $columns = $this->getColumnsOfFilteredLayout($layout);

        $this->assertSame('widgetLivewidget', $columns[0][0]->uniqueId);
    }

    public function testRemoveWidgetsNotAvailableToUserRemovesAWidgetThatNoPluginDefines()
    {
        $layout = '[[{"uniqueId":"widgetNoSuchModulenoSuchAction",'
            . '"parameters":{"module":"NoSuchModule","action":"noSuchAction"}},'
            . '{"uniqueId":"widgetLivewidget","parameters":{"module":"Live","action":"widget"}}]]';

        $columns = $this->getColumnsOfFilteredLayout($layout);

        $this->assertCount(1, $columns[0]);
        $this->assertSame('widgetLivewidget', $columns[0][0]->uniqueId);
    }

    public function testRemoveWidgetsNotAvailableToUserRemovesAWidgetTheUserMayNotSee()
    {
        // A superuser creating or copying a dashboard for someone else stores their own widgets in
        // it. Tour is superuser only, so the same layout must come back differently per user.
        $layout = '[[{"uniqueId":"widgetTourgetEngagement",'
            . '"parameters":{"module":"Tour","action":"getEngagement"}}]]';

        FakeAccess::$superUser = true;
        $asSuperUser = $this->getColumnsOfFilteredLayout($layout);

        FakeAccess::$superUser = false;
        FakeAccess::$identity = 'eva';
        $asRegularUser = $this->getColumnsOfFilteredLayout($layout);

        $this->assertCount(1, $asSuperUser[0]);
        $this->assertCount(0, $asRegularUser[0]);
    }

    public function testRemoveWidgetsNotAvailableToUserKeepsAWidgetThatOnlyExistsInsideAContainer()
    {
        // Event Names is reachable only through the Events container, so it is absent from the top
        // level of the widget list while the browser still offers it as a dashboard widget.
        $layout = '[[{"uniqueId":"widgetEventsgetNamesecondaryDimensioneventAction",'
            . '"parameters":{"module":"Events","action":"getName","secondaryDimension":"eventAction"}}]]';

        $columns = $this->getColumnsOfFilteredLayout($layout);

        $this->assertCount(1, $columns[0]);
    }

    /**
     * The server must never be stricter than the widget list the browser builds its dashboard from,
     * otherwise it deletes widgets users legitimately own.
     */
    public function testRemoveWidgetsNotAvailableToUserKeepsEveryWidgetOfferedByTheWidgetMetadata()
    {
        $idSite = Fixture::createWebsite('2020-01-01 00:00:00');

        $widgets = array();

        foreach (\Piwik\Plugins\API\API::getInstance()->getWidgetMetadata($idSite) as $widget) {
            if (!empty($widget['module'])) {
                $widgets[] = array(
                    'uniqueId' => 'widget' . $widget['module'] . $widget['action'],
                    'parameters' => array('module' => $widget['module'], 'action' => $widget['action']),
                );
            }
        }

        $this->assertNotEmpty($widgets);

        $columns = $this->getColumnsOfFilteredLayout(json_encode(array($widgets)));

        $this->assertCount(count($widgets), $columns[0]);
    }

    public function testRemoveWidgetsNotAvailableToUserKeepsTheColumnLayout()
    {
        $layout = '{"config":{"layout":"50-50"},'
            . '"columns":[[{"uniqueId":"widgetLivewidget","parameters":{"module":"Live","action":"widget"}}],[]]}';

        $decoded = $this->dashboard->decodeLayout(
            $this->dashboard->removeWidgetsNotAvailableToUser($layout)
        );

        $this->assertSame('50-50', $decoded->config->layout);
    }

    public function testRemoveWidgetsNotAvailableToUserHandlesColumnsEncodedAsObject()
    {
        $layout = '{"config":{"layout":"100"},'
            . '"columns":{"0":[{"uniqueId":"widgetLivewidget","parameters":{"module":"Live","action":"widget"}},'
            . '{"uniqueId":"widgetNoSuchModulenoSuchAction","parameters":{"module":"NoSuchModule","action":"noSuchAction"}}]}}';

        $columns = $this->getColumnsOfFilteredLayout($layout);

        $this->assertCount(1, $columns[0]);
        $this->assertSame('widgetLivewidget', $columns[0][0]->uniqueId);
    }

    public function testRemoveWidgetsNotAvailableToUserReturnsColumnsAsAListInStoredOrder()
    {
        $layout = '{"config":{"layout":"33-33-33"},'
            . '"columns":{"0":[{"uniqueId":"widgetLivewidget","parameters":{"module":"Live","action":"widget"}}],'
            . '"2":[{"uniqueId":"widgetVisitsSummaryget","parameters":{"module":"VisitsSummary","action":"get"}}]}}';

        $columns = json_decode($this->dashboard->removeWidgetsNotAvailableToUser($layout), true)['columns'];

        $this->assertTrue(array_is_list($columns));
        $this->assertCount(2, $columns);
        $this->assertSame('widgetLivewidget', $columns[0][0]['uniqueId']);
        $this->assertSame('widgetVisitsSummaryget', $columns[1][0]['uniqueId']);
    }

    public function testRemoveWidgetsNotAvailableToUserKeepsEmptyColumnsAndWidgetOrder()
    {
        $layout = '{"config":{"layout":"33-33-33"},"columns":[[],'
            . '[{"uniqueId":"widgetVisitsSummaryget","parameters":{"module":"VisitsSummary","action":"get"}},'
            . '{"uniqueId":"widgetNoSuchModulenoSuchAction","parameters":{"module":"NoSuchModule","action":"noSuchAction"}},'
            . '{"uniqueId":"widgetLivewidget","parameters":{"module":"Live","action":"widget"}}],[]]}';

        $columns = json_decode($this->dashboard->removeWidgetsNotAvailableToUser($layout), true)['columns'];

        $this->assertTrue(array_is_list($columns));
        $this->assertSame(array(), $columns[0]);
        $this->assertSame(
            array('widgetVisitsSummaryget', 'widgetLivewidget'),
            array_column($columns[1], 'uniqueId')
        );
        $this->assertSame(array(), $columns[2]);
    }

    /**
     * The browser's widget list drops anything not widgetizable, so a layout naming one of those
     * must not be served either: the two have to agree on what exists. Marketplace.overview is the
     * stable example, always configured and always non-widgetizable, where the Goals pages that
     * carry the same flag disable themselves without an idSite and would pass for the wrong reason.
     */
    public function testRemoveWidgetsNotAvailableToUserRemovesAWidgetThatIsNotWidgetizable()
    {
        $notWidgetizable = null;

        foreach (WidgetsList::get()->getWidgetConfigs() as $widgetConfig) {
            if ('Marketplace' === $widgetConfig->getModule() && 'overview' === $widgetConfig->getAction()) {
                $notWidgetizable = $widgetConfig;
                break;
            }
        }

        // guards the test itself: the assertion below passes for the wrong reason if the widget
        // stopped being offered at all, or stopped being the non-widgetizable one it is chosen for
        $this->assertNotNull($notWidgetizable, 'Marketplace.overview is no longer in the widget list');
        $this->assertFalse($notWidgetizable->isWidgetizeable());
        $this->assertNotEmpty($notWidgetizable->getName());

        $layout = '[[{"uniqueId":"widgetMarketplaceoverview","parameters":{"module":"Marketplace","action":"overview"}},'
            . '{"uniqueId":"widgetLivewidget","parameters":{"module":"Live","action":"widget"}}]]';

        $columns = $this->getColumnsOfFilteredLayout($layout);

        $this->assertCount(1, $columns[0]);
        $this->assertSame('widgetLivewidget', $columns[0][0]->uniqueId);
    }

    private function getColumnsOfFilteredLayout(string $layout): array
    {
        $filtered = $this->dashboard->removeWidgetsNotAvailableToUser($layout);

        return (array) $this->dashboard->decodeLayout($filtered)->columns;
    }

    public function provideContainerConfig()
    {
        return array(
            'Piwik\Access' => new FakeAccess(),
        );
    }
}
