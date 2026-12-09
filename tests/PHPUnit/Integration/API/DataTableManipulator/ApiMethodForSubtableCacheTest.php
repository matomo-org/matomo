<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Tests\Integration\API\DataTableManipulator;

use Piwik\API\DataTableManipulator;
use Piwik\Tests\Framework\Fixture;
use Piwik\Tests\Framework\TestCase\IntegrationTestCase;

/**
 * @group DataTableManipulator
 * @group Core
 */
class ApiMethodForSubtableCacheTest extends IntegrationTestCase
{
    public function setUp(): void
    {
        parent::setUp();

        Fixture::createWebsite('2018-05-05 09:00:00');
    }

    public function testEachReportGetsItsOwnSubtableMethodWhenAnEntityIdIsNotValidUtf8(): void
    {
        $request = ['idSite' => 1, 'idGoal' => "\xff"];

        $this->assertSame('getPageUrls', $this->getApiMethodForSubtable('Actions', 'getPageUrls', $request));
        $this->assertSame('getKeywordsFromSearchEngineId', $this->getApiMethodForSubtable('Referrers', 'getSearchEngines', $request));
    }

    /**
     * @param array<string, mixed> $request
     */
    private function getApiMethodForSubtable(string $apiModule, string $apiMethod, array $request): string
    {
        $manipulator = new class ($apiModule, $apiMethod, $request) extends DataTableManipulator {
            /**
             * @param array<string, mixed> $request
             */
            public function lookUp(array $request): string
            {
                return $this->getApiMethodForSubtable($request);
            }

            protected function manipulateDataTable($dataTable)
            {
                return $dataTable;
            }

            protected function manipulateSubtableRequest($request)
            {
                return $request;
            }
        };

        return $manipulator->lookUp($request);
    }
}
