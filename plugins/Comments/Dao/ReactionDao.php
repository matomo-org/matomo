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
 * Reactions: one row per comment, user and emoji (the emoji's short code, see {@see \Piwik\Plugins\Comments\Reactions}).
 */
class ReactionDao
{
    public const TABLE = 'comment_reaction';

    public function install(): void
    {
        DbHelper::createTable(self::TABLE, "
            `idcomment` BIGINT UNSIGNED NOT NULL,
            `login` VARCHAR(100) NOT NULL,
            `emoji` VARCHAR(20) NOT NULL,
            `created_at` DATETIME NOT NULL,
            PRIMARY KEY (`idcomment`, `login`, `emoji`)
        ");
    }

    public function uninstall(): void
    {
        Db::dropTables([Common::prefixTable(self::TABLE)]);
    }

    /**
     * Adds the reaction, or removes it when the user already reacted with this emoji.
     *
     * @return bool true when the reaction is now set
     */
    public function toggle(int $idComment, string $login, string $emoji): bool
    {
        $deleted = Db::query(
            'DELETE FROM ' . $this->table() . ' WHERE idcomment = ? AND login = ? AND emoji = ?',
            [$idComment, $login, $emoji]
        )->rowCount();
        if ($deleted > 0) {
            return false;
        }

        // INSERT IGNORE: two quick clicks must not fail on the primary key
        Db::query(
            'INSERT IGNORE INTO ' . $this->table() . ' (idcomment, login, emoji, created_at) VALUES (?, ?, ?, ?)',
            [$idComment, $login, $emoji, Date::now()->getDatetime()]
        );

        return true;
    }

    /**
     * @param int[] $idComments
     * @return array<int, array{idcomment: string, login: string, emoji: string}> oldest first
     */
    public function getForComments(array $idComments): array
    {
        if (empty($idComments)) {
            return [];
        }
        $idComments = array_map('intval', $idComments);

        return Db::fetchAll(
            'SELECT idcomment, login, emoji FROM ' . $this->table() . '
              WHERE idcomment IN (' . implode(',', $idComments) . ')
              ORDER BY created_at ASC, login ASC'
        );
    }

    public function deleteForComment(int $idComment): void
    {
        Db::query('DELETE FROM ' . $this->table() . ' WHERE idcomment = ?', [$idComment]);
    }

    public function deleteSite(int $idSite): void
    {
        Db::query(
            'DELETE r FROM ' . $this->table() . ' r INNER JOIN ' . Common::prefixTable(CommentDao::TABLE) . ' c ON c.idcomment = r.idcomment
              WHERE c.idsite = ?',
            [$idSite]
        );
    }

    public function deleteUser(string $login): void
    {
        Db::query('DELETE FROM ' . $this->table() . ' WHERE login = ?', [$login]);
    }

    private function table(): string
    {
        return Common::prefixTable(self::TABLE);
    }
}
