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
use Piwik\Db;

/**
 * The definition of the `login` columns of the Comments tables: the same character set and collation as
 * `user.login`, so joins with the users table work on installations whose tables use another collation than the one
 * new tables get (e.g. created by an older Matomo version).
 */
final class LoginColumn
{
    public static function definition(): string
    {
        try {
            $column = Db::fetchRow(
                'SELECT CHARACTER_SET_NAME, COLLATION_NAME FROM information_schema.COLUMNS
                  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
                [Common::prefixTable('user'), 'login']
            );
        } catch (\Exception $e) {
            $column = null;
        }

        $charset = (string) ($column['CHARACTER_SET_NAME'] ?? '');
        $collation = (string) ($column['COLLATION_NAME'] ?? '');
        if (preg_match('/^\w+$/D', $charset) && preg_match('/^\w+$/D', $collation)) {
            return "VARCHAR(100) CHARACTER SET $charset COLLATE $collation";
        }

        return 'VARCHAR(100)';
    }
}
