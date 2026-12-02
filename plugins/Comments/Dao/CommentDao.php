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
 * The comments. A comment belongs to a reference (site, reference type, reference id); a reply points to its top-level
 * comment with `parent_id`. Deleting a comment only sets `deleted_at`.
 */
class CommentDao
{
    public const TABLE = 'comment';

    /**
     * Rows read or changed per statement by the clean-ups and bulk deletes.
     */
    public const BATCH_SIZE = 500;

    private const COLUMNS = 'idcomment, idsite, reference_type, reference_id, parent_id, login, content, embeds, created_at, updated_at, deleted_at';

    public function install(): void
    {
        DbHelper::createTable(self::TABLE, "
            `idcomment` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            `idsite` INT UNSIGNED NOT NULL,
            `reference_type` VARCHAR(50) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            `reference_id` VARCHAR(100) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            `parent_id` BIGINT UNSIGNED NULL DEFAULT NULL,
            `login` " . LoginColumn::definition() . " NOT NULL,
            `content` TEXT NOT NULL,
            `embeds` TEXT NULL DEFAULT NULL,
            `created_at` DATETIME NOT NULL,
            `updated_at` DATETIME NULL DEFAULT NULL,
            `deleted_at` DATETIME NULL DEFAULT NULL,
            PRIMARY KEY (`idcomment`),
            INDEX `index_reference` (`idsite`, `reference_type`, `reference_id`, `idcomment`),
            INDEX `index_parent` (`parent_id`),
            INDEX `index_login_created_at` (`login`, `created_at`)
        ");
    }

    public function uninstall(): void
    {
        Db::dropTables([Common::prefixTable(self::TABLE)]);
    }

    public function add(int $idSite, string $referenceType, string $referenceId, ?int $parentId, string $login, string $content, ?string $embeds): int
    {
        Db::query(
            'INSERT INTO ' . $this->table() . ' (idsite, reference_type, reference_id, parent_id, login, content, embeds, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [$idSite, $referenceType, $referenceId, $parentId, $login, $content, $embeds, $this->now()]
        );

        return (int) Db::get()->lastInsertId();
    }

    /**
     * @return array<string, mixed>|null the comment of the site, deleted or not
     */
    public function get(int $idSite, int $idComment): ?array
    {
        $row = Db::fetchRow(
            'SELECT ' . self::COLUMNS . ' FROM ' . $this->table() . ' WHERE idcomment = ? AND idsite = ?',
            [$idComment, $idSite]
        );

        return empty($row) ? null : $row;
    }

    /**
     * The comment, locked until the end of the current transaction, so concurrent edits of it run one after the other
     * and each sees the text the previous one saved.
     *
     * @return array<string, mixed>|null
     */
    public function getForUpdate(int $idSite, int $idComment): ?array
    {
        $row = Db::fetchRow(
            'SELECT ' . self::COLUMNS . ' FROM ' . $this->table() . ' WHERE idcomment = ? AND idsite = ? FOR UPDATE',
            [$idComment, $idSite]
        );

        return empty($row) ? null : $row;
    }

    /**
     * @return bool false when the comment was deleted in the meantime (nothing changed)
     */
    public function updateContent(int $idSite, int $idComment, string $content): bool
    {
        return Db::query(
            'UPDATE ' . $this->table() . ' SET content = ?, updated_at = ? WHERE idcomment = ? AND idsite = ? AND deleted_at IS NULL',
            [$content, $this->now(), $idComment, $idSite]
        )->rowCount() > 0;
    }

    /**
     * Soft delete: the row stays, so a deleted top-level comment can keep its replies.
     */
    public function markDeleted(int $idSite, int $idComment): void
    {
        Db::query(
            // the text and the attached reports go: deleted content leaves no trace (the row stays for its replies)
            'UPDATE ' . $this->table() . " SET deleted_at = ?, content = '', embeds = NULL WHERE idcomment = ? AND idsite = ? AND deleted_at IS NULL",
            [$this->now(), $idComment, $idSite]
        );
    }

    /**
     * One page of top-level comments: not deleted, or deleted with at least one reply that is not deleted.
     *
     * @param string $order `asc` (oldest first) or `desc` (newest first)
     * @param int $after Only comments after this id in the order (0 for the first page)
     * @return array<int, array<string, mixed>>
     */
    public function getTopLevelPage(int $idSite, string $referenceType, string $referenceId, string $order, int $after, int $limit): array
    {
        $table = $this->table();
        $isAsc = $order === 'asc';
        $bind = [$idSite, $referenceType, $referenceId];
        $cursor = '';
        if ($after > 0) {
            $cursor = $isAsc ? ' AND c.idcomment > ?' : ' AND c.idcomment < ?';
            $bind[] = $after;
        }

        return Db::fetchAll(
            'SELECT c.' . str_replace(', ', ', c.', self::COLUMNS) . ' FROM ' . $table . ' c
              WHERE c.idsite = ? AND c.reference_type = ? AND c.reference_id = ? AND c.parent_id IS NULL' . $cursor . '
                AND (c.deleted_at IS NULL OR EXISTS (
                    SELECT 1 FROM ' . $table . ' r WHERE r.parent_id = c.idcomment AND r.deleted_at IS NULL
                ))
              ORDER BY c.idcomment ' . ($isAsc ? 'ASC' : 'DESC') . '
              LIMIT ' . (int) $limit,
            $bind
        );
    }

    /**
     * The replies that are not deleted of the given top-level comments, oldest first.
     *
     * @param int[] $parentIds
     * @return array<int, array<string, mixed>>
     */
    public function getReplies(int $idSite, string $referenceType, string $referenceId, array $parentIds): array
    {
        if (empty($parentIds)) {
            return [];
        }
        $parentIds = array_map('intval', $parentIds);

        return Db::fetchAll(
            'SELECT ' . self::COLUMNS . ' FROM ' . $this->table() . '
              WHERE idsite = ? AND reference_type = ? AND reference_id = ?
                AND parent_id IN (' . implode(',', $parentIds) . ') AND deleted_at IS NULL
              ORDER BY idcomment ASC',
            [$idSite, $referenceType, $referenceId]
        );
    }

    public function countVisible(int $idSite, string $referenceType, string $referenceId): int
    {
        return (int) Db::fetchOne(
            'SELECT COUNT(*) FROM ' . $this->table() . '
              WHERE idsite = ? AND reference_type = ? AND reference_id = ? AND deleted_at IS NULL',
            [$idSite, $referenceType, $referenceId]
        );
    }

    public function countReplies(int $idSite, int $parentId): int
    {
        return (int) Db::fetchOne(
            'SELECT COUNT(*) FROM ' . $this->table() . ' WHERE idsite = ? AND parent_id = ? AND deleted_at IS NULL',
            [$idSite, $parentId]
        );
    }

    public function deleteSite(int $idSite): void
    {
        Db::query('DELETE FROM ' . $this->table() . ' WHERE idsite = ?', [$idSite]);
    }

    /**
     * The comments of a deleted user stay; they lose the login, so they show as written by a deleted user and a new
     * user created later with the same login does not become their author.
     */
    /**
     * The id of the newest comment, 0 when there is none.
     */
    public function getMaxId(): int
    {
        return (int) Db::fetchOne('SELECT MAX(idcomment) FROM ' . $this->table());
    }

    /**
     * The comments and replies with an id in (afterId, upToId], not deleted, oldest first, on all websites (for the
     * watchers' digest).
     *
     * @return array<int, array<string, mixed>>
     */
    public function getNotDeletedInIdRange(int $afterId, int $upToId): array
    {
        return Db::fetchAll(
            'SELECT ' . self::COLUMNS . ' FROM ' . $this->table() . '
              WHERE idcomment > ? AND idcomment <= ? AND deleted_at IS NULL
              ORDER BY idcomment ASC',
            [$afterId, $upToId]
        );
    }

    /**
     * @param int[] $idComments
     * @return array<int, string> idcomment => login ('' for a deleted user)
     */
    public function getLogins(array $idComments): array
    {
        $logins = [];
        foreach (array_chunk(array_values(array_unique(array_map('intval', $idComments))), self::BATCH_SIZE) as $ids) {
            foreach (Db::fetchAll('SELECT idcomment, login FROM ' . $this->table() . ' WHERE idcomment IN (' . implode(',', $ids) . ')') as $row) {
                $logins[(int) $row['idcomment']] = (string) $row['login'];
            }
        }

        return $logins;
    }

    /**
     * When the comment `$offset` places before the newest one was created (0: the newest), by primary key: a bounded
     * scan of the primary key's last entries, without an index on created_at (for the global rate limits). Null when
     * there are not that many comments.
     */
    public function getCreatedAtFromNewest(int $offset): ?string
    {
        $createdAt = Db::fetchOne('SELECT created_at FROM ' . $this->table() . ' ORDER BY idcomment DESC LIMIT 1 OFFSET ' . max(0, $offset));

        return $createdAt === false || $createdAt === null ? null : (string) $createdAt;
    }

    /**
     * How many comments and replies the user created since the given time, on any website, deleted ones included
     * (for the rate limits; an index range scan on `index_login_created_at`).
     */
    public function countCreatedSince(string $login, string $since): int
    {
        return (int) Db::fetchOne(
            'SELECT COUNT(*) FROM ' . $this->table() . ' WHERE login = ? AND created_at >= ?',
            [$login, $since]
        );
    }

    public function anonymiseAuthor(string $login): void
    {
        Db::query('UPDATE ' . $this->table() . ' SET login = ? WHERE login = ?', ['', $login]);
    }

    /**
     * Applies, in batches, the deletions that the plugin's event handlers missed (the plugin was deactivated, MySQL
     * restarted, the request died, or another handler failed): comments of deleted websites go, comments of deleted
     * users lose their login. A user registered after a comment was written can't be its author: the login was
     * deleted and created again meanwhile. Idempotent, keeps no state.
     *
     * @return int the number of comments deleted or changed
     */
    public function cleanUpDeletedSitesAndUsers(): int
    {
        $table = $this->table();
        $changed = 0;

        $ofDeletedSites = 'SELECT c.idcomment FROM ' . $table . ' c LEFT JOIN ' . Common::prefixTable('site') . ' s ON s.idsite = c.idsite
                            WHERE s.idsite IS NULL LIMIT ' . self::BATCH_SIZE;
        while ($ids = $this->ids($ofDeletedSites)) {
            $changed += Db::query('DELETE FROM ' . $table . ' WHERE idcomment IN (' . implode(',', $ids) . ')')->rowCount();
            if (count($ids) < self::BATCH_SIZE) {
                break;
            }
        }

        $ofDeletedUsers = 'SELECT c.idcomment FROM ' . $table . ' c LEFT JOIN ' . Common::prefixTable('user') . " u ON u.login = c.login
                            WHERE c.login <> '' AND (u.login IS NULL OR u.date_registered > c.created_at) LIMIT " . self::BATCH_SIZE;
        while ($ids = $this->ids($ofDeletedUsers)) {
            $changed += Db::query('UPDATE ' . $table . " SET login = '' WHERE idcomment IN (" . implode(',', $ids) . ')')->rowCount();
            if (count($ids) < self::BATCH_SIZE) {
                break;
            }
        }

        return $changed;
    }

    /**
     * The ids of the comments (deleted or not) of these conversations, at most `$limit`.
     *
     * @param string[] $referenceIds
     * @return int[]
     */
    public function getIdsOfReferences(int $idSite, string $referenceType, array $referenceIds, int $limit = self::BATCH_SIZE): array
    {
        if (empty($referenceIds)) {
            return [];
        }
        $referenceIds = array_values(array_map('strval', $referenceIds));

        return array_map('intval', array_column(Db::fetchAll(
            'SELECT idcomment FROM ' . $this->table() . '
              WHERE idsite = ? AND reference_type = ? AND reference_id IN (' . Common::getSqlStringFieldsArray($referenceIds) . ')
              LIMIT ' . (int) $limit,
            array_merge([$idSite, $referenceType], $referenceIds)
        ), 'idcomment'));
    }

    /**
     * @param int[] $idComments
     */
    public function deleteByIds(array $idComments): int
    {
        if (empty($idComments)) {
            return 0;
        }

        return Db::query('DELETE FROM ' . $this->table() . ' WHERE idcomment IN (' . implode(',', array_map('intval', $idComments)) . ')')->rowCount();
    }

    /**
     * One batch of the conversations of a reference type that have comments, in a stable order: website and
     * reference id after the given position.
     *
     * @return array<int, array{idsite: int, reference_id: string}>
     */
    public function getReferencesAfter(string $referenceType, int $afterIdSite, string $afterReferenceId, int $limit = self::BATCH_SIZE): array
    {
        $rows = Db::fetchAll(
            'SELECT DISTINCT idsite, reference_id FROM ' . $this->table() . '
              WHERE reference_type = ? AND (idsite > ? OR (idsite = ? AND reference_id > ?))
              ORDER BY idsite ASC, reference_id ASC
              LIMIT ' . (int) $limit,
            [$referenceType, $afterIdSite, $afterIdSite, $afterReferenceId]
        );

        return array_map(static fn ($row) => ['idsite' => (int) $row['idsite'], 'reference_id' => (string) $row['reference_id']], $rows);
    }

    /**
     * Where a top-level comment is listed: the number of listed top-level comments before it in the order (`asc` or
     * `desc`), counted as {@see getTopLevelPage()} lists them.
     */
    public function countTopLevelBefore(int $idSite, string $referenceType, string $referenceId, int $idComment, string $order): int
    {
        $table = $this->table();

        return (int) Db::fetchOne(
            'SELECT COUNT(*) FROM ' . $table . ' c
              WHERE c.idsite = ? AND c.reference_type = ? AND c.reference_id = ? AND c.parent_id IS NULL
                AND c.idcomment ' . ($order === 'asc' ? '<' : '>') . ' ?
                AND (c.deleted_at IS NULL OR EXISTS (
                    SELECT 1 FROM ' . $table . ' r WHERE r.parent_id = c.idcomment AND r.deleted_at IS NULL
                ))',
            [$idSite, $referenceType, $referenceId, $idComment]
        );
    }

    /**
     * The id of the listed top-level comment at a position in the order (0 = first), or 0.
     */
    public function getTopLevelIdAt(int $idSite, string $referenceType, string $referenceId, int $position, string $order): int
    {
        $table = $this->table();

        return (int) Db::fetchOne(
            'SELECT c.idcomment FROM ' . $table . ' c
              WHERE c.idsite = ? AND c.reference_type = ? AND c.reference_id = ? AND c.parent_id IS NULL
                AND (c.deleted_at IS NULL OR EXISTS (
                    SELECT 1 FROM ' . $table . ' r WHERE r.parent_id = c.idcomment AND r.deleted_at IS NULL
                ))
              ORDER BY c.idcomment ' . ($order === 'asc' ? 'ASC' : 'DESC') . '
              LIMIT ' . max(0, $position) . ', 1',
            [$idSite, $referenceType, $referenceId]
        );
    }

    /**
     * @return int[]
     */
    private function ids(string $select): array
    {
        return array_map('intval', array_column(Db::fetchAll($select), 'idcomment'));
    }

    private function table(): string
    {
        return Common::prefixTable(self::TABLE);
    }

    private function now(): string
    {
        return Date::now()->getDatetime();
    }
}
