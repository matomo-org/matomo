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

    /**
     * The most names listed per emoji (the tooltip says "and N others" for the rest).
     */
    public const ROSTER_SIZE = 10;

    public function install(): void
    {
        DbHelper::createTable(self::TABLE, "
            `idcomment` BIGINT UNSIGNED NOT NULL,
            `login` " . LoginColumn::definition() . " NOT NULL,
            `emoji` VARCHAR(20) NOT NULL,
            `created_at` DATETIME NOT NULL,
            PRIMARY KEY (`idcomment`, `login`, `emoji`),
            INDEX `index_login` (`login`)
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

        // INSERT IGNORE: two quick clicks must not fail on the primary key. Only while the comment is not deleted, so a
        // reaction can't outlive a delete that happened after the comment was loaded.
        $inserted = Db::query(
            'INSERT IGNORE INTO ' . $this->table() . ' (idcomment, login, emoji, created_at)
             SELECT idcomment, ?, ?, ? FROM ' . Common::prefixTable(CommentDao::TABLE) . ' WHERE idcomment = ? AND deleted_at IS NULL',
            [$login, $emoji, Date::now()->getDatetime(), $idComment]
        )->rowCount();

        return $inserted > 0;
    }

    /**
     * The reactions of the comments: per comment and emoji the number of users, the first {@see ROSTER_SIZE} of them
     * (oldest first) and whether `$login` is one of them. Three queries, whatever the number of reactions.
     *
     * Only reactions of the account that has the login now count: the user exists and registered no later than the
     * reaction (a login deleted and created again doesn't inherit reactions).
     *
     * @param int[] $idComments
     * @return array<int, array<string, array{count: int, users: string[], reacted: bool}>> idcomment => emoji => summary
     */
    public function getSummaries(array $idComments, string $login): array
    {
        if (empty($idComments)) {
            return [];
        }
        $in = implode(',', array_map('intval', $idComments));
        $table = $this->table();
        $validUser = 'INNER JOIN ' . Common::prefixTable('user') . ' u ON u.login = r.login
                        AND (u.date_registered IS NULL OR u.date_registered <= r.created_at)';

        $summaries = [];
        foreach (Db::fetchAll("SELECT r.idcomment, r.emoji, COUNT(*) AS total FROM $table r $validUser WHERE r.idcomment IN ($in) GROUP BY r.idcomment, r.emoji") as $row) {
            $summaries[(int) $row['idcomment']][(string) $row['emoji']] = ['count' => (int) $row['total'], 'users' => [], 'reacted' => false];
        }

        // the first users per comment and emoji: a correlated count instead of a window function (MySQL 5.7); only
        // reactions that count take a place
        $roster = Db::fetchAll(
            "SELECT r.idcomment, r.emoji, r.login FROM $table r $validUser
              WHERE r.idcomment IN ($in)
                AND (SELECT COUNT(*) FROM $table r2
                      INNER JOIN " . Common::prefixTable('user') . " u2 ON u2.login = r2.login
                        AND (u2.date_registered IS NULL OR u2.date_registered <= r2.created_at)
                      WHERE r2.idcomment = r.idcomment AND r2.emoji = r.emoji
                        AND (r2.created_at < r.created_at OR (r2.created_at = r.created_at AND r2.login < r.login))) < ?
              ORDER BY r.created_at ASC, r.login ASC",
            [self::ROSTER_SIZE]
        );
        foreach ($roster as $row) {
            $id = (int) $row['idcomment'];
            $emoji = (string) $row['emoji'];
            if (isset($summaries[$id][$emoji]) && count($summaries[$id][$emoji]['users']) < self::ROSTER_SIZE) {
                $summaries[$id][$emoji]['users'][] = (string) $row['login'];
            }
        }

        if ($login !== '') {
            foreach (Db::fetchAll("SELECT r.idcomment, r.emoji FROM $table r $validUser WHERE r.idcomment IN ($in) AND r.login = ?", [$login]) as $row) {
                if (isset($summaries[(int) $row['idcomment']][(string) $row['emoji']])) {
                    $summaries[(int) $row['idcomment']][(string) $row['emoji']]['reacted'] = true;
                }
            }
        }

        return $summaries;
    }

    public function deleteForComment(int $idComment): void
    {
        Db::query('DELETE FROM ' . $this->table() . ' WHERE idcomment = ?', [$idComment]);
    }

    /**
     * @param int[] $idComments
     */
    public function deleteForComments(array $idComments): void
    {
        foreach (array_chunk(array_map('intval', $idComments), CommentDao::BATCH_SIZE) as $ids) {
            Db::query('DELETE FROM ' . $this->table() . ' WHERE idcomment IN (' . implode(',', $ids) . ')');
        }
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

    /**
     * Removes, in batches, the reactions of comments that are gone and of deleted users, also when the login was
     * created again later (see CommentDao::cleanUpDeletedSitesAndUsers()). Idempotent.
     *
     * @return int the number of reactions removed
     */
    public function cleanUpDeletedSitesAndUsers(): int
    {
        $table = $this->table();
        $orphans = [
            "SELECT r.idcomment, r.login, r.emoji FROM $table r LEFT JOIN " . Common::prefixTable(CommentDao::TABLE) . ' c ON c.idcomment = r.idcomment
              WHERE c.idcomment IS NULL LIMIT ' . CommentDao::BATCH_SIZE,
            "SELECT r.idcomment, r.login, r.emoji FROM $table r LEFT JOIN " . Common::prefixTable('user') . ' u ON u.login = r.login
              WHERE u.login IS NULL OR u.date_registered > r.created_at LIMIT ' . CommentDao::BATCH_SIZE,
        ];

        $removed = 0;
        foreach ($orphans as $select) {
            while ($rows = Db::fetchAll($select)) {
                $removed += $this->deleteRows($rows);
                if (count($rows) < CommentDao::BATCH_SIZE) {
                    break;
                }
            }
        }

        return $removed;
    }

    /**
     * @param array<int, array{idcomment: mixed, login: mixed, emoji: mixed}> $rows
     */
    private function deleteRows(array $rows): int
    {
        $conditions = [];
        $bind = [];
        foreach ($rows as $row) {
            $conditions[] = '(idcomment = ? AND login = ? AND emoji = ?)';
            array_push($bind, (int) $row['idcomment'], (string) $row['login'], (string) $row['emoji']);
        }

        return Db::query('DELETE FROM ' . $this->table() . ' WHERE ' . implode(' OR ', $conditions), $bind)->rowCount();
    }

    private function table(): string
    {
        return Common::prefixTable(self::TABLE);
    }
}
