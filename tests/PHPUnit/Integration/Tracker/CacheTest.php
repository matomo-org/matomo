<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Tests\Integration\Tracker;

use Piwik\Piwik;
use Piwik\Tests\Framework\Fixture;
use Piwik\Tests\Framework\TestCase\IntegrationTestCase;
use Piwik\Tracker\Cache;

/**
 * @group Tracker
 * @group Cache
 * @group CacheTest
 */
class CacheTest extends IntegrationTestCase
{
    private $idSite;

    private $subscriberCalls = 0;

    public function setUp(): void
    {
        parent::setUp();

        $this->idSite = Fixture::createWebsite('2024-01-01 00:00:00');
        Cache::deleteCacheWebsiteAttributes($this->idSite);

        Piwik::addAction('Tracker.Cache.getSiteAttributes', function (&$content, $idSite) {
            $this->subscriberCalls++;
            $content['cache_test_attribute'] = 'value for site ' . $idSite;
        });
    }

    public function testGetCacheWebsiteAttributesReturnsAndCachesAttributesAddedBySubscribers()
    {
        $expected = 'value for site ' . $this->idSite;

        $this->assertSame($expected, Cache::getCacheWebsiteAttributes($this->idSite)['cache_test_attribute']);
        $this->assertSame($expected, Cache::getCacheWebsiteAttributes($this->idSite)['cache_test_attribute']);
        $this->assertSame(1, $this->subscriberCalls);
    }

    public function testDeleteCacheWebsiteAttributesRemovesTheCachedAttributes()
    {
        Cache::getCacheWebsiteAttributes($this->idSite);
        Cache::deleteCacheWebsiteAttributes((string) $this->idSite);
        Cache::getCacheWebsiteAttributes($this->idSite);

        $this->assertSame(2, $this->subscriberCalls);
    }
}
