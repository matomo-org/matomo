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

    private const COLUMNS = 'idcomment, idsite, reference_type, reference_id, parent_id, login, content, embeds, created_at, updated_at, deleted_at';

    public function install(): void
    {
        DbHelper::createTable(self::TABLE, "
            `idcomment` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            `idsite` INT UNSIGNED NOT NULL,
            `reference_type` VARCHAR(50) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            `reference_id` VARCHAR(100) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            `parent_id` BIGINT UNSIGNED NULL DEFAULT NULL,
            `login` VARCHAR(100) NOT NULL,
            `content` TEXT NOT NULL,
            `embeds` TEXT NULL DEFAULT NULL,
            `created_at` DATETIME NOT NULL,
            `updated_at` DATETIME NULL DEFAULT NULL,
            `deleted_at` DATETIME NULL DEFAULT NULL,
            PRIMARY KEY (`idcomment`),
            INDEX `index_reference` (`idsite`, `reference_type`, `reference_id`, `idcomment`),
            INDEX `index_parent` (`parent_id`)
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
            'UPDATE ' . $this->table() . ' SET deleted_at = ? WHERE idcomment = ? AND idsite = ? AND deleted_at IS NULL',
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
    public function anonymiseAuthor(string $login): void
    {
        Db::query('UPDATE ' . $this->table() . ' SET login = ? WHERE login = ?', ['', $login]);
    }

    /**
     * Applies the deletions that happened while the plugin was deactivated (it then gets no events): comments of
     * deleted websites go, comments of deleted users lose their login. A user registered after a comment was written
     * can't be its author: the login was deleted and created again meanwhile.
     */
    public function cleanUpDeletedSitesAndUsers(): void
    {
        Db::query('DELETE c FROM ' . $this->table() . ' c LEFT JOIN ' . Common::prefixTable('site') . ' s ON s.idsite = c.idsite WHERE s.idsite IS NULL');
        Db::query('UPDATE ' . $this->table() . ' c LEFT JOIN ' . Common::prefixTable('user') . " u ON u.login = c.login SET c.login = ''
                    WHERE c.login <> '' AND (u.login IS NULL OR u.date_registered > c.created_at)");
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
