<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

declare(strict_types=1);

namespace Piwik\Tests\Integration\Updates;

use Piwik\Common;
use Piwik\Container\StaticContainer;
use Piwik\Db;
use Piwik\DbHelper;
use Piwik\Tests\Framework\TestCase\IntegrationTestCase;
use Piwik\Updater;
use Piwik\Updates\Updates_6_1_0_b3;

require_once __DIR__ . '/../../../../core/Updates/6.1.0-b3.php';

/**
 * @group Updates
 */
class Updates610b3Test extends IntegrationTestCase
{
    /** @var array<string, string[]> */
    private array $installedIndexes;

    public function setUp(): void
    {
        parent::setUp();

        $this->installedIndexes = $this->getIndexes();
    }

    public function tearDown(): void
    {
        $table = Common::prefixTable('log_page_view_time');
        Db::exec("DROP TABLE IF EXISTS `$table`");
        Db::exec(DbHelper::getTableCreateSql('log_page_view_time'));

        parent::tearDown();
    }

    public function testConvertsTheTableOfMatomo60AndKeepsItsRows(): void
    {
        $table = Common::prefixTable('log_page_view_time');
        $this->createTableAsInMatomo60();
        Db::query(
            "INSERT INTO `$table` (idsite, idvisit, idlink_va, idpageview, idaction_url, idaction_name, server_time, time_spent)
             VALUES (1, 7, 11, 'aaaaaa', 3, 4, '2026-01-01 10:00:00', 25), (1, 7, 12, 'bbbbbb', 5, NULL, '2026-01-01 10:00:25', 0)"
        );

        $this->runUpdate();

        $this->assertSame($this->installedIndexes, $this->getIndexes());
        $this->assertArrayNotHasKey('idpageviewtime', DbHelper::getTableColumns($table));
        $timeSpentByIdLinkVa = [];
        foreach (Db::fetchAll("SELECT idlink_va, time_spent FROM `$table`") as $row) {
            $timeSpentByIdLinkVa[(int) $row['idlink_va']] = (int) $row['time_spent'];
        }
        $this->assertSame([11 => 25, 12 => 0], $timeSpentByIdLinkVa);
    }

    public function testHasNothingToDoOnceTheTableIsConverted(): void
    {
        $this->createTableAsInMatomo60();
        $this->runUpdate();

        $this->assertSame([], $this->getUpdate()->getMigrations(new Updater()));
    }

    public function testListsTheSameChangeWhenAnEarlierUpdateStillHasToCreateTheTable(): void
    {
        $this->createTableAsInMatomo60();
        $changeForTheMatomo60Table = array_map('strval', $this->getUpdate()->getMigrations(new Updater()));
        $this->assertCount(1, $changeForTheMatomo60Table);

        Db::exec('DROP TABLE `' . Common::prefixTable('log_page_view_time') . '`');

        $this->assertSame($changeForTheMatomo60Table, array_map('strval', $this->getUpdate()->getMigrations(new Updater())));
    }

    public function testFinishesATableThatIsOnlyPartlyConverted(): void
    {
        $table = Common::prefixTable('log_page_view_time');
        // the new key is in place, but the action indexes are missing or still end in time_spent
        Db::exec("ALTER TABLE `$table`
            DROP INDEX index_idvisit_idaction_url_time,
            DROP INDEX index_idvisit_idaction_name_time,
            ADD INDEX index_idvisit_idaction_name_time (idvisit, idaction_name, time_spent)");

        $this->runUpdate();

        $this->assertSame($this->installedIndexes, $this->getIndexes());
    }

    private function createTableAsInMatomo60(): void
    {
        $table = Common::prefixTable('log_page_view_time');

        Db::exec("DROP TABLE `$table`");
        Db::exec("CREATE TABLE `$table` (
            idpageviewtime BIGINT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
            idsite INTEGER(10) UNSIGNED NOT NULL,
            idvisit BIGINT(10) UNSIGNED NOT NULL,
            idlink_va BIGINT(10) UNSIGNED NOT NULL,
            idpageview CHAR(6) CHARACTER SET ascii COLLATE ascii_bin NULL DEFAULT NULL,
            idaction_url INTEGER(10) UNSIGNED NULL DEFAULT NULL,
            idaction_name INTEGER(10) UNSIGNED NULL DEFAULT NULL,
            server_time DATETIME NOT NULL,
            time_spent INTEGER(10) UNSIGNED NOT NULL DEFAULT 0,
              PRIMARY KEY(idpageviewtime),
              UNIQUE KEY unique_idvisit_idlink_va (idvisit, idlink_va),
              INDEX index_idvisit_idpageview (idvisit, idpageview),
              INDEX index_idvisit_server_time (idvisit, server_time),
              INDEX index_idsite_server_time (idsite, server_time),
              INDEX index_idvisit_idaction_url_time (idvisit, idaction_url, time_spent),
              INDEX index_idvisit_idaction_name_time (idvisit, idaction_name, time_spent)
            )");
    }

    private function runUpdate(): void
    {
        $this->getUpdate()->doUpdate(new Updater());
    }

    private function getUpdate(): Updates_6_1_0_b3
    {
        return StaticContainer::get(Updates_6_1_0_b3::class);
    }

    /**
     * @return array<string, string[]> the columns of each index of the table, by index name
     */
    private function getIndexes(): array
    {
        $indexes = [];
        $rows = Db::fetchAll('SHOW INDEX FROM `' . Common::prefixTable('log_page_view_time') . '`');
        foreach ($rows as $row) {
            $indexes[(string) $row['Key_name']][] = (string) $row['Column_name'];
        }
        ksort($indexes);

        return $indexes;
    }
}
