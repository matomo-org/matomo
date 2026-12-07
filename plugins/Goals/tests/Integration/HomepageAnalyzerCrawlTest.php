<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\Goals\tests\Integration;

use Piwik\Config;
use Piwik\Plugins\Goals\Recommendations\HomepageAnalyzer;
use Piwik\Plugins\SitesManager\API as SitesManagerAPI;
use Piwik\Site;
use Piwik\Tests\Framework\Fixture;
use Piwik\Tests\Framework\TestCase\IntegrationTestCase;

/**
 * @group Goals
 * @group Plugins
 * @group GoalRecommendationsTest
 */
class HomepageAnalyzerCrawlTest extends IntegrationTestCase
{
    /**
     * @var int
     */
    private $idSite;

    public function setUp(): void
    {
        parent::setUp();
        $this->idSite = Fixture::createWebsite('2024-01-01 00:00:00', 0, false, 'http://example.com');
    }

    public function testCrawlFollowsCanonicalRedirectAndKeepsAbsoluteSameOriginLinks()
    {
        $analyzer = $this->makeAnalyzer([
            // configured apex URL redirects to www; links on the page are absolute www URLs
            'http://example.com/' => [
                'status' => 200,
                'headers' => [],
                'data' => '<html><body>'
                    . '<a href="https://www.example.com/pricing">Pricing</a>'
                    . '<a href="https://www.example.com/contact">Contact us</a>'
                    . '</body></html>',
                'effectiveUrl' => 'https://www.example.com/',
            ],
            'https://www.example.com/pricing' => [
                'status' => 200,
                'headers' => [],
                'data' => '<html><body><a href="/contact">Contact</a></body></html>',
                'effectiveUrl' => 'https://www.example.com/pricing',
            ],
            'https://www.example.com/contact' => [
                'status' => 200,
                'headers' => [],
                'data' => '<html><body><form action="/contact"><input type="email"></form></body></html>',
                'effectiveUrl' => 'https://www.example.com/contact',
            ],
        ]);

        $analysis = $analyzer->analyze($this->idSite);

        $this->assertNotNull($analysis);
        // the crawl re-anchored on the effective origin
        $this->assertSame('https://www.example.com/', $analysis['url']);
        // absolute www links were treated as same-origin and crawled
        $this->assertSame(3, $analysis['pagesCrawled']);
        $targets = array_column($analysis['links'], 'linkTarget');
        $this->assertContains('/pricing', $targets);
        $this->assertContains('/contact', $targets);
    }

    public function testFailureReasonIsResetBetweenScansAndIgnoresFailedSecondaryPages(): void
    {
        $analyzer = $this->makeAnalyzer([
            'http://example.com/' => [
                'status' => 200,
                'data' => '<html><a href="/contact">Contact us</a></html>',
            ],
            'http://example.com/contact' => ['status' => 403],
            'http://example.com/no-status' => ['data' => '<html></html>'],
        ]);

        $this->assertNull($analyzer->analyzeUrl('http://example.com/no-status'));
        $this->assertSame('The homepage returned no valid HTTP status.', $analyzer->getLastFailureReason());
        $this->assertSame('http_error', $analyzer->getLastFailureCode());
        $this->assertNull($analyzer->analyzeUrl('http://example.com/no-response'));
        $this->assertSame('The homepage request returned no response.', $analyzer->getLastFailureReason());
        $this->assertSame('transport_error', $analyzer->getLastFailureCode());
        $this->assertNull($analyzer->analyzeUrl('ftp://example.com'));
        $this->assertSame('The homepage URL is invalid or does not use HTTP(S).', $analyzer->getLastFailureReason());
        $this->assertSame('invalid_url', $analyzer->getLastFailureCode());

        $analysis = $analyzer->analyze($this->idSite);
        $this->assertNotNull($analysis);
        $this->assertSame(1, $analysis['crawl']['blockedPages']);
        $this->assertNull($analyzer->getLastFailureReason());
        $this->assertNull($analyzer->getLastFailureCode());

        Site::setSiteFromArray($this->idSite, ['main_url' => '']);
        $this->assertNull($analyzer->analyze($this->idSite));
        $this->assertSame('no_url', $analyzer->getLastFailureCode());
        Site::clearCache();
    }

    public function testCrawlRewritesLinksToTheSameOriginPageTheyRedirectTo()
    {
        $analyzer = $this->makeAnalyzer([
            'http://example.com/' => [
                'status' => 200,
                'headers' => [],
                'data' => '<html><body><a href="/docs/installation/">Install</a><a href="/old-home">Home</a><a href="/go/partner">Partner</a></body></html>',
                'effectiveUrl' => 'http://example.com/',
            ],
            'http://example.com/docs/installation/' => [
                'status' => 200,
                'headers' => [],
                'data' => '<html><body>Install</body></html>',
                'effectiveUrl' => 'http://example.com/faq/installing/',
            ],
            'http://example.com/old-home' => [
                'status' => 200,
                'headers' => [],
                'data' => '<html><body>Home</body></html>',
                'effectiveUrl' => 'http://example.com/',
            ],
            'http://example.com/go/partner' => [
                'status' => 200,
                'headers' => [],
                'data' => '<html><body>Partner</body></html>',
                'effectiveUrl' => 'http://partner.org/',
            ],
        ]);

        $analysis = $analyzer->analyze($this->idSite);

        $targets = array_column($analysis['links'], 'linkTarget');
        $this->assertContains('/faq/installing', $targets);
        $this->assertNotContains('/docs/installation', $targets);
        $this->assertNotContains('/old-home', $targets);
        $this->assertNotContains('/go/partner', $targets);
    }

    public function testLinksBeyondTheCrawlBudgetAreProbedForRedirects()
    {
        $analyzer = $this->makeAnalyzer([
            'http://example.com/' => [
                'status' => 200,
                'headers' => [],
                'data' => '<html><body><a href="/docs/installation/">Install</a><a href="/old-pricing">Pricing</a></body></html>',
                'effectiveUrl' => 'http://example.com/',
            ],
            'http://example.com/docs/installation/' => [
                'status' => 200,
                'headers' => [],
                'data' => '',
                'effectiveUrl' => 'http://example.com/faq/installing/',
            ],
            'http://example.com/old-pricing' => [
                'status' => 404,
                'headers' => [],
                'data' => '',
                'effectiveUrl' => 'http://example.com/not-found',
            ],
        ]);
        Config::getInstance()->Goals['recommendation_max_crawl_pages'] = 1;

        $analysis = $analyzer->analyze($this->idSite);

        $this->assertSame(1, $analysis['pagesCrawled']);
        // a redirect to an error page keeps the linked path
        $this->assertEqualsCanonicalizing(['/faq/installing', '/old-pricing'], array_column($analysis['links'], 'linkTarget'));
        // probes only need the status and final URL
        $this->assertSame(1024, $analyzer->requestedBytes['http://example.com/docs/installation/']);
    }

    /**
     * @dataProvider getLinkOrders
     */
    public function testLinksLandingOnOnePageKeepTheMostLinkedSourceWhateverTheOrder(string $homepageLinks)
    {
        $analyzer = $this->makeAnalyzer([
            'http://example.com/' => [
                'status' => 200,
                'headers' => [],
                'data' => '<html><body>' . $homepageLinks . '</body></html>',
                'effectiveUrl' => 'http://example.com/',
            ],
            'http://example.com/download' => [
                'status' => 200,
                'headers' => [],
                'data' => '',
                'effectiveUrl' => 'http://example.com/faq/installing',
            ],
            'http://example.com/get-matomo' => [
                'status' => 200,
                'headers' => [],
                'data' => '',
                'effectiveUrl' => 'http://example.com/faq/installing',
            ],
        ]);
        Config::getInstance()->Goals['recommendation_max_crawl_pages'] = 1;

        $analysis = $analyzer->analyze($this->idSite);

        $this->assertSame(['/faq/installing'], array_column($analysis['links'], 'linkTarget'));
        $this->assertSame('/download', $analysis['links'][0]['sourceTarget']);
    }

    public function getLinkOrders(): iterable
    {
        $direct = '<a href="/faq/installing">FAQ</a>';
        $download = '<a href="/download">Download</a><a href="/download">Get it</a>';
        $getMatomo = '<a href="/get-matomo">Get Matomo</a>';

        yield 'direct link first' => [$direct . $download . $getMatomo];
        yield 'redirected links first' => [$getMatomo . $download . $direct];
    }

    public function testCrawlSkipsPagesThatRedirectOffOrigin()
    {
        $analyzer = $this->makeAnalyzer([
            'http://example.com/' => [
                'status' => 200,
                'headers' => [],
                'data' => '<html><body>'
                    . '<a href="/services">Services</a>'
                    . '</body></html>',
                'effectiveUrl' => 'http://example.com/',
            ],
            // /services silently redirects to a different site
            'http://example.com/services' => [
                'status' => 200,
                'headers' => [],
                'data' => '<html><body><a href="/partner-offer">Offer</a></body></html>',
                'effectiveUrl' => 'https://business.partner.example/services',
            ],
        ]);

        $analysis = $analyzer->analyze($this->idSite);

        $this->assertNotNull($analysis);
        // only the homepage was ingested; the off-origin page was dropped
        $this->assertSame(1, $analysis['pagesCrawled']);
        $this->assertNotContains('/partner-offer', array_column($analysis['links'], 'linkTarget'));
    }

    public function testCrawlKeepsTrailingSlashForFetchingButNotForPatterns()
    {
        $analyzer = $this->makeAnalyzer([
            'http://example.com/' => [
                'status' => 200,
                'headers' => [],
                'data' => '<html><body><a href="/lavazza/">Lavazza</a><a href="/lavazza">Lavazza</a></body></html>',
                'effectiveUrl' => 'http://example.com/',
            ],
            // Shopware style servers answer 404 without the slash, so the slashed form must be requested
            'http://example.com/lavazza/' => [
                'status' => 200,
                'headers' => [],
                'data' => '<html><body><a href="/checkout/cart/">Warenkorb</a></body></html>',
                'effectiveUrl' => 'http://example.com/lavazza/',
            ],
        ]);

        $analysis = $analyzer->analyze($this->idSite);

        $this->assertNotNull($analysis);
        $this->assertSame(2, $analysis['pagesCrawled']);
        $targets = array_column($analysis['links'], 'linkTarget');
        sort($targets);
        $this->assertSame(['/checkout/cart', '/lavazza'], $targets);
        $this->assertSame(['/', '/lavazza'], array_column($analysis['pages'], 'path'));
    }

    public function testCrawlExtractsContentLinksBehindLargeMenusAndDetectsThePlatform()
    {
        $menu = '';
        for ($i = 1; $i <= 60; $i++) {
            $menu .= '<a href="/menu-' . $i . '">Menu ' . $i . '</a>';
        }
        $analyzer = $this->makeAnalyzer([
            'http://example.com/' => [
                'status' => 200,
                'headers' => [],
                'data' => '<html><head><title>Shop</title>'
                    . '<script src="https://cdn.shopify.com/s/files/theme.js"></script></head>'
                    . '<script type="application/ld+json">{"@type":"Product","name":"Shoe"}</script></head>'
                    . '<body><nav>' . $menu . '</nav><main><h1>Welcome</h1>'
                    . '<a class="btn" href="/pages/contact">Contact</a>'
                    . '<form action="/cart/add"><input name="id" type="hidden"><button>Add</button></form>'
                    . '</main></body></html>',
                'effectiveUrl' => 'http://example.com/',
            ],
        ]);

        $analysis = $analyzer->analyze($this->idSite);

        $this->assertNotNull($analysis);
        // the 61st anchor in document order is still extracted
        $this->assertContains('/pages/contact', array_column($analysis['links'], 'linkTarget'));
        $this->assertSame('shopify', $analysis['platform']);
        $this->assertSame(
            [['path' => '/', 'title' => 'Shop', 'heading' => 'Welcome', 'types' => ['Product'], 'hasAddToCart' => true]],
            $analysis['pages']
        );
        // the contact link is a hero call to action, the menu links are not
        $contact = array_values(array_filter($analysis['links'], function (array $link): bool {
            return $link['linkTarget'] === '/pages/contact';
        }))[0];
        $this->assertSame(1, $contact['heroCount']);
        $this->assertSame(1, $contact['buttonLikeCount']);
    }

    public function testCrawlQueuesNewLinksPerPageInsteadOfRepeatedNavigation()
    {
        $nav = '';
        for ($i = 1; $i <= 45; $i++) {
            $nav .= '<a href="/nav-' . $i . '">Nav ' . $i . '</a>';
        }
        $responses = [
            'http://example.com/' => [
                'status' => 200,
                'headers' => [],
                'data' => '<html><body><nav>' . $nav . '</nav></body></html>',
                'effectiveUrl' => 'http://example.com/',
            ],
        ];
        for ($i = 1; $i <= 45; $i++) {
            // every nav page repeats the navigation and links one deeper page
            $responses['http://example.com/nav-' . $i] = [
                'status' => 200,
                'headers' => [],
                'data' => '<html><body><nav>' . $nav . '</nav><main><a href="/deep-' . $i . '">Deep</a></main></body></html>',
                'effectiveUrl' => 'http://example.com/nav-' . $i,
            ];
            $responses['http://example.com/deep-' . $i] = [
                'status' => 200,
                'headers' => [],
                'data' => '<html><body><form action="/deep-' . $i . '"><input type="email"><textarea></textarea></form></body></html>',
                'effectiveUrl' => 'http://example.com/deep-' . $i,
            ];
        }
        $analysis = $this->makeAnalyzer($responses)->analyze($this->idSite);

        $this->assertNotNull($analysis);
        // 50 pages: the homepage, the nav pages and deep pages, not 41 nav pages and nothing else
        $this->assertSame(50, $analysis['pagesCrawled']);
        $this->assertContains('/deep-1', array_column($analysis['pages'], 'path'));
        $this->assertSame(['email', 'textarea'], $analysis['forms'][0]['fieldTypes']);
    }

    public function testCrawlFlagsABigHomepageWithHardlyAnyLinksAsRenderedInTheBrowser()
    {
        $analyzer = $this->makeAnalyzer([
            'http://example.com/' => [
                'status' => 200,
                'headers' => [],
                'data' => '<html><body><a href="/help">Help</a>' . str_repeat('<script>var x = "' . str_repeat('a', 100) . '";</script>', 1400) . '</body></html>',
                'effectiveUrl' => 'http://example.com/',
            ],
            'http://example.com/help' => [
                'status' => 403,
                'headers' => [],
                'data' => '<html><body>blocked</body></html>',
                'effectiveUrl' => 'http://example.com/help',
            ],
        ]);

        $analysis = $analyzer->analyze($this->idSite);

        $this->assertNotNull($analysis);
        $this->assertTrue($analysis['crawl']['homepageClientSideRendered']);
        $this->assertSame(1, $analysis['crawl']['blockedPages']);
        $this->assertSame(0, $analysis['crawl']['failedFetches']);
        $this->assertFalse($analysis['crawl']['deadlineReached']);
        $this->assertSame($analysis['crawl'], $analyzer->getLastCrawlStats());
    }

    public function testLinksToHostsTheTrackerCountsAsTheSiteAreNoExternalLinks()
    {
        SitesManagerAPI::getInstance()->addSiteAliasUrls($this->idSite, ['https://shop.example.com']);
        $analyzer = $this->makeAnalyzer([
            'http://example.com/' => [
                'status' => 200,
                'headers' => [],
                'data' => '<html><head><script>_paq.push(["setDomains", ["*.example.net"]]);</script></head><body>'
                    . '<a href="https://shop.example.com/free-trial/">Free trial</a>'
                    . '<a href="https://app.example.net/signup">Sign up</a>'
                    . '<a href="https://partner.example.org/">Partner</a>'
                    . '</body></html>',
                'effectiveUrl' => 'http://example.com/',
            ],
        ]);

        $analysis = $analyzer->analyze($this->idSite);

        $this->assertEqualsCanonicalizing(['*.example.net', 'example.com', 'shop.example.com'], $analysis['internalHosts']);
        $this->assertSame(['partner.example.org'], array_column($analysis['externalLinks'], 'host'));
        $this->assertEqualsCanonicalizing(['shop.example.com', 'app.example.net'], array_column($analysis['internalHostLinks'], 'host'));
        $this->assertSame(['partner.example.org' => 1], $analysis['manualSignals']['outlinkHosts']);
    }

    public function testTagManagerContainerDomainsAreInternalHosts()
    {
        $analyzer = $this->makeAnalyzer([
            'http://example.com/' => [
                'status' => 200,
                'headers' => [],
                'data' => '<html><head><script>g.src="https://cdn.example.org/example.com/container_Ab12Cd.js";</script></head><body>'
                    . '<a href="https://shop.example.com/">Shop</a>'
                    . '</body></html>',
                'effectiveUrl' => 'http://example.com/',
            ],
            'https://cdn.example.org/example.com/container_Ab12Cd.js' => [
                'status' => 200,
                'headers' => [],
                'data' => 'window.MatomoTagManager.addContainer({"variables":[{"domains":["*.example.com"],"trackingType":"pageview"}]});',
            ],
        ]);

        $analysis = $analyzer->analyze($this->idSite);

        $this->assertContains('*.example.com', $analysis['internalHosts']);
        $this->assertSame([], $analysis['externalLinks']);
        $this->assertSame(['shop.example.com'], array_column($analysis['internalHostLinks'], 'host'));
    }

    /**
     * @param array<string, array<string, mixed>> $responsesByUrl
     */
    private function makeAnalyzer(array $responsesByUrl): HomepageAnalyzer
    {
        return new class ($responsesByUrl) extends HomepageAnalyzer {
            /** @var array<string, array<string, mixed>> */
            private $responsesByUrl;

            public function __construct(array $responsesByUrl)
            {
                parent::__construct();
                $this->responsesByUrl = $responsesByUrl;
            }

            /** @var array<string, int> url => requested byte limit */
            public $requestedBytes = [];

            protected function fetchHomepage(string $url, int $timeout, int $maxBytes = 2000000): ?array
            {
                $this->requestedBytes[$url] = $maxBytes;
                return $this->responsesByUrl[$url] ?? null;
            }
        };
    }
}
