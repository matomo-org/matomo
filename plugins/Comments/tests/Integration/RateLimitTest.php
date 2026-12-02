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
use Piwik\Config;
use Piwik\Date;
use Piwik\Db;
use Piwik\Piwik;
use Piwik\Plugins\Comments\RateLimit;
use Piwik\Plugins\Comments\tests\Framework\CommentsTestCase;

/**
 * The rate limits on new comments and replies: per user, across websites, deleted comments included, configurable
 * in `[Comments]`; edits and reactions are not limited.
 *
 * @group Comments
 * @group CommentsIntegration
 */
class RateLimitTest extends CommentsTestCase
{
    /**
     * @var mixed the [Comments] section before the test
     */
    private $originalSection;

    public function setUp(): void
    {
        parent::setUp();
        $this->originalSection = Config::getInstance()->Comments;
        $this->limits(3, 300, 5, 86400);
    }

    public function tearDown(): void
    {
        // the config outlives the test: the other tests run with the defaults
        Config::getInstance()->Comments = $this->originalSection;
        parent::tearDown();
    }

    public function testTheDefaultsAreInTheGlobalConfig(): void
    {
        $global = parse_ini_file(PIWIK_INCLUDE_PATH . '/config/global.ini.php', true);

        $this->assertEquals([
            RateLimit::BURST_COMMENTS => 25,
            RateLimit::BURST_SECONDS => 300,
            RateLimit::DAILY_COMMENTS => 150,
            RateLimit::DAILY_SECONDS => 86400,
            RateLimit::GLOBAL_BURST_COMMENTS => 75,
            RateLimit::GLOBAL_BURST_SECONDS => 300,
            RateLimit::GLOBAL_DAILY_COMMENTS => 500,
            RateLimit::GLOBAL_DAILY_SECONDS => 86400,
        ], $global['Comments']);
    }

    public function testTheDefaultBurstLimitAllows25CommentsIn5Minutes(): void
    {
        Config::getInstance()->Comments = [];
        $this->as('write1');
        for ($i = 1; $i <= 25; $i++) {
            $this->addComment('comment ' . $i);
        }

        $this->expectLimit('Comments_ErrorRateLimit', fn () => $this->addComment('the 26th'));
    }

    public function testTheBurstLimitCountsRepliesAndDeletedCommentsAcrossWebsites(): void
    {
        $this->as('superuser');
        $first = $this->addComment('one');
        $this->addComment('a reply', 'obj-1', $first['id']);
        $this->addComment('on website 2', 'site2-a', 0, 2);
        // deleting doesn't give the comment back
        $this->api->deleteComment(1, $first['id']);

        $this->expectLimit('Comments_ErrorRateLimit', fn () => $this->addComment('the 4th'));
        $this->assertSame(3, $this->rows());
    }

    public function testTheLimitIsPerUser(): void
    {
        $this->as('write1');
        for ($i = 1; $i <= 3; $i++) {
            $this->addComment('mine ' . $i);
        }
        $this->expectLimit('Comments_ErrorRateLimit', fn () => $this->addComment('too many'));

        $this->as('view1');
        $this->assertNotEmpty($this->addComment('someone else')['id']);
    }

    public function testCommentsOutsideTheBurstWindowOnlyCountForTheDailyLimit(): void
    {
        $this->as('write1');
        $this->insertOld('write1', 4, Date::now()->subSeconds(600)->getDatetime());

        // 4 in the last 24 hours, none in the last 5 minutes
        $this->assertNotEmpty($this->addComment('the 5th today')['id']);
        $this->expectLimit('Comments_ErrorDailyRateLimit', fn () => $this->addComment('the 6th today'));
    }

    public function testTheDailyLimitHasItsOwnMessageAndIsCheckedFirst(): void
    {
        $this->limits(3, 300, 3, 86400);
        $this->as('write1');
        for ($i = 1; $i <= 3; $i++) {
            $this->addComment('mine ' . $i);
        }

        $this->expectLimit('Comments_ErrorDailyRateLimit', fn () => $this->addComment('too many'));
        $this->assertNotSame(Piwik::translate('Comments_ErrorDailyRateLimit'), Piwik::translate('Comments_ErrorRateLimit'));
    }

    public function testCommentsOlderThanTheDailyWindowDontCount(): void
    {
        $this->as('write1');
        $this->insertOld('write1', 10, Date::now()->subSeconds(86400 + 60)->getDatetime());

        $this->assertNotEmpty($this->addComment('a new day')['id']);
    }

    public function testZeroDisablesALimit(): void
    {
        $this->limits(0, 300, 0, 86400);
        $this->as('write1');
        for ($i = 1; $i <= 8; $i++) {
            $this->addComment('unlimited ' . $i);
        }
        $this->assertSame(8, $this->rows());

        // only the burst limit disabled: the daily one still applies
        $this->limits(0, 300, 9, 86400);
        $this->addComment('the 9th');
        $this->expectLimit('Comments_ErrorDailyRateLimit', fn () => $this->addComment('the 10th'));
    }

    public function testEditsAndReactionsAreNotLimited(): void
    {
        $this->as('write1');
        $comments = [];
        for ($i = 1; $i <= 3; $i++) {
            $comments[] = $this->addComment('mine ' . $i);
        }

        $this->assertTrue($this->api->updateComment(1, $comments[0]['id'], 'edited')['success']);
        $this->assertTrue($this->api->toggleReaction(1, $comments[1]['id'], 'heart')['success']);
    }

    public function testTheCountIsAnIndexRangeScan(): void
    {
        $this->as('write1');
        $this->addComment('one');
        $this->insertOld('view1', 50, Date::now()->subSeconds(600)->getDatetime());
        Db::query('ANALYZE TABLE ' . Common::prefixTable('comment'));

        // (JSON: the default format differs between MySQL versions and MariaDB)
        $plan = (string) Db::fetchOne(
            'EXPLAIN FORMAT=JSON SELECT COUNT(*) FROM ' . Common::prefixTable('comment') . ' WHERE login = ? AND created_at >= ?',
            ['write1', Date::now()->subSeconds(300)->getDatetime()]
        );
        $plan = (string) preg_replace('/\\s+/', ' ', $plan);

        // MySQL 5.7 to 8.3 and MariaDB: "key" and "access_type": "range"; MySQL 8.4+ (JSON format 2): "index_name"
        // and "index_access_type": "index_range_scan"
        $this->assertMatchesRegularExpression('/"(key|index_name)": "index_login_created_at"/', $plan);
        $this->assertMatchesRegularExpression('/"access_type": "range"|"index_access_type": "index_range_scan"/', $plan);
    }

    // global limits

    public function testTheDefaultGlobalBurstLimitAllows75CommentsIn5MinutesFromEveryone(): void
    {
        Config::getInstance()->Comments = [RateLimit::BURST_COMMENTS => 0, RateLimit::DAILY_COMMENTS => 0];
        $this->insertOld('view1', 74, Date::now()->subSeconds(60)->getDatetime());
        $this->as('write1');
        $this->addComment('the 75th');

        $this->as('admin1');
        $this->expectLimit('Comments_ErrorGlobalRateLimit', fn () => $this->addComment('the 76th, by someone else'));
    }

    public function testTheGlobalBurstLimitCountsEveryoneRepliesAndDeletedComments(): void
    {
        $this->globalLimits(3, 300, 0, 86400);
        $this->as('write1');
        $first = $this->addComment('by write1');
        $this->as('view1');
        $this->addComment('a reply by view1', 'obj-1', $first['id']);
        $this->as('superuser');
        $deleted = $this->addComment('by superuser on website 2', 'site2-a', 0, 2);
        $this->api->deleteComment(2, $deleted['id']);

        $this->as('admin1');
        $this->expectLimit('Comments_ErrorGlobalRateLimit', fn () => $this->addComment('the 4th'));
        $this->assertSame(3, $this->rows());
    }

    public function testTheGlobalDailyLimitCountsCommentsOutsideTheBurstWindow(): void
    {
        $this->globalLimits(0, 300, 5, 86400);
        $this->insertOld('view1', 4, Date::now()->subSeconds(7200)->getDatetime());
        $this->as('write1');
        $this->addComment('the 5th today');

        $this->expectLimit('Comments_ErrorGlobalRateLimit', fn () => $this->addComment('the 6th today'));
    }

    public function testCommentsOlderThanTheGlobalWindowsDontCount(): void
    {
        $this->globalLimits(3, 300, 5, 86400);
        $this->insertOld('view1', 10, Date::now()->subSeconds(86400 + 60)->getDatetime());
        $this->as('write1');

        $this->assertNotEmpty($this->addComment('a quiet day')['id']);
    }

    public function testZeroDisablesAGlobalLimit(): void
    {
        $this->globalLimits(0, 300, 0, 86400);
        $this->insertOld('view1', 30, Date::now()->subSeconds(60)->getDatetime());
        $this->as('write1');

        $this->assertNotEmpty($this->addComment('no global limit')['id']);
    }

    public function testThePerUserLimitsAreCheckedFirst(): void
    {
        $this->globalLimits(3, 300, 0, 86400);
        Config::getInstance()->Comments = [RateLimit::BURST_COMMENTS => 3] + Config::getInstance()->Comments;
        $this->as('write1');
        for ($i = 1; $i <= 3; $i++) {
            $this->addComment('mine ' . $i);
        }

        $this->expectLimit('Comments_ErrorRateLimit', fn () => $this->addComment('too many'));
    }

    public function testTheGlobalCheckIsABoundedPrimaryKeyScan(): void
    {
        $this->insertOld('view1', 100, Date::now()->subSeconds(60)->getDatetime());
        Db::query('ANALYZE TABLE ' . Common::prefixTable('comment'));

        $plan = (string) Db::fetchOne('EXPLAIN FORMAT=JSON SELECT created_at FROM ' . Common::prefixTable('comment') . ' ORDER BY idcomment DESC LIMIT 1 OFFSET 74');
        $plan = (string) preg_replace('/\\s+/', ' ', $plan);

        // MySQL 5.7 to 8.3 and MariaDB: "key": "PRIMARY"; MySQL 8.4+ (JSON format 2): "index_name": "PRIMARY"
        $this->assertMatchesRegularExpression('/"(key|index_name)": "PRIMARY"/', $plan);
        $this->assertDoesNotMatchRegularExpression('/"using_filesort": true|"operation": "Sort/', $plan);
    }

    private function globalLimits(int $burst, int $burstSeconds, int $daily, int $dailySeconds): void
    {
        Config::getInstance()->Comments = [
            RateLimit::BURST_COMMENTS => 0,
            RateLimit::DAILY_COMMENTS => 0,
            RateLimit::GLOBAL_BURST_COMMENTS => $burst,
            RateLimit::GLOBAL_BURST_SECONDS => $burstSeconds,
            RateLimit::GLOBAL_DAILY_COMMENTS => $daily,
            RateLimit::GLOBAL_DAILY_SECONDS => $dailySeconds,
        ];
    }

    private function limits(int $burst, int $burstSeconds, int $daily, int $dailySeconds): void
    {
        // (the global limits stay at their defaults)
        Config::getInstance()->Comments = [
            RateLimit::BURST_COMMENTS => $burst,
            RateLimit::BURST_SECONDS => $burstSeconds,
            RateLimit::DAILY_COMMENTS => $daily,
            RateLimit::DAILY_SECONDS => $dailySeconds,
        ];
    }

    private function expectLimit(string $key, callable $call): void
    {
        try {
            $call();
            $this->fail('The rate limit did not apply');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame(Piwik::translate($key), $e->getMessage());
        }
    }

    private function insertOld(string $login, int $count, string $createdAt): void
    {
        for ($i = 0; $i < $count; $i++) {
            Db::query(
                'INSERT INTO ' . Common::prefixTable('comment') . " (idsite, reference_type, reference_id, login, content, created_at) VALUES (1, ?, 'old', ?, 'old', ?)",
                [self::REF, $login, $createdAt]
            );
        }
    }

    private function rows(): int
    {
        return (int) Db::fetchOne('SELECT COUNT(*) FROM ' . Common::prefixTable('comment'));
    }
}
