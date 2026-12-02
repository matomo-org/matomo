<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

declare(strict_types=1);

namespace Piwik\Plugins\Comments\Dao;

use Piwik\Common;
use Piwik\Date;
use Piwik\Db;
use Piwik\DbHelper;

/**
 * Who watches a conversation. `watching = 0` records that the user stopped watching on purpose, so that commenting or
 * being mentioned never subscribes them again.
 */
class WatchDao
{
    public const TABLE = 'comment_watch';

    public function install(): void
    {
        DbHelper::createTable(self::TABLE, "
            `idsite` INT UNSIGNED NOT NULL,
            `reference_type` VARCHAR(50) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            `reference_id` VARCHAR(100) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            `login` " . LoginColumn::definition() . " NOT NULL,
            `watching` TINYINT UNSIGNED NOT NULL,
            `created_at` DATETIME NOT NULL,
            PRIMARY KEY (`idsite`, `reference_type`, `reference_id`, `login`),
            INDEX `index_login` (`login`)
        ");
    }

    public function uninstall(): void
    {
        Db::dropTables([Common::prefixTable(self::TABLE)]);
    }

    /**
     * Sets the user's choice, overwriting an automatic watch or an earlier choice (also one left by a deleted account
     * with the same login: the time is renewed).
     */
    public function set(int $idSite, string $referenceType, string $referenceId, string $login, bool $watching): void
    {
        Db::query(
            'INSERT INTO ' . $this->table() . ' (idsite, reference_type, reference_id, login, watching, created_at)
             VALUES (?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE watching = VALUES(watching), created_at = VALUES(created_at)',
            [$idSite, $referenceType, $referenceId, $login, $watching ? 1 : 0, Date::now()->getDatetime()]
        );
    }

    /**
     * Watches the conversation for users who have no row yet: an explicit "stop watching" (0) is kept. A row left by
     * a deleted account with the same login (stored before the user registered) is replaced.
     *
     * @param array<string, ?string> $registrations login => registration time of the users to subscribe
     */
    public function watchAutomatically(int $idSite, string $referenceType, string $referenceId, array $registrations): void
    {
        $now = Date::now()->getDatetime();
        foreach ($registrations as $login => $registered) {
            $registered = $registered ?? '1970-01-01 00:00:00';
            // (MySQL applies the assignments left to right: `watching` is decided on the old `created_at`)
            Db::query(
                'INSERT INTO ' . $this->table() . ' (idsite, reference_type, reference_id, login, watching, created_at)
                 VALUES (?, ?, ?, ?, 1, ?)
                 ON DUPLICATE KEY UPDATE watching = IF(created_at < ?, 1, watching), created_at = IF(created_at < ?, VALUES(created_at), created_at)',
                [$idSite, $referenceType, $referenceId, (string) $login, $now, $registered, $registered]
            );
        }
    }

    /**
     * @return array{watching: bool, created_at: string}|null the user's row, null when there is none
     */
    public function get(int $idSite, string $referenceType, string $referenceId, string $login): ?array
    {
        $row = Db::fetchRow(
            'SELECT watching, created_at FROM ' . $this->table() . ' WHERE idsite = ? AND reference_type = ? AND reference_id = ? AND login = ?',
            [$idSite, $referenceType, $referenceId, $login]
        );

        return empty($row) ? null : ['watching' => (int) $row['watching'] === 1, 'created_at' => (string) $row['created_at']];
    }

    /**
     * @return array<string, string> login => time the watch was stored, of the users watching the conversation
     */
    public function getWatchers(int $idSite, string $referenceType, string $referenceId): array
    {
        $rows = Db::fetchAll(
            'SELECT login, created_at FROM ' . $this->table() . ' WHERE idsite = ? AND reference_type = ? AND reference_id = ? AND watching = 1',
            [$idSite, $referenceType, $referenceId]
        );

        $watchers = [];
        foreach ($rows as $row) {
            $watchers[(string) $row['login']] = (string) $row['created_at'];
        }

        return $watchers;
    }

    /**
     * Deletes the watches of these conversations, in batches. Only deletes when there is something to delete: owning
     * plugins report every object they delete (e.g. a retention run), most of which have no conversation.
     *
     * @param string[] $referenceIds
     */
    public function deleteForReferences(int $idSite, string $referenceType, array $referenceIds): void
    {
        foreach (array_chunk(array_values(array_map('strval', $referenceIds)), CommentDao::BATCH_SIZE) as $ids) {
            $where = 'WHERE idsite = ? AND reference_type = ? AND reference_id IN (' . Common::getSqlStringFieldsArray($ids) . ')';
            $bind = array_merge([$idSite, $referenceType], $ids);
            if (Db::fetchOne('SELECT 1 FROM ' . $this->table() . ' ' . $where . ' LIMIT 1', $bind)) {
                Db::query('DELETE FROM ' . $this->table() . ' ' . $where, $bind);
            }
        }
    }

    public function deleteSite(int $idSite): void
    {
        Db::query('DELETE FROM ' . $this->table() . ' WHERE idsite = ?', [$idSite]);
    }

    public function deleteUser(string $login): void
    {
        Db::query('DELETE FROM ' . $this->table() . ' WHERE login = ?', [$login]);
    }

    /**
     * Removes, in batches, the watches of deleted websites and of deleted users, also when the login was created again
     * later (see CommentDao::cleanUpDeletedSitesAndUsers()). Idempotent.
     *
     * @return int the number of watches removed
     */
    public function cleanUpDeletedSitesAndUsers(): int
    {
        $table = $this->table();
        $columns = 'w.idsite, w.reference_type, w.reference_id, w.login';
        $orphans = [
            "SELECT $columns FROM $table w LEFT JOIN " . Common::prefixTable('site') . ' s ON s.idsite = w.idsite
              WHERE s.idsite IS NULL LIMIT ' . CommentDao::BATCH_SIZE,
            "SELECT $columns FROM $table w LEFT JOIN " . Common::prefixTable('user') . ' u ON u.login = w.login
              WHERE u.login IS NULL OR u.date_registered > w.created_at LIMIT ' . CommentDao::BATCH_SIZE,
        ];

        $removed = 0;
        foreach ($orphans as $select) {
            while ($rows = Db::fetchAll($select)) {
                $conditions = [];
                $bind = [];
                foreach ($rows as $row) {
                    $conditions[] = '(idsite = ? AND reference_type = ? AND reference_id = ? AND login = ?)';
                    array_push($bind, (int) $row['idsite'], (string) $row['reference_type'], (string) $row['reference_id'], (string) $row['login']);
                }
                $removed += Db::query('DELETE FROM ' . $table . ' WHERE ' . implode(' OR ', $conditions), $bind)->rowCount();
                if (count($rows) < CommentDao::BATCH_SIZE) {
                    break;
                }
            }
        }

        return $removed;
    }

    private function table(): string
    {
        return Common::prefixTable(self::TABLE);
    }
}
