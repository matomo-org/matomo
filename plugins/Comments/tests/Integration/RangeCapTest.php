<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

declare(strict_types=1);

namespace Piwik\Plugins\Comments\tests\Integration;

use Piwik\Common;
use Piwik\Db;
use Piwik\EventDispatcher;
use Piwik\Piwik;
use Piwik\Plugins\Comments\Embeds\EmbedValidator;
use Piwik\Plugins\Comments\tests\Framework\CommentsTestCase;

/**
 * Attached reports cover at most EmbedValidator::MAX_RANGE_DAYS days: longer ranges are refused when previewing and
 * saving, and a stored one renders as "not available" without requesting any data.
 *
 * @group Comments
 * @group CommentsIntegration
 */
class RangeCapTest extends CommentsTestCase
{
    private int $reportRequests = 0;

    public function setUp(): void
    {
        parent::setUp();
        $this->reportRequests = 0;
        // (the event dispatcher is created again for every test)
        EventDispatcher::getInstance()->addObserver('API.Request.dispatch', function ($parameters, $pluginName, $methodName) {
            if ($pluginName === 'API' && $methodName === 'getProcessedReport') {
                $this->reportRequests++;
            }
        });
    }

    public function testTheCapIsOneYear(): void
    {
        $this->assertSame(366, EmbedValidator::MAX_RANGE_DAYS);
        $this->assertFalse(EmbedValidator::exceedsMaxRange('range', '2024-01-01,2024-12-31'));
        $this->assertTrue(EmbedValidator::exceedsMaxRange('range', '2024-01-01,2025-01-01'));
        $this->assertFalse(EmbedValidator::exceedsMaxRange('year', '2024-01-01'));
        $this->assertTrue(EmbedValidator::exceedsMaxRange('range', 'not a range'));
    }

    public function testPreviewAcceptsAYearAndRefusesALongerRange(): void
    {
        $this->as('write1');
        $this->assertArrayHasKey('available', $this->api->previewEmbed(1, $this->embed('range', '2024-01-01,2024-12-31')));

        $this->expectTooLong(fn () => $this->api->previewEmbed(1, $this->embed('range', '2024-01-01,2025-01-01')));
        // several periods that cover more than a year become such a range too
        $this->expectTooLong(fn () => $this->api->previewEmbed(1, $this->embed('day', 'last400')));
    }

    public function testSavingRefusesALongerRangeAndStoresNothing(): void
    {
        $this->as('write1');
        $this->expectTooLong(fn () => $this->addComment('too long', 'obj-1', 0, 1, [$this->embed('range', '2020-01-01,2026-01-01')]));

        $this->assertSame(0, (int) Db::fetchOne('SELECT COUNT(*) FROM ' . Common::prefixTable('comment')));
        $this->assertNotEmpty($this->addComment('a year', 'obj-1', 0, 1, [$this->embed('range', '2025-01-01,2025-12-31')])['id']);
    }

    public function testAStoredLongerRangeIsNotAvailableWithoutRequestingData(): void
    {
        $this->as('write1');
        $comment = $this->addComment('two reports', 'obj-1', 0, 1, [$this->embed('day', '2026-05-01'), $this->embed('day', '2026-05-02')]);
        // the second one stored before the cap existed
        $embeds = json_decode((string) Db::fetchOne('SELECT embeds FROM ' . Common::prefixTable('comment') . ' WHERE idcomment = ?', [$comment['id']]), true);
        $embeds[1]['period'] = 'range';
        $embeds[1]['date'] = '2020-01-01,2026-01-01';
        Db::query('UPDATE ' . Common::prefixTable('comment') . ' SET embeds = ? WHERE idcomment = ?', [json_encode($embeds), $comment['id']]);

        $this->reportRequests = 0;
        $this->assertTrue($this->api->getEmbed(1, $comment['id'], 0)['available']);
        $this->assertGreaterThan(0, $this->reportRequests, 'a report within the cap is requested');

        $this->reportRequests = 0;
        $this->assertSame(['available' => false], $this->api->getEmbed(1, $comment['id'], 1));
        $this->assertSame(0, $this->reportRequests);

        // editing changes the text only (attachments stay as they are), so nothing is saved for the embed and it stays
        // unavailable
        $this->assertTrue($this->api->updateComment(1, $comment['id'], 'edited')['success']);
        $this->assertSame(['available' => false], $this->api->getEmbed(1, $comment['id'], 1));
    }

    /**
     * @return array<string, string>
     */
    private function embed(string $period, string $date): array
    {
        return ['report' => 'VisitsSummary_get', 'metric' => 'nb_visits', 'period' => $period, 'date' => $date, 'segment' => ''];
    }

    private function expectTooLong(callable $call): void
    {
        try {
            $call();
            $this->fail('A range over a year was accepted');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame(Piwik::translate('Comments_ErrorEmbedRangeTooLong', [366]), $e->getMessage());
        }
    }
}
