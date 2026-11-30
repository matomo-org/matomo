<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

declare(strict_types=1);

namespace Piwik\Updates;

use Piwik\Common;
use Piwik\Db;
use Piwik\DbHelper;
use Piwik\Updater;
use Piwik\Updater\Migration\Factory as MigrationFactory;
use Piwik\Updates;

/**
 * Makes (idvisit, idlink_va) the primary key of log_page_view_time and leaves the tracker fewer indexes to
 * maintain on every hit. The two action indexes now end in server_time instead of time_spent, so a change of
 * time_spent no longer rewrites them.
 */
class Updates_6_1_0_b3 extends Updates
{
    private const PRIMARY_KEY = ['idvisit', 'idlink_va'];

    private const REMOVED_INDEXES = ['unique_idvisit_idlink_va', 'index_idvisit_idpageview'];

    private const ACTION_INDEXES = [
        'index_idvisit_idaction_url_time' => ['idvisit', 'idaction_url', 'server_time'],
        'index_idvisit_idaction_name_time' => ['idvisit', 'idaction_name', 'server_time'],
    ];

    /**
     * The indexes 6.0.0-b6 creates the table with.
     */
    private const INDEXES_OF_MATOMO_6_0 = [
        'PRIMARY' => ['idpageviewtime'],
        'unique_idvisit_idlink_va' => ['idvisit', 'idlink_va'],
        'index_idvisit_idpageview' => ['idvisit', 'idpageview'],
        'index_idvisit_idaction_url_time' => ['idvisit', 'idaction_url', 'time_spent'],
        'index_idvisit_idaction_name_time' => ['idvisit', 'idaction_name', 'time_spent'],
    ];

    private MigrationFactory $migration;

    public function __construct(MigrationFactory $factory)
    {
        $this->migration = $factory;
    }

    public function getMigrations(Updater $updater)
    {
        $table = Common::prefixTable('log_page_view_time');

        // Built from what the table has, so a table that is partly or fully converted gets only the missing
        // parts. A fixed statement fails as a whole on the first index that is already gone.
        if (DbHelper::tableExists($table)) {
            $hasIdColumn = !empty(Db::fetchAll("SHOW COLUMNS FROM `$table` LIKE 'idpageviewtime'"));
            $changes = $this->getMissingChanges($this->getIndexColumns($table), $hasIdColumn);
        } else {
            // An update from before 6.0.0-b6 lists the changes of all its updates before it runs the first one.
            // 6.0.0-b6 creates the table, and this is asked again once it has.
            $changes = $this->getMissingChanges(self::INDEXES_OF_MATOMO_6_0, true);
        }

        if (empty($changes)) {
            return [];
        }

        return [
            // one statement, so the table is rebuilt once
            $this->migration->db->sql("ALTER TABLE `$table` " . implode(', ', $changes)),
        ];
    }

    /**
     * @return void
     */
    public function doUpdate(Updater $updater)
    {
        $updater->executeMigrations(__FILE__, $this->getMigrations($updater));
    }

    public static function isMajorUpdate()
    {
        return true;
    }

    /**
     * @param array<string, string[]> $indexes the columns of each index the table has, by index name
     * @return string[] the ALTER TABLE clauses that are still needed
     */
    private function getMissingChanges(array $indexes, bool $hasIdColumn): array
    {
        $changes = [];

        if (($indexes['PRIMARY'] ?? []) !== self::PRIMARY_KEY) {
            if (isset($indexes['PRIMARY'])) {
                $changes[] = 'DROP PRIMARY KEY';
            }
            $changes[] = 'ADD PRIMARY KEY (' . implode(', ', self::PRIMARY_KEY) . ')';
        }

        if ($hasIdColumn) {
            $changes[] = 'DROP COLUMN idpageviewtime';
        }

        foreach (self::REMOVED_INDEXES as $name) {
            if (isset($indexes[$name])) {
                $changes[] = "DROP INDEX $name";
            }
        }

        foreach (self::ACTION_INDEXES as $name => $columns) {
            if (($indexes[$name] ?? []) === $columns) {
                continue;
            }
            if (isset($indexes[$name])) {
                $changes[] = "DROP INDEX $name";
            }
            $changes[] = "ADD INDEX $name (" . implode(', ', $columns) . ')';
        }

        return $changes;
    }

    /**
     * @return array<string, string[]> the columns of each index, in index order, by index name
     */
    private function getIndexColumns(string $table): array
    {
        $indexes = [];

        foreach (Db::fetchAll("SHOW INDEX FROM `$table`") as $row) {
            $indexes[$row['Key_name']][(int) $row['Seq_in_index']] = $row['Column_name'];
        }

        foreach ($indexes as $name => $columns) {
            ksort($columns);
            $indexes[$name] = array_values($columns);
        }

        return $indexes;
    }
}
