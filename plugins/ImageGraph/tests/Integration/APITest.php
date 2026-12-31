<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\ImageGraph\tests\Integration;

use Exception;
use Piwik\API\Request;
use Piwik\Plugins\ImageGraph\API;
use Piwik\Tests\Framework\Fixture;
use Piwik\Tests\Framework\Mock\FakeAccess;
use Piwik\Tests\Framework\TestCase\IntegrationTestCase;
use ReflectionProperty;

/**
 * @group ImageGraph
 * @group Plugins
 */
class APITest extends IntegrationTestCase
{
    public function setUp(): void
    {
        parent::setUp();

        FakeAccess::$superUser = true;
    }

    public function tearDown(): void
    {
        $this->setNestedApiInvocationCount(0);

        parent::tearDown();
    }

    public function testGetRefusesStreamingOutputInsideNestedApiRequest()
    {
        $this->setNestedApiInvocationCount(2);

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('A graph can only be sent to the browser by the top-level request.');

        API::getInstance()->get(1, 'day', 'today', 'VisitsSummary', 'get');
    }

    public function testGetPlotsEachRequestedMetricOnce()
    {
        $this->trackVisits();

        $this->assertSame(
            $this->renderEvolutionGraph('nb_visits,nb_actions'),
            $this->renderEvolutionGraph('nb_visits,nb_actions,nb_visits')
        );
        $this->assertNotSame(
            $this->renderEvolutionGraph('nb_visits,nb_actions'),
            $this->renderEvolutionGraph('nb_actions,nb_visits')
        );
    }

    public function provideContainerConfig()
    {
        return [
            'Piwik\Access' => new FakeAccess(),
        ];
    }

    private function trackVisits(): void
    {
        Fixture::createSuperUser();
        Fixture::createWebsite('2026-01-01 00:00:00');

        for ($day = 1; $day <= 5; $day++) {
            $tracker = Fixture::getTracker(1, sprintf('2026-02-%02d 10:00:00', $day), true, true);
            $tracker->setUrl('https://example.org/');
            for ($pageView = 0; $pageView < $day % 3 + 1; $pageView++) {
                Fixture::checkResponse($tracker->doTrackPageView('Page ' . $pageView));
            }
        }
    }

    private function renderEvolutionGraph(string $columns): string
    {
        $image = API::getInstance()->get(
            1,
            'day',
            '2026-02-01,2026-02-05',
            'VisitsSummary',
            'get',
            false,
            API::GRAPH_OUTPUT_PHP,
            $columns
        );

        ob_start();
        imagepng($image);

        return md5(ob_get_clean());
    }

    private function setNestedApiInvocationCount(int $count): void
    {
        $reflectionProperty = new ReflectionProperty(Request::class, 'nestedApiInvocationCount');
        $reflectionProperty->setAccessible(true);
        $reflectionProperty->setValue(null, $count);
    }
}
