<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Tests\Integration;

use Piwik\Config;
use Piwik\Container\StaticContainer;
use Piwik\Log\LoggerInterface;
use Piwik\Plugins\SitesManager\SiteContentDetection\Cloudflare;
use Piwik\Plugins\SitesManager\SiteContentDetection\GoogleAnalytics4;
use Piwik\Plugins\SitesManager\SiteContentDetection\GoogleTagManager;
use Piwik\Plugins\SitesManager\SiteContentDetection\Osano;
use Piwik\Plugins\SitesManager\SiteContentDetection\ReactJs;
use Piwik\Plugins\SitesManager\SiteContentDetection\WordPress;
use Piwik\SiteContentDetector;
use Piwik\Tests\Framework\Fixture;
use Piwik\Tests\Framework\TestCase\IntegrationTestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\LogLevel;

/**
 * @group Core
 * @group SiteContentDetectorTest
*/
class SiteContentDetectorTest extends IntegrationTestCase
{
    public function testSiteWithMultipleDetections()
    {
        $scd = new SiteContentDetector();
        $scd->detectContent([], null, [
            'data' => "<html lang='en'>
                        <head>
                            <title>A site</title>
                            <script src='https://localhost.com/js/react.min.js'></script>
                            <script src='https://osano.com/uhs9879874hthg.js'></script>
                            <script>Osano.cm.addEventListener('osano-cm-consent-changed', (change) => { console.log('cm-change'); consentSet(change); });</script>
                        </head>
                        <body>A site<img src='/wp-content/uploads/images.gif'</body>
                       </html>",
            'headers' => [
                'CF-RAY' => 'test',
            ],
        ]);

        self::assertTrue($scd->wasDetected(Osano::getId()));
        self::assertTrue($scd->wasDetected(WordPress::getId()));
        self::assertTrue($scd->wasDetected(ReactJs::getId()));
        self::assertTrue($scd->wasDetected(Cloudflare::getId()));
        self::assertContains(Osano::getId(), $scd->connectedConsentManagers);
    }

    public function testSiteWithStandaloneGoogleTagIsNotDetectedAsGoogleTagManager()
    {
        $scd = new SiteContentDetector();
        $scd->detectContent([], null, [
            'data' => "<html lang='en'>
                        <head>
                            <title>A site</title>
                            <script async src='https://www.googletagmanager.com/gtag/js?id=G-3QK4W4MYFN'></script>
                            <script>
                              window.dataLayer = window.dataLayer || [];
                              function gtag(){dataLayer.push(arguments);}
                              gtag('js', new Date());
                              gtag('config', 'G-3QK4W4MYFN');
                            </script>
                        </head>
                        <body>A site</body>
                       </html>",
            'headers' => [],
        ]);

        self::assertTrue($scd->wasDetected(GoogleAnalytics4::getId()));
        self::assertFalse($scd->wasDetected(GoogleTagManager::getId()));
    }

    public function testSiteOnPrivateAddressLogsRefusalAtTheDefaultLogLevel()
    {
        $original = Config::getInstance()->General;

        $general = $original;
        $general['enable_internet_features'] = 1;
        Config::getInstance()->General = $general;

        $logger = new class extends AbstractLogger implements LoggerInterface {
            /** @var array<int, array{0: string, 1: string}> */
            public array $records = [];

            public function log($level, $message, array $context = array()): void
            {
                $this->records[] = [(string) $level, (string) $message];
            }
        };
        StaticContainer::getContainer()->set(LoggerInterface::class, $logger);

        try {
            $idSite = Fixture::createWebsite('2014-01-01 00:00:00', 0, 'intranet', 'http://10.0.0.1/');
            (new SiteContentDetector())->detectContent([], $idSite);
        } finally {
            Config::getInstance()->General = $original;
        }

        // an intranet site is refused by default now, so the reason must clear the default WARN level
        $refusals = array_filter($logger->records, function (array $record): bool {
            return $record[0] === LogLevel::WARNING && str_contains($record[1], 'was refused');
        });

        self::assertCount(1, $refusals, 'expected one WARNING refusal, got: ' . var_export($logger->records, true));
    }

    public function testFailedSiteFetchIsReportedAndResetByTheNextDetection()
    {
        $idSite = Fixture::createWebsite('2014-01-01 00:00:00', 0, 'intranet', 'http://10.0.0.1/');
        $scd = new SiteContentDetector();

        $this->withInternetFeatures(1, function () use ($scd, $idSite) {
            $scd->detectContent([], $idSite);
        });

        // the fetch was tried and refused, so there is nothing to detect from
        self::assertTrue($scd->wasSiteFetchFailed());

        $scd->detectContent([], null, ['data' => '<html lang="en"><body>A site</body></html>', 'headers' => []]);

        self::assertFalse($scd->wasSiteFetchFailed());
    }

    public function testSkippedSiteFetchIsNotReportedAsFailed()
    {
        $idSite = Fixture::createWebsite('2014-01-01 00:00:00', 0, 'intranet', 'http://10.0.0.1/');
        $scd = new SiteContentDetector();

        $this->withInternetFeatures(0, function () use ($scd, $idSite) {
            $scd->detectContent([], $idSite);
        });

        self::assertFalse($scd->wasSiteFetchFailed());
    }

    private function withInternetFeatures(int $enabled, callable $callback): void
    {
        $original = Config::getInstance()->General;

        $general = $original;
        $general['enable_internet_features'] = $enabled;
        Config::getInstance()->General = $general;

        try {
            $callback();
        } finally {
            Config::getInstance()->General = $original;
        }
    }
}
