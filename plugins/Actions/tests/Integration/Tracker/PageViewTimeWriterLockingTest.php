<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\Actions\tests\Integration\Tracker;

use Piwik\Common;
use Piwik\Db;
use Piwik\Plugins\Actions\Tracker\PageViewTimeWriter;
use Piwik\Tests\Framework\Fixture;
use Piwik\Tests\Framework\TestCase\IntegrationTestCase;
use Piwik\Tracker;
use Piwik\Tracker\Action;
use Piwik\Tracker\Cache;
use Piwik\Tracker\Request;
use Piwik\Tracker\Visit\VisitProperties;

/**
 * Runs the writer in a tracker transaction while a second connection plays a queued-tracking
 * worker that processes a neighbouring visit, so the writer must not lock that visit's rows.
 *
 * @group Actions
 * @group PageViewTime
 * @group Plugins
 * @group Tracker
 */
class PageViewTimeWriterLockingTest extends IntegrationTestCase
{
    private const SERVER_TIME = '2026-10-19 04:00:00';

    /** @var \mysqli|null */
    private $otherWorker;

    public function setUp(): void
    {
        parent::setUp();

        if (!function_exists('mysqli_poll')) {
            $this->markTestSkipped('The second worker needs mysqli with mysqlnd for its async query');
        }

        Fixture::createWebsite('2026-01-01 00:00:00');
        Cache::deleteTrackerCache();
    }

    public function tearDown(): void
    {
        if ($this->otherWorker) {
            $this->otherWorker->close();
            $this->otherWorker = null;
        }
        Tracker::disconnectCachedDbConnection();

        parent::tearDown();
    }

    public function getVisitsWithoutRowToClose(): iterable
    {
        yield 'first pageview of a new visit' => [true];
        yield 'visit started before log_page_view_time existed' => [false];
    }

    /**
     * @dataProvider getVisitsWithoutRowToClose
     */
    public function testClosingThePreviousPageViewDoesNotLockThePreviousVisitRows(bool $isNewVisit)
    {
        $this->insertRow(1, 1, 'aaaaaa', 0);

        // The other worker tracks two pageviews for visit 1 in one batch. The second lands in
        // the index gap between visit 1's last row and visit 2.
        $this->startOtherWorker();
        $this->queryOtherWorker($this->getInsertSql(1, 2, 'bbbbbb', 10));
        $this->queryOtherWorker($this->getInsertSql(1, 3, 'cccccc', 20, delayed: true), MYSQLI_ASYNC);

        $pageView = $this->createMock(Action::class);
        $pageView->method('getActionType')->willReturn(Action::TYPE_PAGE_URL);
        $pageView->method('getIdLinkVisitAction')->willReturn(10);
        $pageView->method('getIdActionUrl')->willReturn(1);
        $pageView->method('getIdActionName')->willReturn(2);

        $this->assertNoDeadlock(function () use ($pageView, $isNewVisit) {
            (new PageViewTimeWriter())->write($pageView, new VisitProperties(['idvisit' => 2]), $this->makeRequest('dddddd', $isNewVisit));
        });
    }

    public function testUpdatingAPageViewWithoutRowDoesNotLockThePreviousVisitRows()
    {
        $this->insertRow(1, 1, 'aaaaaa', 0);

        $this->startOtherWorker();
        $this->queryOtherWorker($this->getInsertSql(1, 2, 'bbbbbb', 10));
        $this->queryOtherWorker($this->getInsertSql(1, 3, 'cccccc', 20, delayed: true), MYSQLI_ASYNC);

        // A heartbeat for a pv_id that visit 2 has no row for, e.g. a visit started before the table existed.
        $this->assertNoDeadlock(function () {
            (new PageViewTimeWriter())->write(null, new VisitProperties(['idvisit' => 2]), $this->makeRequest('zzzzzz', false));
        });
    }

    public function testAPageViewThatCannotCloseThePreviousOneIsStillStoredAndLeavesNoTransactionOpen()
    {
        $this->insertRow(2, 1, 'aaaaaa', 0);

        // Another connection holds the previous row, so the writer's statement runs into the lock timeout.
        $this->startOtherWorker();
        $this->queryOtherWorker("SELECT idlink_va FROM `{$this->table()}` WHERE idvisit = 2 AND idlink_va = 1 FOR UPDATE");

        $pageView = $this->createMock(Action::class);
        $pageView->method('getActionType')->willReturn(Action::TYPE_PAGE_URL);
        $pageView->method('getIdLinkVisitAction')->willReturn(10);
        $pageView->method('getIdActionUrl')->willReturn(1);
        $pageView->method('getIdActionName')->willReturn(2);

        $db = Tracker::getDatabase();
        $db->query('SET SESSION innodb_lock_wait_timeout = 1');

        $writerError = null;
        try {
            (new PageViewTimeWriter())->write($pageView, new VisitProperties(['idvisit' => 2]), $this->makeRequest('bbbbbb', false));
        } catch (\Exception $e) {
            $writerError = $e->getMessage();
        }
        $this->otherWorker->rollback();

        $this->assertNotNull($writerError, 'The caller has to hear about the failed update');
        $this->assertStringContainsString('Lock wait timeout', $writerError);
        $this->assertFalse($db->isInTransaction(), 'The visit update that follows must not end up in a transaction');

        $rows = Db::fetchAll("SELECT idlink_va, time_spent FROM `{$this->table()}` WHERE idvisit = 2 ORDER BY idlink_va");
        $this->assertEquals([['idlink_va' => 1, 'time_spent' => 0], ['idlink_va' => 10, 'time_spent' => 0]], $rows);
    }

    public function testAPreviousPageViewDeletedWhileThePageViewIsWrittenLeavesNoRowBehind()
    {
        $this->insertRow(2, 1, 'aaaaaa', 0);

        // The other worker deletes the visit's row and commits a second later. Until then the
        // writer still finds the row and waits for it.
        $this->startOtherWorker(inTransaction: false);
        $this->queryOtherWorker("DELETE FROM `{$this->table()}` WHERE idvisit = 2 AND idlink_va = 1 AND SLEEP(1) = 0", MYSQLI_ASYNC);

        $pageView = $this->createMock(Action::class);
        $pageView->method('getActionType')->willReturn(Action::TYPE_PAGE_URL);
        $pageView->method('getIdLinkVisitAction')->willReturn(10);
        $pageView->method('getIdActionUrl')->willReturn(1);
        $pageView->method('getIdActionName')->willReturn(2);

        $this->waitUntilOtherWorkerHoldsARowLock();

        $deletesBefore = $this->countTrackerDeletes();
        (new PageViewTimeWriter())->write($pageView, new VisitProperties(['idvisit' => 2]), $this->makeRequest('bbbbbb', false));
        $this->otherWorker->reap_async_query();

        $this->assertSame(1, $this->countTrackerDeletes() - $deletesBefore, 'The writer removes the row its statement left');

        $rows = Db::fetchAll("SELECT idlink_va, idpageview, time_spent FROM `{$this->table()}` WHERE idvisit = 2 ORDER BY idlink_va");
        $this->assertEquals([['idlink_va' => 10, 'idpageview' => 'bbbbbb', 'time_spent' => 0]], $rows);
    }

    public function testTwoWorkersClosingTheSamePageViewWaitForEachOtherWithoutADeadlock()
    {
        $this->insertRow(2, 1, 'aaaaaa', 0);

        // The other worker has closed the previous row in its batch and stores the writer's
        // pageview too, as a retry of that request would, while the writer waits for the previous
        // row. The writer's statement names the previous row first, so it holds nothing yet. If
        // it wrote its new row first, each would wait for the other's row.
        $this->startOtherWorker();
        $this->queryOtherWorker("UPDATE `{$this->table()}` SET time_spent = 5 WHERE idvisit = 2 AND idlink_va = 1");
        $this->queryOtherWorker($this->getInsertSql(2, 10, 'bbbbbb', 30, delayed: true), MYSQLI_ASYNC);

        $pageView = $this->createMock(Action::class);
        $pageView->method('getActionType')->willReturn(Action::TYPE_PAGE_URL);
        $pageView->method('getIdLinkVisitAction')->willReturn(10);
        $pageView->method('getIdActionUrl')->willReturn(1);
        $pageView->method('getIdActionName')->willReturn(2);

        $db = Tracker::getDatabase();
        $db->query('SET SESSION innodb_lock_wait_timeout = 2');

        // The other worker never commits here, so the writer gives up waiting. Neither may be picked as a deadlock victim.
        $writerError = '';
        try {
            (new PageViewTimeWriter())->write($pageView, new VisitProperties(['idvisit' => 2]), $this->makeRequest('bbbbbb', false));
        } catch (\Exception $e) {
            $writerError = $e->getMessage();
        }

        $otherWorkerError = null;
        try {
            if ($this->otherWorker->reap_async_query() === false) {
                $otherWorkerError = $this->otherWorker->error;
            }
        } catch (\mysqli_sql_exception $e) {
            $otherWorkerError = $e->getMessage();
        }
        $this->otherWorker->rollback();

        $this->assertStringContainsString('Lock wait timeout', $writerError);
        $this->assertNull($otherWorkerError, 'The other worker failed');
        $this->assertFalse($db->isInTransaction());
    }

    private function waitUntilOtherWorkerHoldsARowLock(): void
    {
        $sql = 'SELECT COUNT(*) FROM information_schema.innodb_trx WHERE trx_mysql_thread_id = ? AND trx_rows_locked > 0';

        for ($try = 0; $try < 300; $try++) {
            if (Db::fetchOne($sql, [$this->otherWorker->thread_id]) > 0) {
                return;
            }
            usleep(10000);
        }

        $this->fail('The other worker did not lock a row');
    }

    private function countTrackerDeletes(): int
    {
        return (int) Tracker::getDatabase()->fetchRow("SHOW SESSION STATUS LIKE 'Com_delete'")['Value'];
    }

    private function assertNoDeadlock(callable $writeInTrackerTransaction): void
    {
        $db = Tracker::getDatabase();
        $db->query('SET SESSION innodb_lock_wait_timeout = 3');
        $transactionId = $db->beginTransaction();

        $writerError = null;
        try {
            $writeInTrackerTransaction();
        } catch (\Exception $e) {
            $writerError = $e->getMessage();
        }

        // The MYSQLI tracker adapter turns mysqli exceptions off process-wide when it connects,
        // so a failed reap may return false instead of throwing.
        $otherWorkerError = null;
        try {
            if ($this->otherWorker->reap_async_query() === false) {
                $otherWorkerError = $this->otherWorker->error;
            }
        } catch (\mysqli_sql_exception $e) {
            $otherWorkerError = $e->getMessage();
        }

        if ($writerError === null) {
            $db->rollBack($transactionId);
        }
        $this->otherWorker->rollback();

        $this->assertNull($writerError, 'The writer failed');
        $this->assertNull($otherWorkerError, 'The other worker failed');
    }

    private function startOtherWorker(bool $inTransaction = true): void
    {
        $config = Db::getDatabaseConfig();

        $this->otherWorker = new \mysqli($config['host'], $config['username'], $config['password'], $config['dbname'], (int) $config['port']);
        if ($this->otherWorker->connect_error) {
            throw new \Exception('The other worker could not connect: ' . $this->otherWorker->connect_error);
        }
        $this->queryOtherWorker('SET SESSION innodb_lock_wait_timeout = 3');
        if ($inTransaction) {
            $this->queryOtherWorker('START TRANSACTION');
        }
    }

    /**
     * Throws whatever the global mysqli report mode is, see assertNoDeadlock().
     */
    private function queryOtherWorker(string $sql, int $resultMode = MYSQLI_STORE_RESULT): void
    {
        if ($this->otherWorker->query($sql, $resultMode) === false) {
            throw new \Exception('The other worker failed: ' . $this->otherWorker->error);
        }
    }

    /**
     * A delayed INSERT runs once the writer had a second to take its locks and start waiting.
     */
    private function getInsertSql(int $idVisit, int $idLinkVa, string $pvId, int $secondsAfterBase, bool $delayed = false): string
    {
        $serverTime = date('Y-m-d H:i:s', strtotime(self::SERVER_TIME) + $secondsAfterBase);
        return "INSERT INTO `{$this->table()}` (idsite, idvisit, idlink_va, idpageview, server_time, time_spent)
                SELECT 1, $idVisit, $idLinkVa, '$pvId', '$serverTime', 0 FROM DUAL" . ($delayed ? ' WHERE SLEEP(1) = 0' : '');
    }

    private function insertRow(int $idVisit, int $idLinkVa, string $pvId, int $secondsAfterBase): void
    {
        Db::query($this->getInsertSql($idVisit, $idLinkVa, $pvId, $secondsAfterBase));
    }

    private function makeRequest(string $pvId, bool $isNewVisit): Request
    {
        $request = new Request(['idsite' => 1, 'pv_id' => $pvId]);
        $request->setCurrentTimestamp(strtotime(self::SERVER_TIME) + 30);
        $request->setMetadata('CoreHome', 'isNewVisit', $isNewVisit);
        return $request;
    }

    private function table(): string
    {
        return Common::prefixTable(PageViewTimeWriter::TABLE);
    }
}
