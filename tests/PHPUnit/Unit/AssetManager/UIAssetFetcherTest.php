<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Tests\Unit\AssetManager;

use PHPUnit\Framework\TestCase;
use Piwik\AssetManager\UIAssetFetcher;

/**
 * @group Core
 */
class UIAssetFetcherTest extends TestCase
{
    public function testMapBowerComponentFilesForBCDropsRemovedFilesAndMapsMovedOnes()
    {
        $fetcher = new class ([], null) extends UIAssetFetcher {
            public function mapFiles(array $fileLocations): array
            {
                $this->mapBowerComponentFilesForBC($fileLocations);
                return array_values($fileLocations);
            }

            protected function retrieveFileLocations()
            {
            }

            protected function getPriorityOrder()
            {
                return [];
            }
        };

        $this->assertSame([
            'plugins/MyPlugin/javascripts/file.js',
            'node_modules/jquery/dist/jquery.min.js',
        ], $fetcher->mapFiles([
            'plugins/MyPlugin/javascripts/file.js',
            'libs/jquery/jquery.browser.js',
            'libs/bower_components/jquery/dist/jquery.min.js',
            'libs/jquery/jquery.truncate.js',
        ]));
    }
}
