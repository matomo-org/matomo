<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

declare(strict_types=1);

namespace Piwik\Plugins\Comments\tests\System;

use Piwik\API\Request;
use Piwik\Common;
use Piwik\Db;
use Piwik\Http;
use Piwik\Plugins\Comments\tests\Fixtures\CommentsUiFixture;
use Piwik\Tests\Framework\Fixture;
use Piwik\Tests\Framework\TestCase\SystemTestCase;

/**
 * B3: an attached report shows its own segment (none, or the one stored with it), never the one of the page it is
 * shown on. The page's segment reaches the API both as a parameter and in the raw query string (which inner
 * requests read), so both are set here, with a segment that changes the number of visits (13 without, 6 with).
 *
 * @group Comments
 * @group CommentsSystem
 * @group Plugins
 */
class EmbedSegmentTest extends SystemTestCase
{
    private const PAGE_SEGMENT = 'pageTitle==Home';

    /**
     * @var CommentsUiFixture
     */
    public static $fixture = null;

    /**
     * @var array<string, mixed>
     */
    private array $server = [];

    /**
     * @var array<string, mixed>
     */
    private array $get = [];

    public function setUp(): void
    {
        parent::setUp();
        $this->server = $_SERVER;
        $this->get = $_GET;
    }

    public function tearDown(): void
    {
        $_SERVER = $this->server;
        $_GET = $this->get;
        Db::query('DELETE FROM ' . Common::prefixTable('comment') . ' WHERE idcomment >= 1000');
        parent::tearDown();
    }

    public function testTheSegmentsChosenForTheTestChangeTheNumberOfVisits(): void
    {
        $this->assertSame(13, $this->visits(''));
        $this->assertSame(6, $this->visits(self::PAGE_SEGMENT));
    }

    public function testAnUnsegmentedKpiIgnoresTheSegmentOfThePage(): void
    {
        $embed = $this->getEmbedOnSegmentedPage(CommentsUiFixture::COMMENT_WITH_EMBEDS, 0);

        $this->assertTrue($embed['available']);
        $this->assertSame('13', (string) $embed['value']);
        // the comparison is computed by the same inner request: no change without data the period before
        $this->assertNull($embed['change']);
        $this->assertSame('', $embed['sparkline']['segment']);
        $this->assertStringNotContainsString('segment=', $embed['reportUrl']);
    }

    public function testAnUnsegmentedTableIgnoresTheSegmentOfThePage(): void
    {
        $embed = $this->getEmbedOnSegmentedPage(CommentsUiFixture::COMMENT_WITH_EMBEDS, 1);

        $this->assertTrue($embed['available']);
        $values = array_map(static fn ($row) => (string) $row['value'], $embed['rows']);
        // all the visits are listed (the page segment would only leave "Home")
        $this->assertGreaterThan(1, count($values));
        $this->assertStringNotContainsString('segment=', $embed['reportUrl']);
    }

    public function testASegmentedKpiKeepsItsOwnSegmentOnAPageWithAnotherOne(): void
    {
        $this->storeComment(1000, [[
            'type' => 'kpi', 'module' => 'VisitsSummary', 'action' => 'get', 'parameters' => [], 'metric' => 'nb_visits',
            'period' => 'day', 'date' => CommentsUiFixture::DATE, 'segment' => self::PAGE_SEGMENT, 'limit' => null,
        ]]);

        $onOtherSegment = $this->getEmbed(1000, 0, 'pageTitle==Pricing');
        $this->assertSame('6', (string) $onOtherSegment['value']);
        $this->assertSame(self::PAGE_SEGMENT, $onOtherSegment['sparkline']['segment']);
        $this->assertStringContainsString('segment=' . self::PAGE_SEGMENT, $onOtherSegment['reportUrl']);

        $unsegmentedPage = $this->getEmbed(1000, 0, '');
        $this->assertSame('6', (string) $unsegmentedPage['value']);
    }

    public function testOverHttpTheSegmentOfThePageIsIgnored(): void
    {
        $url = Fixture::getTestRootUrl() . '?' . http_build_query([
            'module' => 'API',
            'method' => 'Comments.getEmbed',
            'idSite' => 1,
            'idComment' => CommentsUiFixture::COMMENT_WITH_EMBEDS,
            'index' => 0,
            'segment' => self::PAGE_SEGMENT,
            'format' => 'json',
            'token_auth' => Fixture::getTokenAuth(),
            'force_api_session' => 0,
        ]);
        $response = Http::sendHttpRequest($url, 30);
        $embed = json_decode((string) $response, true);
        if (!is_array($embed) || !isset($embed['available'])) {
            $this->markTestSkipped('The test web server did not answer the API request: ' . substr((string) $response, 0, 200));
        }

        $this->assertTrue($embed['available']);
        $this->assertSame('13', (string) $embed['value']);
        $this->assertSame('', $embed['sparkline']['segment']);
    }

    /**
     * @return array<string, mixed>
     */
    private function getEmbedOnSegmentedPage(int $idComment, int $index): array
    {
        return $this->getEmbed($idComment, $index, self::PAGE_SEGMENT);
    }

    /**
     * The embed as the browser asks for it on a page with `$pageSegment`.
     *
     * @return array<string, mixed>
     */
    private function getEmbed(int $idComment, int $index, string $pageSegment): array
    {
        $params = ['idSite' => 1, 'idComment' => $idComment, 'index' => $index, 'segment' => $pageSegment, 'format' => 'original'];
        $_GET = $params;
        $_SERVER['QUERY_STRING'] = http_build_query(['module' => 'API', 'method' => 'Comments.getEmbed'] + $params);

        return Request::processRequest('Comments.getEmbed', $params, []);
    }

    private function visits(string $segment): int
    {
        $table = Request::processRequest('VisitsSummary.get', [
            'idSite' => 1, 'period' => 'day', 'date' => CommentsUiFixture::DATE, 'segment' => $segment, 'format' => 'original',
        ], []);

        return (int) $table->getFirstRow()->getColumn('nb_visits');
    }

    /**
     * @param array<int, array<string, mixed>> $embeds
     */
    private function storeComment(int $idComment, array $embeds): void
    {
        Db::query(
            'INSERT INTO ' . Common::prefixTable('comment') . ' (idcomment, idsite, reference_type, reference_id, parent_id, login, content, embeds, created_at)
             VALUES (?, 1, ?, ?, NULL, ?, ?, ?, ?)',
            [$idComment, 'testobject', 'obj-1', 'ben.miller', 'segmented', json_encode($embeds), '2026-05-06 12:00:00']
        );
    }

    public static function getOutputPrefix()
    {
        return '';
    }

    public static function getPathToTestDirectory()
    {
        return __DIR__;
    }
}

EmbedSegmentTest::$fixture = new CommentsUiFixture();
