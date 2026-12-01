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
            `login` VARCHAR(100) NOT NULL,
            `watching` TINYINT UNSIGNED NOT NULL,
            `created_at` DATETIME NOT NULL,
            PRIMARY KEY (`idsite`, `reference_type`, `reference_id`, `login`)
        ");
    }

    public function uninstall(): void
    {
        Db::dropTables([Common::prefixTable(self::TABLE)]);
    }

    /**
     * Sets the user's choice, overwriting an automatic watch or an earlier choice.
     */
    public function set(int $idSite, string $referenceType, string $referenceId, string $login, bool $watching): void
    {
        Db::query(
            'INSERT INTO ' . $this->table() . ' (idsite, reference_type, reference_id, login, watching, created_at)
             VALUES (?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE watching = VALUES(watching)',
            [$idSite, $referenceType, $referenceId, $login, $watching ? 1 : 0, Date::now()->getDatetime()]
        );
    }

    /**
     * Watches the conversation for users who have no row yet: an explicit "stop watching" (0) is kept.
     *
     * @param string[] $logins
     */
    public function watchAutomatically(int $idSite, string $referenceType, string $referenceId, array $logins): void
    {
        $now = Date::now()->getDatetime();
        foreach (array_unique($logins) as $login) {
            Db::query(
                'INSERT IGNORE INTO ' . $this->table() . ' (idsite, reference_type, reference_id, login, watching, created_at)
                 VALUES (?, ?, ?, ?, 1, ?)',
                [$idSite, $referenceType, $referenceId, $login, $now]
            );
        }
    }

    /**
     * @return bool|null true or false when the user made a choice or was subscribed automatically, null otherwise
     */
    public function get(int $idSite, string $referenceType, string $referenceId, string $login): ?bool
    {
        $watching = Db::fetchOne(
            'SELECT watching FROM ' . $this->table() . ' WHERE idsite = ? AND reference_type = ? AND reference_id = ? AND login = ?',
            [$idSite, $referenceType, $referenceId, $login]
        );

        return $watching === false || $watching === null ? null : (int) $watching === 1;
    }

    /**
     * @return string[] the logins watching the conversation
     */
    public function getWatchers(int $idSite, string $referenceType, string $referenceId): array
    {
        $rows = Db::fetchAll(
            'SELECT login FROM ' . $this->table() . ' WHERE idsite = ? AND reference_type = ? AND reference_id = ? AND watching = 1',
            [$idSite, $referenceType, $referenceId]
        );

        return array_map('strval', array_column($rows, 'login'));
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
     * Removes the watches of deleted websites and users (see CommentDao::cleanUpDeletedSitesAndUsers()).
     */
    public function cleanUpDeletedSitesAndUsers(): void
    {
        Db::query('DELETE w FROM ' . $this->table() . ' w LEFT JOIN ' . Common::prefixTable('site') . ' s ON s.idsite = w.idsite WHERE s.idsite IS NULL');
        Db::query('DELETE w FROM ' . $this->table() . ' w LEFT JOIN ' . Common::prefixTable('user') . ' u ON u.login = w.login
                    WHERE u.login IS NULL OR u.date_registered > w.created_at');
    }

    private function table(): string
    {
        return Common::prefixTable(self::TABLE);
    }
}
